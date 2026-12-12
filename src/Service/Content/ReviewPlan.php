<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use Cake\Database\Connection;
use DateTimeImmutable;
use DateTimeZone;

/** One immutable independent assessment per question version in the uploaded package. */
final class ReviewPlan
{
    /**
     * @var array<string,int>
     */
    public array $counts = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'warnings' => 0, 'errors' => 0];
    /**
     * @var list<array<string,mixed>>
     */
    public array $diff = [];
    /**
     * @var list<array<string,string>>
     */
    public array $issues = [];
    /**
     * @var array<int,array<string,mixed>>
     */
    private array $targets = [];

    /** Validate without changing question or review history. */
    public function __construct(private Connection $db, private ImportPackage $package)
    {
        $version = $package->data['rule_version'];
        $cnt122 = $version === Cnt122QualityRule::VERSION;
        foreach ($package->data['reviews'] as $i => $r) {
            $path = "reviews/$i";
            try {
                if (in_array($version, [AutQualityRule::VERSION, AutQualityRule::BATCH], true)) {
                    throw new AdminDenied('正式登録前ルールは手動レビュー経路では登録できません。', 422);
                }
                if (in_array($version, AutQualityRule::NON_MANUAL_VERSIONS, true)) {
                    throw new AdminDenied('候補ルールは登録できません。', 422);
                }
                if (
                    $cnt122 && (!Cnt122QualityRule::matchesWebEnvironment($package->data['environment'] ?? null)
                    || $r['certification'] !== Cnt122QualityRule::CERTIFICATION
                    || $r['exam'] !== Cnt122QualityRule::EXAM)
                ) {
                    throw new AdminDenied('CNT122-1.0の承認範囲または登録先環境が一致しません。', 422);
                }
                $target = ReviewTarget::inspect($db, $r);
                $id = (int)$target['id'];
                $addition = $target['status'] === 'PUBLISHED' && $target['approved_quality_review_id'] !== null
                    && $target['inclusion_status'] === 'DRAFT' && $target['active'] === null;
                $draft = in_array($target['status'], ['DRAFT', 'REVIEWING'], true)
                    && $target['approved_quality_review_id'] === null;
                if (isset($this->targets[$id]) || (!$draft && !$addition)) {
                    throw new AdminDenied('この問題版へのレビューを登録できません。', 409);
                }
                $codes = array_column($r['checks'], 'check_code');
                $reviewed = new DateTimeImmutable($r['reviewed_at']);
                $blindAt = new DateTimeImmutable($r['blind_answered_at']);
                if (
                    count(array_unique($codes)) !== count($codes) || in_array('SYSTEM_BODY_MATCH', $codes, true)
                    || $reviewed > new DateTimeImmutable() || $blindAt > $reviewed
                    || $blindAt < new DateTimeImmutable($target['registered_at'], new DateTimeZone('UTC'))
                    || ($target['recheck_after'] !== null
                        && $blindAt < new DateTimeImmutable($target['recheck_after'], new DateTimeZone('UTC')))
                    || ($addition
                        && $blindAt < new DateTimeImmutable($target['inclusion_modified'], new DateTimeZone('UTC')))
                    || ($target['status'] === 'DRAFT'
                        && $blindAt < new DateTimeImmutable($target['modified'], new DateTimeZone('UTC')))
                    || (int)substr($r['reviewed_at'], 0, 4) < 1000
                ) {
                    throw new AdminDenied('項目コードまたは実際のレビュー日時を確認してください。', 422);
                }
                if ($cnt122 && $this->hasReviewAtOrAfter($id, (int)$target['inclusion'], $reviewed)) {
                    throw new AdminDenied('同じ収録先に同時刻またはより新しいレビューがあります。', 409);
                }
                foreach ($r['checks'] as $check) {
                    if (
                        in_array($check['result'], ['PASS', 'WARN', 'FAIL'], true)
                        && !array_filter($check['evidence'], static fn($value) => trim($value) !== '')
                    ) {
                        throw new AdminDenied('検証した項目には根拠を記録してください。', 422);
                    }
                    if ($check['result'] === 'N/A' && !trim($check['reason'])) {
                        throw new AdminDenied('適用外理由を入力してください。', 422);
                    }
                    if (
                        $cnt122 && !Cnt122QualityRule::allowsResult(
                            $check['check_code'],
                            $check['result'],
                            $target['has_media'],
                        )
                    ) {
                        throw new AdminDenied('必須項目または媒体の適用外判定を確認してください。', 422);
                    }
                }
                unset($target['has_media']);
                $this->targets[$id] = $target + ['scope_only' => $addition];
                $changes = [['field' => 'score', 'from' => '', 'to' => $r['score']]];
                foreach ($r['checks'] as $check) {
                    $changes[] = ['field' => $check['check_code'], 'from' => '', 'to' => $check['result']
                        . ' ' . $check['findings'] . ' ' . implode('、', $check['evidence'])];
                }
                $this->diff[] = ['path' => $path, 'target' => $r['question_code'] . '/' . $r['version_no'],
                    'action' => 'created', 'changes' => $changes];
                $this->counts['created']++;
                if ($target['similar']) {
                    $this->counts['warnings']++;
                    $this->issues[] = ['severity' => 'WARN', 'path' => $path, 'code' => 'SYSTEM_BODY_MATCH',
                        'message' => '本文一致 ' . implode(', ', $target['similar'])];
                }
            } catch (AdminDenied $e) {
                $this->counts['errors']++;
                $this->issues[] = ['severity' => 'ERROR', 'path' => $path, 'code' => 'REVIEW',
                    'message' => $e->getMessage()];
            }
        }
    }

    /** ReviewTarget holds the version lock during preview and commit. */
    private function hasReviewAtOrAfter(int $version, int $inclusion, DateTimeImmutable $reviewedAt): bool
    {
        $reviewedUtc = $reviewedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');

        return (bool)$this->db->execute(
            "SELECT r.id FROM quality_reviews r JOIN import_batches b ON b.id=r.import_batch_id
            WHERE r.question_version_id=? AND r.reviewed_at>=?
            AND CAST(JSON_UNQUOTE(JSON_EXTRACT(b.validation_result,
                CONCAT('$.reviews.\"',r.id,'\".inclusion_id'))) AS UNSIGNED)=?
            LIMIT 1 FOR UPDATE",
            [$version, $reviewedUtc, $inclusion],
        )->fetchColumn(0);
    }

    /** Include workflow changes and every resolved target in the confirmation. */
    public function revision(): string
    {
        return ImportPackage::digest([$this->targets, $this->issues]);
    }

    /** @return array<int,array<string,mixed>> Immutable score, evidence and suitability accompanying each review. */
    public function apply(int $batch): array
    {
        $records = [];
        foreach (array_values($this->targets) as $i => $target) {
            $r = $this->package->data['reviews'][$i];
            $checks = $r['checks'];
            if ($target['similar']) {
                $checks[] = ['check_code' => 'SYSTEM_BODY_MATCH', 'result' => 'WARN', 'findings' => '本文一致',
                    'evidence' => $target['similar']];
            }
            $results = array_column($checks, 'result');
            $blind = $r['blind_answer_ids'];
            sort($blind, SORT_STRING);
            $failed = $blind !== $target['correct'] || $r['score'] < 90 || $r['major_defects']
                || trim((string)$r['suitability_evidence']) === ''
                || array_intersect(['FAIL', 'NOT_CHECKED'], $results);
            $result = $failed ? 'FAIL' : (in_array('WARN', $results, true) ? 'WARN' : 'PASS');
            $at = (new DateTimeImmutable($r['reviewed_at']))->setTimezone(new DateTimeZone('UTC'));
            $this->db->execute(
                'INSERT INTO quality_reviews (question_version_id,review_type,model_name,rule_version,
                content_hash,reviewed_at,result,import_batch_id,created)
                VALUES (?,?,?,?,UNHEX(?),?,?,?,UTC_TIMESTAMP(6))',
                [$target['id'], $r['review_type'], $r['model_name'], $this->package->data['rule_version'],
                $r['content_hash'],
                $at->format('Y-m-d H:i:s.u'),
                $result,
                $batch],
            );
            $id = (int)$this->db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
            foreach ($checks as $check) {
                $this->db->execute(
                    'INSERT INTO quality_review_items
                    (quality_review_id,check_code,result,findings,evidence,resolution,created,modified)
                    VALUES (?,?,?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
                    [$id, $check['check_code'], $check['result'],
                        $check['findings'], json_encode($check['evidence'], JSON_THROW_ON_ERROR),
                    $check['result'] === 'N/A' ? $check['reason'] : null],
                );
            }
            if (!$target['scope_only']) {
                $this->db->execute("UPDATE question_versions SET status='REVIEWING',modified=UTC_TIMESTAMP(6)
                    WHERE id=?", [$target['id']]);
                if ($failed) {
                    $this->db->execute("UPDATE question_versions SET status='REJECTED' WHERE id=?", [$target['id']]);
                }
            }
            $records[$id] = $r + ['scope_hash' => $target['scope_hash'], 'inclusion_id' => (int)$target['inclusion'],
                'scope_only' => $target['scope_only']];
            if ($this->package->data['rule_version'] === Cnt122QualityRule::VERSION) {
                $records[$id]['environment'] = $this->package->data['environment'];
            }
        }

        return $records;
    }
}
