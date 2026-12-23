<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use App\Service\Admin\AutProduction;
use App\Service\Admin\QuestionScope;
use App\Service\Content\Queue\ApprovedRegistration;
use App\Service\Deletion\MemberAdmission;
use App\Service\Drive\Aut017Jobs;
use App\Service\Drive\Aut017Package;
use Cake\Database\Connection;
use Closure;
use Throwable;

/** Read and revalidate the original AUT-005 receipt and its current publication target. */
final class AutPublication
{
    public const TYPE = 'AUT_PREREGISTRATION';
    public const BATCH = 'aut-preregistration-publication-2';
    public const CONTRACT = 'aut-preregistration-publication-1';
    public const REASON = '自動制作問題の公開承認';
    public const PAGE_SIZE = 100;
    public const DISPLAY_PAGE_SIZE = 20;

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $lockedReceipts = [];

    /**
     * The optional rule is a dependency for the isolated MySQL harness. Web requests never supply it.
     *
     * @param \Closure(array<string,mixed>):bool|null $isolatedRule Fixture policy.
     */
    public function __construct(
        private Connection $db,
        private ?Closure $isolatedRule = null,
        private ?string $isolatedPrivate = null,
    ) {
    }

    /**
     * One package and one page are shown at a time. Counts cover the whole displayed package.
     *
     * @return array<string,mixed>
     */
    public function dashboard(
        int $resultId,
        int $before,
        int $page,
        bool $owner,
        ?QuestionScope $scope = null,
        int $pageSize = self::PAGE_SIZE,
    ): array {
        $scopeSql = '';
        $scopeParams = [];
        if ($scope !== null) {
            $scopeSql = 'AND (EXISTS (SELECT 1 FROM aut_preregistration_reviews m
                JOIN exam_questions i ON i.id=m.exam_question_id JOIN exam_versions e ON e.id=i.exam_version_id
                WHERE m.result_id=r.id AND e.certification_id=? AND (? IS NULL OR e.id=?))
                OR (j.id IS NOT NULL AND c.id=? AND (? IS NULL OR e.id=?)))';
            $scopeParams = [$scope->certification, $scope->exam, $scope->exam,
                $scope->certification, $scope->exam, $scope->exam];
        }
        $receiptFields = "SELECT r.id,r.status,r.processed_at,c.name AS certification_name,e.name AS exam_name,
            j.request_uuid, j.status AS job_status,
            COALESCE(JSON_UNQUOTE(JSON_EXTRACT(r.result,'$.aut017')), '') AS aut017,
            CASE WHEN JSON_VALID(CONVERT(r.reviews USING utf8mb4))
                THEN JSON_UNQUOTE(JSON_EXTRACT(CONVERT(r.reviews USING utf8mb4),'$.created_at'))
            END AS created_at
            FROM aut_registration_results r
            LEFT JOIN exam_questions i ON i.id=(
                SELECT a.exam_question_id FROM aut_preregistration_reviews a
                WHERE a.result_id=r.id ORDER BY a.question_version_id LIMIT 1
            )
            LEFT JOIN aut_jobs j ON j.registration_result_id=r.id
            LEFT JOIN aut_profiles p ON p.id=j.profile_id
            LEFT JOIN exam_versions e ON e.id=COALESCE(i.exam_version_id,p.exam_version_id)
            LEFT JOIN certifications c ON c.id=e.certification_id";
        $receipts = $this->db->execute(
            "$receiptFields WHERE r.id<? $scopeSql ORDER BY r.id DESC LIMIT 21",
            [$before, ...$scopeParams],
        )->fetchAll('assoc');
        $older = count($receipts) > 20 ? (int)$receipts[19]['id'] : null;
        $receipts = array_column(array_slice($receipts, 0, 20), null, 'id');
        if ($resultId === 0) {
            $resultId = (int)(array_key_first($receipts) ?? 0);
        } elseif (!isset($receipts[$resultId])) {
            $selected = $this->db->execute(
                "$receiptFields WHERE r.id=? $scopeSql",
                [$resultId, ...$scopeParams],
            )->fetch('assoc');
            if ($selected) {
                $receipts = [$resultId => $selected] + $receipts;
            } else {
                $resultId = 0;
            }
        }
        $package = $resultId ? $this->receiptRow($resultId, false) : null;
        $job = $package ? $this->publicationJob((int)$package['id'], false) : null;
        $hold = $job === null ? [] : Aut017Jobs::conditions($job)['publication_hold'] ?? [];
        $receipt = null;
        $issue = null;
        $counts = ['published' => 0, 'pending' => 0, 'held' => 0];
        $rows = $candidates = $warnings = [];
        $pages = 1;
        if ($package && $package['status'] === 'REGISTERED') {
            try {
                $receipt = $this->documents($package);
            } catch (AdminDenied $error) {
                $issue = $error->getMessage();
            }
            if ($hold['active'] ?? false) {
                $issue = '依頼の未公開問題を公開保留中です。';
            }
            $mapping = $this->mappings($resultId, false);
            if ($receipt !== null && !$this->sameMemberSet($receipt, array_column($mapping, 'production_id'))) {
                $issue = '登録結果と問題版・収録の対応件数が一致しません。';
            }
            $pages = max(1, (int)ceil(count($mapping) / $pageSize));
            $page = min($page, $pages);
            foreach (array_values($mapping) as $index => $row) {
                $version = (int)$row['question_version_id'];
                $row['review'] = $receipt['reviews'][$row['production_id']] ?? null;
                $row['item'] = $receipt['items'][$row['production_id']] ?? null;
                $row['content'] = null;
                $row['basis'] = null;
                $row['maintenance'] = null;
                $row['blocked'] = $issue;
                $state = 'held';
                $visible = intdiv($index, $pageSize) + 1 === $page;
                if ($row['status'] === 'PUBLISHED' && $row['inclusion_status'] === 'ACTIVE') {
                    $state = 'published';
                    if ($hold['active'] ?? false) {
                        $row['blocked'] = null;
                    }
                } elseif ($receipt !== null && $issue === null) {
                    try {
                        [$target, $basis] = $this->inspect($receipt, $row, false);
                        $this->requireWorkflow($target, false);
                        $row['basis'] = $basis;
                        $row['group_id'] = $target['group_id'] ?? null;
                        $state = 'pending';
                        if ($owner) {
                            $candidates[$version . ':' . $basis['revision']] = [
                                'target' => $row['certification_id'] . ':' . $row['exam_id'],
                                'certification' => $row['certification_name'], 'exam' => $row['exam_name'],
                                'certDraft' => $row['cert_status'] === 'DRAFT',
                                'examDraft' => $row['exam_status'] === 'DRAFT',
                                'replacement' => $target['active'] === null ? null : [
                                    'body' => mb_strimwidth($target['content']['body'], 0, 96, '…'),
                                    'prior' => (int)$row['prior_no'], 'version' => (int)$row['version_no'],
                                    'change' => $target['change_type'], 'reason' => $target['change_reason'],
                                ],
                            ];
                        }
                    } catch (AdminDenied $error) {
                        $row['blocked'] = $error->getMessage();
                    }
                }
                $counts[$state]++;
                if ($row['blocked'] !== null) {
                    // The full message (including any matching codes) is available in the row details.
                    $message = str_starts_with($row['blocked'], '本文一致候補があります。')
                        ? '本文一致候補があります。' : $row['blocked'];
                    $warnings[$message] = ($warnings[$message] ?? 0) + 1;
                }
                if ($visible) {
                    $row['content'] = $target['content'] ?? QuestionContent::read($this->db, $version);
                    if (
                        $owner && $row['approved_quality_review_id'] && (
                        $row['status'] === 'SUSPENDED'
                        || ($row['status'] === 'PUBLISHED' && $row['inclusion_status'] === 'SUSPENDED')
                        )
                    ) {
                        $row['maintenance'] = (new Publication($this->db))->autMaintenance(
                            (int)$row['approved_quality_review_id'],
                        );
                    }
                    $row['state'] = $state;
                    $rows[] = $row;
                }
                unset($target);
            }
        }

        return compact(
            'receipts',
            'older',
            'package',
            'receipt',
            'rows',
            'counts',
            'page',
            'pages',
            'owner',
            'issue',
            'candidates',
            'warnings',
            'job',
            'hold',
        );
    }

    /** @return array<string,mixed>|null */
    private function publicationJob(int $result, bool $lock): ?array
    {
        return $this->db->execute(
            'SELECT id,issued_conditions FROM aut_jobs WHERE registration_result_id=?' . ($lock ? ' FOR UPDATE' : ''),
            [$result],
        )->fetch('assoc') ?: null;
    }

    /** Check every publication entry point, including a manual review of an AUT draft. */
    public function requireVersionOpen(int $id): void
    {
        $jobs = $this->db->execute(
            'SELECT j.issued_conditions FROM aut_jobs j JOIN aut_preregistration_reviews a
             ON a.result_id=j.registration_result_id WHERE a.question_version_id=? FOR UPDATE',
            [$id],
        )->fetchAll('assoc');
        foreach ($jobs as $job) {
            $this->requireOpen($job);
        }
    }

    /** @param array<string,mixed>|null $job Execution row. */
    private function requireOpen(?array $job): void
    {
        if ($job !== null && AutProduction::publicationHeld(Aut017Jobs::conditions($job))) {
            throw new AdminDenied('依頼の未公開問題を公開保留中です。', 409);
        }
    }

    /**
     * Resolve only explicit selections, under the authenticated write transaction.
     *
     * @param array<string,mixed> $input Submitted selections and optional version decisions.
     * @return array<int,array{array<string,mixed>,array<string,mixed>,array<string,mixed>}>
     */
    public function select(array $input, ?QuestionScope $scope = null): array
    {
        $id = self::id($input['result'] ?? null);
        $selected = $input['selected'] ?? [];
        if ($id === null || !is_array($selected) || !$selected || count($selected) > self::PAGE_SIZE) {
            throw new AdminDenied('公開対象を1〜100件選択してください。', 422);
        }
        $claims = [];
        foreach ($selected as $selection) {
            if (!is_string($selection) || !preg_match('/\A([1-9][0-9]*):([a-f0-9]{64})\z/', $selection, $parts)) {
                throw new AdminDenied('選択した公開対象を確認してください。', 422);
            }
            $version = self::id($parts[1]);
            if ($version === null || isset($claims[$version])) {
                throw new AdminDenied('公開対象または重複選択を確認してください。', 422);
            }
            $claims[$version] = $parts[2];
        }
        ksort($claims, SORT_NUMERIC);
        $receipt = $this->lockedReceipt($id);
        $mapping = $this->mappings($id, true, array_keys($claims));
        $targets = [];
        foreach ($claims as $version => $revision) {
            $member = $mapping[$version] ?? null;
            if (
                $member === null || ($scope !== null && ((int)$member['certification_id'] !== $scope->certification
                    || ($scope->exam !== null && (int)$member['exam_id'] !== $scope->exam)))
            ) {
                throw new AdminDenied('選択した問題が登録結果と一致しません。', 409);
            }
            try {
                [$target, $basis] = $this->inspect($receipt, $member, true);
                $this->requireWorkflow($target, true);
            } catch (AdminDenied $error) {
                throw new AdminDenied($error->getMessage(), 409);
            }
            if (!hash_equals($basis['revision'], $revision)) {
                throw new AdminDenied('画面表示後に問題・収録・品質証跡が変更されました。再確認してください。', 409);
            }
            $targets[$version] = [$target, $basis, $receipt['reviews'][$member['production_id']]];
        }

        return $targets;
    }

    /**
     * Revalidate the adopted review against the same locked originals and current workflow.
     *
     * @param array<string,mixed> $adopted Current quality review, items and immutable adoption record.
     * @return array<string,mixed>
     */
    public function recheck(array $adopted, bool $resuming): array
    {
        $record = $adopted['record'];
        $id = (int)$record['registration_result_id'];
        $receipt = $this->lockedReceipt($id);
        $version = (int)$record['version_id'];
        $member = $this->mappings($id, true, [$version])[$version] ?? null;
        if ($member === null) {
            throw new AdminDenied('採用レビューの登録結果が見つかりません。', 409);
        }
        [$target, $basis] = $this->inspect($receipt, $member, true, (int)$adopted['id'], $resuming);
        if (!$resuming) {
            $this->requireWorkflow($target, true);
        }
        unset($basis['revision']);
        if (ImportPackage::digest($record) !== ImportPackage::digest($basis)) {
            throw new AdminDenied('採用レビューの証跡が変更されました。', 409);
        }

        $review = $receipt['reviews'][$member['production_id']];
        $checks = array_column($review['checks'], null, 'check_code');
        if (
            $adopted['result'] !== 'PASS' || $adopted['rule_version'] !== $basis['rule_version']
            || $adopted['reviewed_at'] !== AutContentPackage::instant($review['reviewed_at'])->format('Y-m-d H:i:s.u')
            || count($adopted['items']) !== count($checks)
        ) {
            throw new AdminDenied('採用レビューの内容が原本と一致しません。', 409);
        }
        foreach ($adopted['items'] as $item) {
            $check = $checks[$item['check_code']] ?? null;
            if (
                $check === null || $item['result'] !== $check['result'] || $item['findings'] !== $check['findings']
                || json_decode($item['evidence'], true) !== $check['evidence']
                || $item['resolution'] !== ($check['result'] === 'N/A' ? $check['reason'] : null)
                || $item['resolved_at'] !== null || $item['resolved_by'] !== null
            ) {
                throw new AdminDenied('採用レビューのチェックが原本と一致しません。', 409);
            }
        }

        return $target;
    }

    /** Clear transaction-local originals before a new writer operation. */
    public function reset(): void
    {
        $this->lockedReceipts = [];
    }

    /** Parse an integer ID without overflow or numeric aliases. */
    public static function id(mixed $input): ?int
    {
        $id = filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id === false ? null : $id;
    }

    /** @return array<string,mixed>|null */
    private function receiptRow(int $id, bool $lock): ?array
    {
        return $this->db->execute(
            'SELECT *,LOWER(HEX(zip_sha256)) AS zip_digest FROM aut_registration_results WHERE id=?'
            . ($lock ? ' FOR SHARE' : ''),
            [$id],
        )->fetch('assoc') ?: null;
    }

    /** @return array<string,mixed> */
    private function lockedReceipt(int $id): array
    {
        if (!isset($this->lockedReceipts[$id])) {
            $this->requireOpen($this->publicationJob($id, true));
            $receipt = $this->receiptRow($id, true);
            if (!$receipt || $receipt['status'] !== 'REGISTERED') {
                throw new AdminDenied('登録済みの制作パッケージを確認してください。', 409);
            }
            $documents = $this->documents($receipt);
            $members = $this->db->execute(
                'SELECT production_id FROM aut_preregistration_reviews WHERE result_id=? FOR SHARE',
                [$id],
            )->fetchAll('num');
            if (!$this->sameMemberSet($documents, array_column($members, 0))) {
                throw new AdminDenied('登録結果と問題版・収録の対応件数が一致しません。', 409);
            }
            $this->lockedReceipts[$id] = $documents;
        }

        return $this->lockedReceipts[$id];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function aut017Documents(array $row): array
    {
        $result = json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR);
        $document = json_decode($row['reviews'], true, 64);
        $evidence = json_decode($row['evidence'], true, 64);
        AutContentPackage::require(($document['format'] ?? null) === Aut017Registration::FORMAT
            && is_array($document['binding'] ?? null) && is_array($document['reviews'] ?? null)
            && is_array($evidence['items'] ?? null), '採用試行の登録証跡を読み取れません。');
        $binding = $document['binding'];
        $job = $this->db->execute(
            'SELECT j.request_uuid,j.issued_conditions,j.issued_revision_id,j.status,
                r.revision_no,r.approval_status,LOWER(HEX(r.settings_hash)) AS settings_hash,
                a.attempt_uuid,a.artifacts,e.code AS exam,c.code AS certification
             FROM aut_jobs j JOIN aut_job_attempts a ON a.job_id=j.id AND a.id=j.adopted_attempt_id
             JOIN aut_profile_revisions r ON r.id=j.issued_revision_id AND r.profile_id=j.profile_id
             JOIN aut_profiles p ON p.id=j.profile_id JOIN exam_versions e ON e.id=p.exam_version_id
             JOIN certifications c ON c.id=e.certification_id WHERE j.registration_result_id=?',
            [$row['id']],
        )->fetch('assoc');
        $conditions = $job ? json_decode($job['issued_conditions'], true, flags: JSON_THROW_ON_ERROR) : [];
        $entry = $conditions['entry'] ?? [];
        $artifacts = $job ? json_decode($job['artifacts'], true, flags: JSON_THROW_ON_ERROR) : [];
        $reviews = $document['reviews'];
        $items = $evidence['items'];
        $originals = $binding['originals'] ?? [];
        $zip = $conditions['publication']['zip_file'] ?? [];
        $receiptRole = ($conditions['format'] ?? null) === Aut017Package::SINGLE ? 'result' : 'evidence';
        $bound = match ($conditions['format'] ?? null) {
            Aut017Package::SINGLE => ($binding['publication_format'] ?? null) === Aut017Package::SINGLE
                && isset($zip['id'], $zip['size'], $zip['sha256Checksum'], $conditions['day_sha256'])
                && $conditions['day_sha256'] === $zip['sha256Checksum']
                && $zip['sha256Checksum'] === ($originals['request_zip']['sha256'] ?? null)
                && $zip['id'] === ($originals['request_zip']['file_id'] ?? null)
                && $zip['size'] === ($originals['request_zip']['size'] ?? null)
                && !isset($originals['queue']) && !isset($originals['day_zip']),
            Aut017Package::DAY => !isset($binding['publication_format'])
                && isset(
                    $conditions['day_sha256'],
                    $conditions['queue_file']['sha256Checksum'],
                    $entry['request']['sha256'],
                )
                && $conditions['day_sha256'] === ($originals['day_zip']['sha256'] ?? null)
                && $conditions['queue_file']['sha256Checksum'] === ($originals['queue']['sha256'] ?? null)
                && $entry['request']['sha256'] === ($binding['request_zip_sha256'] ?? null),
            default => false,
        };
        AutContentPackage::require(
            $job !== false && $job['approval_status'] === 'APPROVED'
            && in_array($job['status'], ['COMPLETED', 'PARTIALLY_COMPLETED'], true)
            && $job['request_uuid'] === $row['request_id'] && $job['request_uuid'] === $binding['request_uuid']
            && $job['attempt_uuid'] === $row['package_id'] && $job['attempt_uuid'] === $binding['attempt_id']
            && $job['certification'] === $binding['certification'] && $job['exam'] === $binding['exam']
            && $conditions['environment'] === $binding['environment']
            && $conditions['production_date'] === $binding['production_date'] && isset($conditions['confirmed_at'])
            && $conditions['revision_id'] === (int)$job['issued_revision_id']
            && (int)$job['revision_no'] === $binding['profile_revision']
            && $job['settings_hash'] === $binding['profile_sha256']
            && Aut017Quality::same(array_intersect_key($binding, $entry), array_diff_key($entry, ['request' => true]))
            && in_array($binding['quality_rule'], [AutQualityRule::BATCH, Aut017Media::RULE, Aut017Groups::RULE], true)
            && $binding['verification'] === 'AI_WORK_PROCESS'
            && $bound
            && ($artifacts['verified'] ?? false) === true
            && Aut017Quality::same($artifacts, $result['artifacts'] ?? null)
            && ($artifacts[$receiptRole]['sha256Checksum'] ?? null) === $row['zip_digest']
            && ($result['aut017'] ?? null) === Aut017Registration::FORMAT && $result['status'] === 'REGISTERED'
            && $result['request_id'] === $row['request_id'] && $result['package_id'] === $row['package_id']
            && $result['environment'] === $binding['environment'] && $result['zip_sha256'] === $row['zip_digest']
            && ($evidence['format'] ?? null) === Aut017Registration::FORMAT
            && $row['actor'] === AutRegistrationResults::ACTOR && $reviews && count($reviews) === count($items)
            && count($reviews) === ($result['counts']['registered'] ?? null) && !array_diff_key($reviews, $items)
            && $row['processed_at'] === AutContentPackage::instant($result['processed_at'])->format('Y-m-d H:i:s.u'),
            '発行時承認・採用試行・登録証跡が一致しません。',
        );
        $registered = [];
        foreach ($result['registered'] as $version) {
            $registered[$version['question_code']][$version['version_no']] = true;
        }
        AutContentPackage::require(count($registered) === count($reviews), '採用試行の登録件数が一致しません。');

        return [
            'id' => (int)$row['id'], 'format' => Aut017Registration::FORMAT, 'rule_version' => $binding['quality_rule'],
            'package_id' => $row['package_id'], 'request_id' => $row['request_id'], 'run_id' => $row['package_id'],
            'environment' => $binding['environment'],
            'certification' => $binding['certification'], 'exam' => $binding['exam'],
            'created_at' => $binding['started_at'],
            'registered_at' => $row['processed_at'], 'registered' => $registered,
            'reviews' => $reviews, 'items' => $items, 'quality_summary' => $evidence['quality_summary'],
            'documents' => [hash('sha256', $row['reviews']), hash('sha256', $row['evidence'])],
            'aut017_artifacts' => $artifacts,
        ];
    }

    /**
     * @param array<string,mixed> $receipt Validated package evidence.
     * @param list<string> $members Production IDs in the registration mapping.
     */
    private function sameMemberSet(array $receipt, array $members): bool
    {
        return count($receipt['reviews']) === count($members)
            && !array_diff_key($receipt['reviews'], array_fill_keys($members, true));
    }

    /**
     * @param list<int> $versions Explicitly selected version IDs, or all rows for the package view.
     * @return array<int,array<string,mixed>>
     */
    private function mappings(int $result, bool $lock, array $versions = []): array
    {
        $filter = $versions
            ? ' AND a.question_version_id IN (' . implode(',', array_fill(0, count($versions), '?')) . ')'
            : '';
        $rows = $this->db->execute(
            "SELECT a.*,LOWER(HEX(a.registered_version_hash)) AS version_hash,
                LOWER(HEX(a.registered_scope_hash)) AS scope_hash,
                v.status,v.version_no,v.change_type,v.change_reason,v.predecessor_version_id,
                prior.version_no AS prior_no,prior.id AS prior_id,
                q.code AS question_code,c.code AS certification,e.code AS exam,
                c.status AS cert_status,e.status AS exam_status,c.id AS certification_id,e.id AS exam_id,
                c.name AS certification_name,e.name AS exam_name,k.name AS knowledge_name,
                i.status AS inclusion_status,v.approved_quality_review_id
            FROM aut_preregistration_reviews a JOIN question_versions v ON v.id=a.question_version_id
            JOIN questions q ON q.id=v.question_id JOIN exam_questions i ON i.id=a.exam_question_id
            JOIN knowledge_items k ON k.id=v.knowledge_item_id
            JOIN exam_versions e ON e.id=i.exam_version_id JOIN certifications c ON c.id=e.certification_id
            LEFT JOIN exam_questions active ON active.exam_version_id=i.exam_version_id
                AND active.question_id=q.id AND active.status='ACTIVE'
            LEFT JOIN question_versions prior ON prior.id=active.question_version_id
            WHERE a.result_id=?" . $filter . ' ORDER BY a.question_version_id' . ($lock ? ' FOR SHARE' : ''),
            [$result, ...$versions],
        )->fetchAll('assoc');

        return array_column($rows, null, 'question_version_id');
    }

    /**
     * @param array<string,mixed> $row Committed AUT-005 receipt with original document bytes.
     * @return array<string,mixed>
     */
    private function documents(array $row): array
    {
        $result = json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR);
        if (($result['aut017'] ?? null) === Aut017Registration::FORMAT) {
            return $this->aut017Documents($row);
        }
        $format = AutContentArchive::decode($row['reviews'])->format ?? null;
        $v = match ($format) {
            'aut-reviews-3' => 3,
            'aut-reviews-2' => 2,
            default => 1,
        };
        $r = AutContentArchive::document($row['reviews'], "aut-reviews-$v");
        $e = AutContentArchive::document($row['evidence'], "aut-evidence-$v");
        AutContentPackage::require(($v === 3) === isset($result['approved_production']), '登録証跡の形式が一致しません。');
        foreach (AutContentPackage::identityKeys($r['rule_version'], $v === 3) as $key) {
            AutContentPackage::require(
                ($r[$key] ?? null) === ($e[$key] ?? null),
                '登録前レビューと証跡の識別情報が一致しません。',
            );
        }
        AutContentPackage::require(
            $r['package_id'] === $row['package_id'] && $r['request_id'] === $row['request_id']
                && $r['package_id'] === ($result['package_id'] ?? null)
                && $r['request_id'] === ($result['request_id'] ?? null)
                && $r['run_id'] === ($result['run_id'] ?? null)
                && $r['environment'] === ($result['environment'] ?? null)
                && $row['zip_digest'] === ($result['zip_sha256'] ?? null)
                && ($result['status'] ?? null) === 'REGISTERED'
                && $row['processed_at'] === AutContentPackage::instant($result['processed_at'])->format('Y-m-d H:i:s.u')
                && $row['actor'] === AutRegistrationResults::ACTOR,
            '登録結果と登録前レビューの識別情報が一致しません。',
        );
        if ($r['rule_version'] !== AutContentPackage::RULE_VERSION) {
            AutContentPackage::require(
                $r['created_at'] === $e['created_at']
                    && AutContentPackage::instant($r['created_at'])
                        <= AutContentPackage::instant($result['processed_at']),
                '正式版の作成日時が一致しません。',
            );
        }
        $reviews = [];
        foreach ($r['reviews'] as $review) {
            $reviews[$review['target']['production_id']] = $review;
        }
        $items = [];
        foreach ($e['items'] as $item) {
            $items[$item['target']['production_id']] = $item;
        }
        AutContentPackage::require(
            count($reviews) === count($r['reviews']) && count($items) === count($e['items'])
                && count($reviews) === ($result['counts']['registered'] ?? null)
                && is_array($result['registered'] ?? null) && count($reviews) === count($result['registered'])
                && count($reviews) === count($items) && !array_diff_key($reviews, $items),
            '登録件数・制作ID・レビュー・証跡の対応が一致しません。',
        );
        $registered = [];
        foreach ($result['registered'] as $version) {
            AutContentPackage::require(
                is_array($version) && is_string($version['question_code'] ?? null)
                    && is_int($version['version_no'] ?? null),
                '登録結果の問題コードと版番号の形式が一致しません。',
            );
            AutContentPackage::require(
                !isset($registered[$version['question_code']][$version['version_no']]),
                '登録結果の問題コードと版番号が重複しています。',
            );
            $registered[$version['question_code']][$version['version_no']] = true;
        }
        AutContentPackage::validateSupport($r + ['support' => $e['support']['identity']], $e['support'], null);
        $documents = [hash('sha256', $row['reviews']), hash('sha256', $row['evidence'])];
        if ($v === 3) {
            try {
                AutContentPackage::require(getenv('APP_ENV') === $r['environment'], '公開先環境が一致しません。');
                $isolated = $this->isolatedPrivate !== null
                    && MemberAdmission::isolatedDatabase($this->db, stagingFixture: true);
                $private = $isolated
                    ? $this->isolatedPrivate : dirname(ROOT) . '/.staging.workbooks-private';
                ApprovedRegistration::requireHistory($private, $r, $result, $documents);
            } catch (Throwable) {
                throw new AdminDenied('発行時承認と登録証跡の原本を確認してください。', 409);
            }
        }

        return array_diff_key($r, ['reviews' => true]) + [
            'id' => (int)$row['id'], 'registered_at' => $row['processed_at'], 'registered' => $registered,
            'reviews' => $reviews, 'items' => $items, 'support' => $e['support'],
            'quality_summary' => $e['quality_summary'] ?? null,
            'documents' => $documents,
        ];
    }

    /**
     * @param array<string,mixed> $receipt Validated package evidence.
     * @param array<string,mixed> $member Real problem version and inclusion mapping.
     * @return array{array<string,mixed>,array<string,mixed>}
     */
    private function inspect(
        array $receipt,
        array $member,
        bool $lock,
        ?int $adopted = null,
        bool $resuming = false,
    ): array {
        $production = $member['production_id'];
        $review = $receipt['reviews'][$production] ?? null;
        $item = $receipt['items'][$production] ?? null;
        $identity = [
            'question_code' => $member['question_code'], 'version_no' => (int)$member['version_no'],
            'certification' => $member['certification'], 'exam' => $member['exam'],
        ];
        $claim = $review['target'] ?? [];
        $code = $claim['import_id'] ?? '';
        if ($identity['version_no'] === 1) {
            $code = ImportPlan::codeForLocalQuestion($receipt['package_id'], $code);
        }
        AutContentPackage::require(
            $item !== null && ImportPackage::digest($claim) === ImportPackage::digest($item['target'])
                && $claim['production_revision'] === (int)$member['production_revision']
                && $claim['environment'] === $receipt['environment']
                && $claim['certification'] === $receipt['certification']
                && $claim['exam'] === $receipt['exam']
                && $claim['certification'] === $identity['certification'] && $claim['exam'] === $identity['exam']
                && $claim['import_version_no'] === $identity['version_no']
                && $code === $identity['question_code']
                && isset($receipt['registered'][$code][$identity['version_no']]),
            '制作改訂と実問題版・収録の対応が一致しません。',
        );
        if (!$resuming && $adopted === null && $member['status'] !== 'DRAFT') {
            throw new AdminDenied('問題の現在状態は「' . $member['status'] . '」です。下書きを選び直してください。', 409);
        }
        $version = (int)$member['question_version_id'];
        $groupContract = $receipt['format'] === Aut017Registration::FORMAT
            && $receipt['rule_version'] === Aut017Groups::RULE;
        $target = ReviewTarget::inspectAut($this->db, $identity, $lock, $groupContract);
        AutContentPackage::require(
            Aut017Quality::same($claim['group'] ?? null, $target['group_claim'] ?? null),
            '大問の共通資料・所属順が登録前レビューと一致しません。',
        );
        $reviewed = AutContentPackage::instant($review['reviewed_at']);
        $registered = AutContentPackage::instant(str_replace(' ', 'T', $receipt['registered_at']) . 'Z');
        if ($target['similar']) {
            throw new AdminDenied('本文一致候補があります。' . implode('、', $target['similar']), 409);
        }
        if (
            $target['recheck_after'] !== null
            && $reviewed->format('Y-m-d H:i:s.u') <= $target['recheck_after']
        ) {
            throw new AdminDenied('重大な公開停止の後は再レビューが必要です。', 409);
        }
        $media = $claim['media_hashes'] ?? [];
        $mediaAllowed = $receipt['format'] === Aut017Registration::FORMAT
            && in_array($receipt['rule_version'], [Aut017Media::RULE, Aut017Groups::RULE], true);
        $lastEdit = max($target['modified'], $target['inclusion_modified']);
        AutContentPackage::require(
            (int)$target['id'] === $version && (int)$target['inclusion'] === (int)$member['exam_question_id']
                && $target['digest'] === $member['version_hash']
                && $target['scope_hash'] === $member['scope_hash']
                && $target['registration_digest'] === $claim['content_hash']
                && QuestionContent::hash($this->db, $version, $lock) === $member['version_hash']
                && $target['content']['knowledge'] === $claim['knowledge']
                && in_array($target['knowledge_status'], ['DRAFT', 'PUBLISHED'], true)
                && $target['has_media'] === ($media !== [])
                && ($media === [] || $mediaAllowed && Aut017Quality::same($target['media_hashes'] ?? [], $media))
                && $reviewed <= $registered
                && $target['scope_changed_at'] <= $receipt['registered_at']
                && ($adopted !== null || $lastEdit <= $receipt['registered_at']),
            '問題内容・分野・知識項目・根拠資料または登録後の変更を確認してください。'
                . '再レビューが必要です。',
        );
        $domains = array_values(array_unique(array_column($target['domains'], 'code')));
        sort($domains, SORT_STRING);
        AutContentPackage::require(
            $domains === $claim['domains']
                && in_array($claim['knowledge'], array_column($target['domains'], 'knowledge'), true),
            '出題分野と知識項目が登録前レビューの対象に一致しません。',
        );
        $batch = $receipt['rule_version'] === AutQualityRule::BATCH || $mediaAllowed;
        $required = Aut017Media::checks($media !== []);
        if (isset($target['group_id'])) {
            array_push($required, ...Aut017Groups::CHECKS);
        }
        if ($receipt['format'] === Aut017Registration::FORMAT) {
            $checks = array_column($review['checks'], 'result', 'check_code');
            AutContentPackage::require(
                count($checks) === count($required)
                && !array_diff($required, array_keys($checks))
                && array_unique($checks) === [array_key_first($checks) => 'PASS']
                && $review['major_defects'] === [] && $review['decision'] === 'PASS'
                && $receipt['quality_summary']['residual_major_defects']['passed'] === 0,
                '採用試行の必須項目と重大不備を確認してください。',
            );
        } else {
            PreregistrationReview::verify(
                $review,
                $item,
                $target['content'],
                array_column($target['sources'], null, 'code'),
                $receipt['support'],
                $registered,
                $receipt['rule_version'] === AutQualityRule::VERSION,
                $batch,
            );
        }
        $this->requireCurrentReview($target, $adopted, $resuming, $lock);
        $this->requireRule($receipt);

        $basis = $identity + [
            'contract' => $batch ? self::BATCH : self::CONTRACT, 'scope_only' => false,
            'environment' => $receipt['environment'],
            'rule_version' => $receipt['rule_version'], 'scope_hash' => $target['scope_hash'],
            'content_hash' => $target['digest'], 'version_id' => $version,
            'inclusion_id' => (int)$target['inclusion'],
            'registration_result_id' => $receipt['id'], 'registration_package_id' => $receipt['package_id'],
            'registration_actor' => AutRegistrationResults::ACTOR, 'production_id' => $production,
            'production_revision' => $claim['production_revision'], 'documents' => $receipt['documents'],
            ...($batch ? [
                'required_checks' => $required,
                'detected_major_defects' => $receipt['quality_summary']['detected_major_defects'],
                'residual_major_defects' => ['passed' => 0, 'registration' => 0, 'publication' => 0],
            ] : ['score' => $review['score']]),
            'major_defects' => $review['major_defects'],
        ] + ($media === [] ? [] : ['media_hashes' => $media])
            + (isset($claim['group']) ? ['group' => $claim['group']] : []);
        $basis['revision'] = ImportPackage::digest([$basis, $target]);

        return [$target, $basis];
    }

    /** @param array<string,mixed> $target Resolved version, adopted review and inclusion. */
    private function requireCurrentReview(array $target, ?int $adopted, bool $resuming, bool $lock): void
    {
        $current = $target['approved_quality_review_id'];
        $message = '採用済みまたは後続のレビューがあります。現在のレビューを確認してください。';
        if ($resuming) {
            if ($adopted === null || (int)$current !== $adopted || $this->hasBlockingLaterReview($target, $adopted)) {
                throw new AdminDenied($message, 409);
            }

            return;
        }

        $latest = $this->db->execute(
            'SELECT id FROM quality_reviews WHERE question_version_id=? ORDER BY id DESC LIMIT 1'
                . ($lock ? ' FOR SHARE' : ''),
            [$target['id']],
        )->fetchColumn(0);
        $latestReview = $latest === false ? null : (int)$latest;
        if ($latestReview !== $adopted || ($current !== null && (int)$current !== $adopted)) {
            throw new AdminDenied($message, 409);
        }
    }

    /**
     * Skip only committed passing scope reviews of the same content in a different exam.
     * A warning or failed assessment can concern the shared question version.
     *
     * @param array<string,mixed> $target Resolved original version and inclusion.
     */
    private function hasBlockingLaterReview(array $target, int $adopted): bool
    {
        return $this->db->execute(
            <<<'SQL'
            SELECT r.id FROM quality_reviews r
            LEFT JOIN import_batches b ON b.id=r.import_batch_id
            LEFT JOIN exam_questions i ON i.id=JSON_EXTRACT(b.validation_result,
                CONCAT('$.reviews."',r.id,'".inclusion_id'))
            WHERE r.question_version_id=? AND r.id>? AND NOT COALESCE(
                b.schema_version='review-1.0' AND b.status='COMMITTED' AND r.review_type='INDEPENDENT_AI'
                AND JSON_EXTRACT(b.validation_result,CONCAT('$.reviews."',r.id,'".scope_only'))=CAST('true' AS JSON)
                AND r.result='PASS' AND r.content_hash=UNHEX(?)
                AND i.question_version_id=r.question_version_id AND i.question_id=? AND i.exam_version_id<>?,
                0
            ) LIMIT 1 FOR SHARE
            SQL,
            [$target['id'], $adopted, $target['digest'], $target['question_id'], $target['exam']],
        )->fetchColumn(0) !== false;
    }

    /** @param array<string,mixed> $receipt Validated identity from the original documents. */
    private function requireRule(array $receipt): void
    {
        if ($receipt['format'] === Aut017Registration::FORMAT) {
            AutContentPackage::require(getenv('APP_ENV') === $receipt['environment'], '公開先環境が一致しません。');

            return;
        }
        if ($receipt['format'] === 'aut-reviews-3') {
            $settings = json_decode((string)getenv('AUT_QUALITY_APPROVED_RULE_V2'), true);
            $holds = $settings['publication_holds'] ?? null;
            AutContentPackage::require(is_array($holds) && array_is_list($holds)
                && !in_array($receipt['package_id'], $holds, true), '公開保留設定を確認してください。');

            return;
        }
        if (in_array($receipt['rule_version'], [AutQualityRule::VERSION, AutQualityRule::BATCH], true)) {
            AutQualityRule::requireActive(
                $receipt,
                AutContentPackage::instant($receipt['created_at']),
                stored: true,
            );

            return;
        }
        if (
            $this->isolatedRule !== null && MemberAdmission::isolatedDatabase($this->db)
            && $receipt['environment'] === 'staging' && $receipt['rule_version'] === AutContentPackage::RULE_VERSION
            && ($this->isolatedRule)($receipt)
        ) {
            return;
        }
        if ($receipt['environment'] !== getenv('APP_ENV')) {
            throw new AdminDenied(
                '登録時の環境と公開先環境が一致しません。候補ルールでは公開できません。',
                409,
            );
        }
        throw new AdminDenied('登録前レビューの正式ルールが未承認です。候補ルールでは公開できません。', 409);
    }

    /** @param array<string,mixed> $target Validated target shown to the owner. */
    private function requireWorkflow(array $target, bool $lock): void
    {
        $version = (int)$target['id'];
        $latest = $this->db->execute(
            'SELECT id FROM question_versions WHERE question_id=? ORDER BY version_no DESC LIMIT 1'
            . ($lock ? ' FOR UPDATE' : ''),
            [$target['question_id']],
        )->fetchColumn(0);
        $active = $target['active'];
        if (
            (int)$latest !== $version || $target['inclusion_status'] !== 'DRAFT'
            || !in_array($target['exam_status'], ['DRAFT', 'PUBLISHED'], true)
            || !in_array($target['cert_status'], ['DRAFT', 'PUBLISHED'], true)
            || !in_array($target['question_status'], ['DRAFT', 'PUBLISHED'], true)
            || ($active === null && !(new Publication($this->db))->canPublishInitially($version, $lock))
            || ($active !== null && (
                (int)$target['predecessor_version_id'] !== (int)$active['question_version_id']
                || $active['version_status'] !== 'PUBLISHED'
                || !in_array($target['change_type'], ['MINOR', 'SCORING'], true)
                || !trim((string)$target['change_reason'])
            ))
        ) {
            throw new AdminDenied('最新版・実際の置換前版・収録先の状態を確認してください。', 409);
        }
    }
}
