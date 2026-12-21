<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use App\Service\Admin\CatalogImportMaster;
use App\Service\Admin\CatalogImportPlan;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Drive\Aut017Jobs;
use App\Service\Drive\DriveFailure;
use Cake\Database\Connection;

final class Aut017Registration
{
    public const FORMAT = 'aut017-registration-1';

    /**
     * @param array<string,mixed> $job Locked job and issued revision.
     * @param array<string,mixed> $binding Verified work identity.
     * @param array<string,array<string,mixed>> $artifacts Immutable byte-verified Drive observations.
     * @param array<string,mixed>|null $verified Independently validated evidence, if available.
     * @param array<string,mixed>|null $issue Verified issue originals.
     * @return array<string,mixed>
     */
    public static function finalize(
        Connection $db,
        array $job,
        array $binding,
        array $artifacts,
        ?array $verified,
        ?array $issue,
        ?string $error,
        int $started,
        ?ImportFiles $files = null,
    ): array {
        $attempt = $binding['attempt_id'] ?? null;
        if ($attempt !== null) {
            $existing = $db->execute(
                'SELECT id FROM aut_job_attempts WHERE attempt_uuid=? FOR UPDATE',
                [$attempt],
            )->fetchColumn(0);
            $receipt = $db->execute(
                'SELECT id FROM aut_registration_results WHERE package_id=? FOR UPDATE',
                [$attempt],
            )->fetchColumn(0);
            $manual = $db->execute(
                'SELECT id FROM import_batches WHERE package_uuid=? FOR UPDATE',
                [$attempt],
            )->fetchColumn(0);
            QueueDocument::check(
                $existing === false && $receipt === false && $manual === false,
                'aut017_attempt_conflict',
            );
        }
        $received = $artifacts['evidence'];
        $artifacts['verified'] = $verified !== null;
        $counts = $verified['counts'] ?? null;
        $errors = $verified['errors'] ?? [];
        $registrations = $reviews = $items = [];
        if ($verified !== null && $verified['verified']) {
            QueueDocument::check($issue !== null, 'aut017_original');
            SupportSnapshot::lockForRegistration($db);
            $withMedia = $binding['quality_rule'] === Aut017Media::RULE;
            $pool = self::currentCandidates($db, $verified['originals'], $withMedia);
            foreach ($verified['verified'] as $number => $member) {
                $db->createSavePoint('aut017_slot');
                try {
                    $new = self::insert($db, $job, $binding, $issue, $member, $pool, $files);
                    $production = $member['question']['local_id'];
                    $registrations[] = $new['mapping'];
                    $reviews[$production] = $new['review'];
                    $items[$production] = $new['item'];
                } catch (DriveFailure | AdminDenied $failure) {
                    $db->rollbackSavepoint('aut017_slot');
                    $errors[$number] = $failure instanceof DriveFailure ? $failure->category : 'aut017_master';
                } finally {
                    $db->releaseSavePoint('aut017_slot');
                }
            }
        }
        $n = count($registrations);
        $reserved = (int)$job['question_count'];
        $jobState = match (true) {
            $error !== null => 'FAILED',
            $n === $reserved => 'COMPLETED',
            $n === 0 => 'COMPLETED_ZERO',
            default => 'PARTIALLY_COMPLETED',
        };
        $processed = $db->execute("SELECT DATE_FORMAT(UTC_TIMESTAMP(6), '%Y-%m-%dT%H:%i:%s.%fZ')")->fetchColumn(0);
        $rows = array_map(static fn(array $row): array => [
            'question_code' => $row['question_code'], 'version_no' => $row['version_no'],
        ], $registrations);
        $result = [
            'aut017' => self::FORMAT, 'job_state' => $jobState, 'environment' => $binding['environment'],
            'request_id' => $job['request_uuid'], 'package_id' => $attempt, 'run_id' => $attempt,
            'zip_sha256' => $received['sha256Checksum'],
            'drive_file_id' => $received['id'], 'drive_version' => $received['version'],
            'certification' => $job['cert_code'], 'exam' => $job['exam_code'],
            'processed_at' => $processed, 'status' => $n > 0 ? 'REGISTERED' : ($error === null ? 'HELD' : 'REJECTED'),
            'counts' => [
                'requested' => $reserved, 'produced' => $counts !== null ? $reserved - $counts['UNPRODUCED'] : null,
                'passed' => $counts['PASS'] ?? null, 'held' => $counts['HELD'] ?? null,
                'failed' => $counts['FAIL'] ?? null, 'unproduced' => $counts['UNPRODUCED'] ?? null, 'registered' => $n,
                'registration_held' => $counts === null ? null : $counts['PASS'] - $n,
            ],
            'registered' => $rows, 'error' => $error, 'errors' => $errors, 'retryable' => false,
            'artifacts' => $artifacts,
        ];
        $documents = $n === 0 ? [null, null] : [
            self::encode([
                'format' => self::FORMAT, 'created_at' => $binding['started_at'],
                'binding' => $binding, 'reviews' => $reviews,
            ]),
            self::encode([
                'format' => self::FORMAT, 'items' => $items,
                'quality_summary' => $verified['result']['quality_summary'],
            ]),
        ];
        $result = AutRegistrationResults::store(
            $db,
            $result,
            $registrations,
            $started,
            $attempt,
            $job['request_uuid'],
            ...$documents,
        );
        $attemptId = null;
        if ($attempt !== null) {
            $details = $error !== null || $errors ? self::encode(['error' => $error, 'slots' => $errors]) : null;
            $db->insert('aut_job_attempts', [
                'job_id' => $job['id'], 'attempt_uuid' => $attempt, 'attempt_no' => 1, 'status' => $jobState,
                'started_at' => AutContentPackage::instant($binding['started_at'])->format('Y-m-d H:i:s.u'),
                'finished_at' => AutContentPackage::instant($processed)->format('Y-m-d H:i:s.u'),
                'error_details' => $details,
                'artifacts' => self::encode($artifacts),
            ]);
            $attemptId = (int)$db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
        }
        $conditions = Aut017Jobs::conditions($job);
        unset($conditions['receipt_waiting'], $conditions['receipt_error']);
        (new Aut017Jobs($db))->save((int)$job['id'], $conditions, [
            'status' => $jobState, 'registration_result_id' => (int)$result['result_id'],
            'adopted_attempt_id' => $verified !== null ? $attemptId : null,
        ]);

        return $result;
    }

    /**
     * Recover the production totals for existing AUT-017 receipts without changing the stored results.
     *
     * @param array<string,mixed> $result
     * @return array<string,int|null>
     */
    public static function displayCounts(array $result): array
    {
        $counts = $result['counts'] ?? [];
        if (($result['aut017'] ?? null) === self::FORMAT && !array_key_exists('registration_held', $counts)) {
            $held = isset($counts['passed'], $counts['held']) ? count($result['errors'] ?? []) : null;
            $counts['registration_held'] = $held;
            if ($held !== null) {
                $counts['passed'] += $held;
                $counts['held'] -= $held;
            }
        }

        return $counts;
    }

    /**
     * @param array<string,string> $originals
     * @return list<array<string,mixed>>
     */
    private static function currentCandidates(Connection $db, array $originals, bool $withMedia): array
    {
        $rows = $db->execute('SELECT v.id,q.code,v.version_no,LOWER(HEX(v.content_hash)) AS version_hash
            FROM question_versions v JOIN questions q ON q.id=v.question_id
            ORDER BY v.id FOR SHARE')->fetchAll('assoc');
        $pool = [];
        $hashes = $withMedia ? array_column($db->execute('SELECT code,LOWER(HEX(content_hash)) AS sha256
            FROM media_assets WHERE content_hash IS NOT NULL FOR SHARE')->fetchAll('assoc'), 'sha256', 'code') : [];
        foreach ($rows as $row) {
            $content = QuestionContent::read($db, (int)$row['id'], true);
            $projection = Aut017Comparison::projection($content);
            $id = $row['code'] . '/' . $row['version_no'];
            $original = $originals[$id] ?? null;
            if ($original !== ImportPackage::digest($projection) && $original !== 'version:' . $row['version_hash']) {
                $pool[] = Aut017Comparison::features(Aut017Comparison::addImageHashes($content, $hashes), $withMedia);
            }
        }

        return $pool;
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $binding
     * @param array<string,mixed> $issue
     * @param array<string,mixed> $member
     * @param list<array<string,mixed>> $pool
     * @return array<string,mixed>
     */
    private static function insert(
        Connection $db,
        array $job,
        array $binding,
        array $issue,
        array $member,
        array $pool,
        ?ImportFiles $files,
    ): array {
        $question = $member['question'];
        $inclusion = $member['inclusion'];
        $row = $member['row'];
        $edition = $db->execute(
            'SELECT e.status,c.status AS cert_status FROM exam_versions e
            JOIN certifications c ON c.id=e.certification_id WHERE e.id=? AND e.code=? AND c.code=? FOR UPDATE',
            [$job['exam_id'], $binding['exam'], $binding['certification']],
        )->fetch('assoc');
        QueueDocument::check($edition && in_array($edition['status'], ['DRAFT', 'PUBLISHED'], true)
            && in_array($edition['cert_status'], ['DRAFT', 'PUBLISHED'], true), 'aut017_master');
        $master = new CatalogImportMaster(new CatalogImportPlan($db, true), []);
        $number = $inclusion['sort_order'];
        $request = $issue['request'];
        $allocation = $request['settings']['allocations'][$request['plan'][$number - 1]['allocation'] - 1];
        $exam = (int)$job['exam_id'];
        foreach ($inclusion['domains'] as $domain) {
            $master->productionKnowledge($exam, $domain, $question['knowledge']);
        }
        foreach ($allocation['evidence'] as $evidence) {
            $master->productionSource(
                $exam,
                $evidence['source_code'],
                $evidence['domain_code'],
                $evidence['reference_location'],
            );
        }
        foreach ($request['settings']['official_references'] as $official) {
            $master->productionSource($exam, $official['source_code']);
        }
        $withMedia = $binding['quality_rule'] === Aut017Media::RULE;
        $mediaHashes = array_column(array_column($row['figures'] ?? [], 'bytes'), 'sha256');
        $hashesByCode = array_combine($question['media'], $mediaHashes);
        $features = Aut017Comparison::features(Aut017Comparison::addImageHashes($question, $hashesByCode), $withMedia);
        foreach ($pool as $candidate) {
            QueueDocument::check(
                Aut017Comparison::candidate($features, $candidate) === null,
                'aut017_current_duplicate',
            );
        }
        $id = $binding['attempt_id'];
        $assets = $member['slotAssets'];
        $images = $member['slotImages'];
        $package = ImportPackage::validateFiles(['content.json' => self::encode([
            'manifest' => [
                'package_id' => $id, 'schema_version' => '1.0', 'created_at' => $binding['started_at'],
                'created_by' => 'shikakumo-preregistration', 'files' => ['content.json', ...array_keys($images)],
                'expected_counts' => ['questions' => 1, 'exam_questions' => 1]
                    + ($assets === [] ? [] : ['media_assets' => count($assets)]),
            ],
            'questions' => [$question], 'exam_questions' => [$inclusion],
        ] + ($assets === [] ? [] : ['media_assets' => $assets]))] + $images);
        $plan = new ImportPlan($db, $package, draftRegistration: true, allowNewImages: $assets !== []);
        QueueDocument::check(!$plan->counts['errors'] && !$plan->counts['warnings'], 'draft_conflict');
        if ($images !== []) {
            QueueDocument::check($files !== null, 'aut017_media_storage');
            $files->putImages($package);
        }
        $hashes = $plan->apply();
        $local = $question['local_id'];
        $code = $plan->questionCode($local);
        $target = ReviewTarget::inspectDraft($db, [
            'question_code' => $code, 'version_no' => 1,
            'certification' => $binding['certification'], 'exam' => $binding['exam'],
        ]);
        $domains = array_values(array_unique(array_column($target['domains'], 'code')));
        sort($domains, SORT_STRING);
        $expectedDomains = $inclusion['domains'];
        sort($expectedDomains, SORT_STRING);
        QueueDocument::check(
            ($hashes[$code . '/1'] ?? null) === $target['digest'] && !$target['similar']
            && $target['has_media'] === ($assets !== [])
            && Aut017Quality::same($target['media_hashes'] ?? [], $hashesByCode)
            && $target['registration_digest'] === QuestionContent::registrationDigest($question)
            && $domains === $expectedDomains
            && in_array($question['knowledge'], array_column($target['domains'], 'knowledge'), true),
            'draft_scope',
        );
        $urls = array_column($target['sources'], 'url', 'code');
        $output = $row['review']['output'];
        foreach ($output['rights']['sources'] as $source) {
            QueueDocument::check(($urls[$source['code']] ?? null) === $source['url'], 'aut017_sources');
        }
        $mapping = [
            'question_code' => $code, 'version_no' => 1, 'version_id' => (int)$target['id'],
            'inclusion_id' => (int)$target['inclusion'],
            'production_id' => $local, 'production_revision' => $row['revision'],
            'version_hash' => $target['digest'], 'scope_hash' => $target['scope_hash'],
        ];
        $claim = array_intersect_key($binding, array_flip(['environment', 'certification', 'exam'])) + [
            'production_id' => $local, 'production_revision' => $row['revision'], 'import_id' => $local,
            'import_version_no' => 1, 'content_hash' => $target['registration_digest'],
            'knowledge' => $question['knowledge'],
            'domains' => $domains,
        ] + ($assets === [] ? [] : ['media_hashes' => $hashesByCode]);
        $fields = ['checks', 'recommendations', 'major_defects', 'suitability_evidence'];
        $review = array_intersect_key($output, array_flip($fields)) + [
            'target' => $claim, 'decision' => 'PASS', 'reviewed_at' => $row['review']['received_at'],
            'answered_at' => $row['answer']['fixed_at'],
            'independent_answer_ids' => $row['answer']['response']['output']['ids'],
            'author' => ['id' => $row['author']['context_id']],
            'reviewer' => ['id' => $row['review']['context_id'], 'model_name' => $row['review']['model']],
        ];
        $item = [
            'target' => $claim, 'sources' => $output['rights']['sources'],
            'neutral_mapping' => ['choices' => $row['mapping']],
            'history' => array_intersect_key($row, array_flip(['revision', 'fixed_at', 'question_sha256']))
                + ['answer_sha256' => $row['answer']['sha256'], 'disclosed_at' => $row['disclosure']['disclosed_at'],
                    'slot_sha256' => ImportPackage::digest($row)],
            'comparison_sha256' => ImportPackage::digest($row['comparison']),
        ];

        return compact('mapping', 'review', 'item');
    }

    /** @param array<string,mixed> $value */
    private static function encode(array $value): string
    {
        $bytes = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        QueueDocument::check(strlen($bytes) <= 15 * Aut017Archive::MIB, 'capacity');

        return $bytes;
    }
}
