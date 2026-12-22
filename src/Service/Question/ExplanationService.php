<?php
declare(strict_types=1);

namespace App\Service\Question;

use App\Service\Content\Aut017Groups;
use App\Service\Content\Aut017Media;
use App\Service\Content\AutContentPackage;
use App\Service\Content\AutPublication;
use App\Service\Content\AutQualityRule;
use App\Service\Content\Cnt122QualityRule;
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
 * @phpstan-type Source array{title:string,url:?string,reference_location:string,purpose:string}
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
     * Check the explicit adoption target under the writer transaction.
     *
     * @param list<string> $requiredChecks Trusted mandatory check codes.
     */
    public function checkReview(
        int $version,
        int $review,
        string $ruleVersion,
        array $requiredChecks,
        string $reviewType = 'INDEPENDENT_AI',
    ): void {
        if (!$requiredChecks || trim($ruleVersion) === '') {
            throw new DomainException('承認済みの必須検証項目を確認してください。');
        }
        $record = $this->db->execute(
            "SELECT r.reviewed_at FROM quality_reviews r JOIN question_versions v ON v.id = r.question_version_id
             WHERE r.id = ? AND v.id = ? AND r.content_hash = v.content_hash AND r.rule_version = ?
                AND r.review_type = ? AND r.result IN ('PASS', 'WARN')"
            . $this->sharedLock(true),
            [$review, $version, $ruleVersion, $reviewType],
        )->fetch('assoc');
        $items = $this->items([$review], true)[$review] ?? [];
        if (
            !$record || self::verifiedAt((string)$record['reviewed_at']) === null
            || !self::checksPass($items) || array_diff($requiredChecks, array_column($items, 'check_code'))
            || !self::hasEvidence($this->sources([$version], true)[$version] ?? [])
        ) {
            throw new DomainException('採用レビューまたは根拠資料が公開条件を満たしていません。');
        }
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
            "SELECT v.id AS version_id, r.id AS review_id, r.reviewed_at,r.review_type,r.rule_version
             FROM question_versions v JOIN quality_reviews r ON r.id = v.approved_quality_review_id
             WHERE v.id IN ($marks) AND r.question_version_id = v.id AND r.content_hash = v.content_hash
                 AND ((r.review_type = 'INDEPENDENT_AI' AND r.result IN ('PASS', 'WARN'))
                     OR (r.review_type = ? AND r.result = 'PASS' AND r.import_batch_id IS NULL))"
            . $readLock,
            [...$versions, AutPublication::TYPE],
        )->fetchAll('assoc');
        if (!$reviews) {
            return [];
        }
        $sources = $this->sources(array_map('intval', array_column($reviews, 'version_id')), $lock);
        $items = $this->items(array_map('intval', array_column($reviews, 'review_id')), $lock);
        $automatic = array_filter($reviews, static fn($r) => $r['review_type'] === AutPublication::TYPE);
        $contracts = [];
        if ($automatic) {
            $ids = array_map('intval', array_column($automatic, 'version_id'));
            $places = implode(',', array_fill(0, count($ids), '?'));
            $events = $this->db->execute(
                "SELECT target_id,reason FROM publication_events WHERE target_type='question_versions'
                    AND action='adopt-preregistration' AND target_id IN ($places)" . $readLock,
                $ids,
            )->fetchAll('assoc');
            foreach ($events as $event) {
                $data = json_decode($event['reason'], true);
                if (isset($data['review'], $data['record']['contract'])) {
                    $contracts[$event['target_id']][$data['review']] = $data['record'];
                }
            }
        }
        $ready = [];
        foreach ($reviews as $review) {
            $version = (int)$review['version_id'];
            if ($review['review_type'] === AutPublication::TYPE) {
                $record = $contracts[$version][$review['review_id']] ?? [];
                $required = match ($review['rule_version']) {
                    AutQualityRule::BATCH => AutQualityRule::REQUIRED,
                    Aut017Media::RULE, Aut017Groups::RULE => Aut017Media::checks(!empty($record['media_hashes'])),
                    AutContentPackage::RULE_VERSION, AutQualityRule::VERSION => Cnt122QualityRule::CHECKS,
                    default => [],
                };
                $rows = $items[(int)$review['review_id']] ?? [];
                if ($review['rule_version'] === Aut017Groups::RULE && isset($record['group'])) {
                    array_push($required, ...Aut017Groups::CHECKS);
                }
                $batchRules = [AutQualityRule::BATCH, Aut017Media::RULE, Aut017Groups::RULE];
                $batch = in_array($review['rule_version'], $batchRules, true);
                if (
                    ($record['contract'] ?? null) !== ($batch ? AutPublication::BATCH : AutPublication::CONTRACT)
                    || ($record['rule_version'] ?? null) !== $review['rule_version']
                    || ($batch && (($record['required_checks'] ?? null) !== $required || isset($record['score'])))
                    || !$required || count($rows) !== count($required)
                    || array_diff($required, array_column($rows, 'check_code'))
                    || ($batch && array_diff(array_column($rows, 'result'), ['PASS']))
                ) {
                    continue;
                }
            }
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
     * @param non-empty-list<int> $versions Problem version IDs.
     * @param bool $lock Hold shared locks.
     * @return array<int,list<Source>>
     */
    private function sources(array $versions, bool $lock): array
    {
        $marks = implode(',', array_fill(0, count($versions), '?'));
        $rows = $this->db->execute(
            "SELECT link.question_version_id, s.title, s.url, s.public_url, link.reference_location, link.purpose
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
            $publicUrl = $row['public_url'];
            $sources[(int)$row['question_version_id']][] = [
                'title' => $title,
                'url' => is_string($publicUrl) && QuestionMarkdown::isAllowedLink($publicUrl) ? $publicUrl : null,
                'reference_location' => $location,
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
