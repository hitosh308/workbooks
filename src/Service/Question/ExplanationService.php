<?php
declare(strict_types=1);

namespace App\Service\Question;

use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Http\Exception\ServiceUnavailableException;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

/**
 * Resolves only the review adopted for the pinned version.
 *
 * @phpstan-import-type Grade from \App\Service\Question\Question
 * @phpstan-import-type ResultChoice from \App\Service\Question\Question
 * @phpstan-type Source array{title:string,url:string,reference_location:string,purpose:string}
 * @phpstan-type Metadata array{sources:list<Source>,verified_at:string}
 * @phpstan-type Explanation array{correct:?bool,confidence:?string,choices:list<ResultChoice>,
 *     explanation:string,sources:list<Source>,verified_date:string,version_no:int}
 */
final class ExplanationService
{
    /** @param \Cake\Database\Connection $db Catalog connection. */
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Resolve metadata in batches so counts and candidate selection apply the same gate.
     *
     * @param list<int> $versions Fixed problem version IDs.
     * @param bool $lock Hold shared locks in the caller's transaction.
     * @return array<int, Metadata>
     */
    public function ready(array $versions, bool $lock = false): array
    {
        $ready = [];
        foreach (array_chunk(array_values(array_unique($versions)), 500) as $batch) {
            $ready += $this->readyBatch($batch, $lock);
        }

        return $ready;
    }

    /**
     * @param non-empty-list<int> $versions Fixed problem version IDs.
     * @param bool $lock Hold shared locks.
     * @return array<int, Metadata>
     */
    private function readyBatch(array $versions, bool $lock): array
    {
        $marks = implode(',', array_fill(0, count($versions), '?'));
        $readLock = $this->sharedLock($lock);
        $reviews = $this->db->execute(
            "SELECT v.id AS version_id, r.id AS review_id, r.reviewed_at
             FROM question_versions v JOIN quality_reviews r ON r.id = v.approved_quality_review_id
             WHERE v.id IN ($marks) AND r.question_version_id = v.id AND r.content_hash = v.content_hash
                 AND r.review_type = 'INDEPENDENT_AI' AND r.result IN ('PASS', 'WARN')"
            . $readLock,
            $versions,
        )->fetchAll('assoc');
        if (!$reviews) {
            return [];
        }
        $sources = $this->sources(array_map('intval', array_column($reviews, 'version_id')), $lock);
        $items = $this->items(array_map('intval', array_column($reviews, 'review_id')), $lock);
        $ready = [];
        foreach ($reviews as $review) {
            $version = (int)$review['version_id'];
            $verifiedAt = self::verifiedAt((string)$review['reviewed_at']);
            if (
                $verifiedAt !== null && self::hasEvidence($sources[$version] ?? [])
                && self::checksPass($items[(int)$review['review_id']] ?? [])
            ) {
                $ready[$version] = ['sources' => $sources[$version], 'verified_at' => $verifiedAt];
            }
        }

        return $ready;
    }

    /**
     * Reject unavailable quality metadata before grading or saving an unconfirmed answer.
     *
     * @param int $version Fixed problem version.
     * @return void
     */
    public function requireReady(int $version): void
    {
        if (!isset($this->ready([$version], true)[$version])) {
            throw new ServiceUnavailableException('問題の品質情報を確認できません。時間をおいて再試行してください。');
        }
    }

    /**
     * Build the explanation only for the persisted answer of the authorized, visible slot.
     *
     * @param \App\Service\Question\Question $question Question obtained through the publication gate.
     * @param list<int> $order Fixed choice order.
     * @param Grade|null $answer Committed grade for the fixed slot.
     * @return Explanation|null
     */
    public function forSavedAnswer(Question $question, array $order, ?array $answer): ?array
    {
        if ($answer === null) {
            return null;
        }
        $explanation = $question->afterAnswer(static fn(): array => $answer, $order);
        $metadata = $this->ready([$answer['version_id']])[$answer['version_id']] ?? null;
        if ($explanation === null || $metadata === null) {
            throw new ServiceUnavailableException('現在、解説を表示できません。時間をおいて再読み込みしてください。');
        }

        return array_replace($explanation, [
            'sources' => $metadata['sources'], 'verified_date' => $metadata['verified_at'],
        ]);
    }

    /**
     * Display an unanswered slot of an authorized, submitted test.
     *
     * @param \App\Service\Question\Question $question Currently visible fixed question.
     * @param list<int> $order Fixed choice order.
     * @param int $version Fixed version ID.
     * @return Explanation
     */
    public function forUnansweredTestSlot(Question $question, array $order, int $version): array
    {
        $metadata = $this->ready([$version])[$version] ?? null;
        if ($metadata === null) {
            throw new ServiceUnavailableException('現在、解説を表示できません。時間をおいて再読み込みしてください。');
        }

        return $question->review($order) + [
            'sources' => $metadata['sources'], 'verified_date' => $metadata['verified_at'],
        ];
    }

    /**
     * Commit the quality decision and question-version publication together.
     * The approval workflow must authorize the actor and supply the applicable mandatory checks
     * from its trusted ruleset, along with the explicit review selected at approval.
     *
     * @param int $version Version being approved.
     * @param int $review Selected review ID.
     * @param string $ruleVersion Applicable ruleset identifier.
     * @param list<string> $requiredChecks Mandatory check codes from the ruleset.
     * @return void
     */
    public function publish(int $version, int $review, string $ruleVersion, array $requiredChecks): void
    {
        if (!$requiredChecks || trim($ruleVersion) === '') {
            throw new DomainException('公開承認には検証ルールと必須項目が必要です。');
        }
        $this->db->transactional(function () use ($version, $review, $ruleVersion, $requiredChecks): void {
            $writeLock = $this->db->getDriver() instanceof Mysql ? ' FOR UPDATE' : '';
            $row = $this->db->execute(
                'SELECT status, approved_quality_review_id FROM question_versions WHERE id = ?' . $writeLock,
                [$version],
            )->fetch('assoc');
            if (
                !$row || $row['status'] !== 'DRAFT'
                || $row['approved_quality_review_id'] !== null
            ) {
                throw new DomainException('公開承認できる問題版ではありません。');
            }
            $record = $this->db->execute(
                "SELECT r.reviewed_at FROM quality_reviews r JOIN question_versions v ON v.id = r.question_version_id
                 WHERE r.id = ? AND v.id = ? AND r.content_hash = v.content_hash AND r.rule_version = ?
                    AND r.review_type = 'INDEPENDENT_AI' AND r.result IN ('PASS', 'WARN')"
                . $this->sharedLock(true),
                [$review, $version, $ruleVersion],
            )->fetch('assoc');
            $items = $this->items([$review], true)[$review] ?? [];
            if (
                !$record || self::verifiedAt((string)$record['reviewed_at']) === null
                || !self::checksPass($items) || array_diff($requiredChecks, array_column($items, 'check_code'))
                || !self::hasEvidence($this->sources([$version], true)[$version] ?? [])
            ) {
                throw new DomainException('採用レビューまたは根拠資料が公開条件を満たしていません。');
            }
            $this->db->update('question_versions', [
                'approved_quality_review_id' => $review,
                'status' => 'PUBLISHED',
            ], ['id' => $version]);
        });
    }

    /**
     * @param non-empty-list<int> $versions Problem version IDs.
     * @param bool $lock Hold shared locks.
     * @return array<int,list<Source>>
     */
    private function sources(array $versions, bool $lock): array
    {
        $marks = implode(',', array_fill(0, count($versions), '?'));
        $rows = $this->db->execute(
            "SELECT link.question_version_id, s.title, s.url, link.reference_location, link.purpose
             FROM question_version_sources link JOIN sources s ON s.id = link.source_id
             WHERE link.question_version_id IN ($marks) ORDER BY link.id" . $this->sharedLock($lock),
            $versions,
        )->fetchAll('assoc');
        $sources = [];
        foreach ($rows as $row) {
            $url = (string)$row['url'];
            $title = (string)$row['title'];
            $location = (string)$row['reference_location'];
            if (!QuestionMarkdown::isAllowedLink($url) || trim($title) === '' || trim($location) === '') {
                continue;
            }
            $sources[(int)$row['question_version_id']][] = [
                'title' => $title, 'url' => $url, 'reference_location' => $location,
                'purpose' => (string)$row['purpose'],
            ];
        }

        return $sources;
    }

    /**
     * @param list<int> $reviews Adopted review IDs.
     * @param bool $lock Hold shared locks.
     * @return array<int,list<array<string,mixed>>>
     */
    private function items(array $reviews, bool $lock): array
    {
        if (!$reviews) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($reviews), '?'));
        $rows = $this->db->execute(
            "SELECT quality_review_id, check_code, result, resolution, resolved_by, resolved_at
             FROM quality_review_items WHERE quality_review_id IN ($marks)" . $this->sharedLock($lock),
            $reviews,
        )->fetchAll('assoc');
        $items = [];
        foreach ($rows as $row) {
            $items[(int)$row['quality_review_id']][] = $row;
        }

        return $items;
    }

    /** @param list<Source> $sources Version sources. */
    private static function hasEvidence(array $sources): bool
    {
        return array_intersect(['ANSWER', 'EXPLANATION'], array_column($sources, 'purpose')) !== [];
    }

    /** @param list<array<string,mixed>> $items Review items, with N/A reason stored in resolution. */
    private static function checksPass(array $items): bool
    {
        foreach ($items as $item) {
            $justification = trim((string)$item['resolution']) !== '';
            $valid = match ($item['result']) {
                'PASS' => true,
                'N/A' => $justification,
                'WARN' => $justification && (int)$item['resolved_by'] > 0
                    && self::verifiedAt((string)$item['resolved_at']) !== null,
                default => false,
            };
            if (!$valid) {
                return false;
            }
        }

        return $items !== [];
    }

    /** @param string $value UTC MySQL date-time with optional fractional seconds. */
    private static function verifiedAt(string $value): ?string
    {
        $format = str_contains($value, '.') ? 'Y-m-d H:i:s.u' : 'Y-m-d H:i:s';
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format($format) !== $value || (int)$date->format('Y') < 1000) {
            return null;
        }

        return $date->format('Y-m-d\TH:i:s.u\Z');
    }

    /** @param bool $lock Hold shared locks. */
    private function sharedLock(bool $lock): string
    {
        return $lock && $this->db->getDriver() instanceof Mysql ? ' FOR SHARE' : '';
    }
}
