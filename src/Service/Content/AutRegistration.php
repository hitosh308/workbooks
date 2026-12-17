<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use App\Service\Content\Queue\ApprovedProduction;
use App\Service\Content\Queue\ApprovedRegistration;
use App\Service\Deletion\MemberAdmission;
use App\Service\Drive\DriveFailure;
use App\Service\Drive\QueueRegistrationAdmission;
use App\Service\Drive\SupportReceipts;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Closure;
use Throwable;

/** Register one verified completion and its evidence on the same database connection. */
final class AutRegistration
{
    /**
     * Check the isolated runner's actual write server before accepting the candidate contract.
     * AUT-008 must provide the trusted queue and a separately admitted environment route.
     */
    public static function requireIsolatedDatabase(Connection $db, bool $stagingFixture = false): void
    {
        $driver = $db->getWriteDriver();
        $socket = getenv('DEV004_MYSQL_SOCKET');
        if (
            PHP_SAPI !== 'cli' || !MemberAdmission::isolatedDatabase($db, $stagingFixture) || !$driver instanceof Mysql
            || $db->inTransaction() || $driver->inTransaction()
            || !is_string($socket) || !preg_match('~\A/tmp/dev008-ci\.[A-Za-z0-9]+/socket/mysql\.sock\z~', $socket)
        ) {
            throw new DriveFailure('registration_disabled');
        }
        $driver->disableQueryLogging();
        $target = $driver->execute('SELECT DATABASE(),CURRENT_USER(),@@socket,@@skip_networking')->fetch('num');
        if (
            $target !== ['dev004_sandbox', 'dev004_sandbox@localhost', $socket, 1]
            && $target !== ['dev004_sandbox', 'dev004_sandbox@%', '/dev008/mysql.sock', 1]
        ) {
            throw new DriveFailure('environment');
        }
    }

    /**
     * @param array{id:string,mimeType:string,size:int,sha256Checksum:string,version:string} $file Verified Drive record.
     * @param \Closure(array{id:string,mimeType:string,size:int,sha256Checksum:string,version:string}):?\App\Service\Content\AutRegistrationRequest $request
     * @param \Closure():void $admit Recheck the filesystem write-stop gate before starting a transaction.
     * @param string|null $recoverHeldResultId Terminal receipt selected by the staging recovery command.
     * @return array<string,mixed> Public registration result from the durable ledger.
     */
    public static function process(
        Connection $db,
        string $work,
        string $path,
        string $environment,
        array $file,
        Closure $request,
        Closure $admit,
        ?QueueRegistrationAdmission $staging = null,
        ?string $recoverHeldResultId = null,
    ): array {
        if ($recoverHeldResultId !== null && $staging === null) {
            throw new DriveFailure('registration_disabled');
        }
        $started = hrtime(true);
        $verifyDatabase = $staging === null ? self::requireIsolatedDatabase(...) : $staging->verify(...);
        $verifyDatabase($db);
        $sha256 = $file['sha256Checksum'];
        if ($sha256 !== hash_file('sha256', $path)) {
            throw new DriveFailure('integrity', retryable: true);
        }
        $prior = AutRegistrationResults::previous($db, $sha256);
        self::requireResultEnvironment($prior, $environment);
        $result = self::replay($prior, $recoverHeldResultId);
        if ($result !== null) {
            return $result;
        }

        $pkg = null;
        $failure = null;
        try {
            $trusted = $request($file);
        } catch (Throwable $error) {
            if ($staging !== null) {
                throw $error;
            }
            $trusted = null;
        }
        if (
            $staging !== null && (!in_array($trusted?->rule, [AutQualityRule::VERSION, AutQualityRule::BATCH], true)
            || $environment !== 'staging')
        ) {
            throw new DriveFailure('request_unavailable', retryable: true);
        }
        try {
            $pkg = self::verify($work, $path, $environment, $file, $trusted);
        } catch (DriveFailure $error) {
            if ($staging !== null) {
                throw $error;
            }
            $failure = $error;
        }

        // The queue lookup and ZIP verification happen outside the DB transaction.
        try {
            $admit();
            $approved = $trusted?->approved;
            if ($approved !== null) {
                try {
                    $approved->admit();
                } catch (DriveFailure $error) {
                    if ($error->category !== 'approval_inactive') {
                        throw $error;
                    }
                    $failure = $error;
                }
            }
            SupportSnapshot::requireInnoDb($db);
            $driver = $db->getWriteDriver();
            $connectionId = $driver->execute('SELECT CONNECTION_ID()')->fetchColumn(0);
            $driver->execute('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ WRITE')->closeCursor();
            $db->begin();
            if ($db->execute('SELECT CONNECTION_ID()')->fetchColumn(0) !== $connectionId) {
                throw new DriveFailure('database_retry', retryable: true);
            }
            $db->execute('SELECT id FROM aut_registration_results FORCE INDEX (PRIMARY) FOR UPDATE')->closeCursor();
            $prior = AutRegistrationResults::previous($db, $sha256, lock: true);
            self::requireResultEnvironment($prior, $environment);
            $result = self::replay($prior, $recoverHeldResultId);
            if ($result === null) {
                if (
                    $recoverHeldResultId !== null && $db->execute(
                        'SELECT 1 FROM aut_preregistration_reviews WHERE result_id=? LIMIT 1 FOR UPDATE',
                        [$recoverHeldResultId],
                    )->fetchColumn(0) !== false
                ) {
                    throw new DriveFailure('recovery_result');
                }
                $result = self::register(
                    $db,
                    $environment,
                    $file,
                    $pkg,
                    $failure,
                    $prior,
                    $started,
                    $approved,
                    $recoverHeldResultId,
                );
            }
            if (!$db->commit()) {
                throw new DriveFailure('database_retry', retryable: true);
            }

            return $result;
        } catch (Throwable $error) {
            try {
                if ($db->inTransaction()) {
                    $db->rollback(true);
                }
            } catch (Throwable) {
                // Release the old connection before reconciling.
            }
            $db->getWriteDriver()->disconnect();
            try {
                $verifyDatabase($db);
                $saved = AutRegistrationResults::previous($db, $sha256);
                self::requireResultEnvironment($saved, $environment);
                $replayed = self::replay($saved, $recoverHeldResultId);
            } catch (Throwable) {
                throw new DriveFailure('database_unconfirmed', retryable: true);
            }
            if ($replayed !== null) {
                return $replayed;
            }
            if ($recoverHeldResultId === null && $saved !== null && $saved !== $prior) {
                return $saved;
            }

            throw $error instanceof DriveFailure ? $error : new DriveFailure('database_retry', retryable: true);
        }
    }

    /**
     * @param array<string,mixed>|null $result Latest receipt for the original ZIP.
     * @return array<string,mixed>|null A finalized receipt, or null when a new transaction may register the ZIP.
     */
    private static function replay(?array $result, ?string $recoverHeldResultId): ?array
    {
        if ($recoverHeldResultId === null) {
            return $result !== null && !$result['retryable'] ? $result : null;
        }
        if (
            ($result['recovered_from_result_id'] ?? null) === $recoverHeldResultId
            && $result['status'] === 'REGISTERED'
        ) {
            return $result;
        }
        if (
            ($result['result_id'] ?? null) !== $recoverHeldResultId || $result['status'] !== 'HELD'
            || $result['error'] !== 'support_stale' || $result['retryable'] !== false
            || ($result['counts']['registered'] ?? null) !== 0 || $result['registered'] !== []
        ) {
            throw new DriveFailure('recovery_result');
        }

        return null;
    }

    /** @param array<string,mixed>|null $result Stored outcome. */
    private static function requireResultEnvironment(?array $result, string $environment): void
    {
        if ($result !== null && ($result['environment'] ?? null) !== $environment) {
            throw new DriveFailure('environment');
        }
    }

    /**
     * @param array{id:string,mimeType:string,size:int,sha256Checksum:string,version:string} $file Verified Drive record.
     */
    private static function verify(
        string $work,
        string $path,
        string $environment,
        array $file,
        ?AutRegistrationRequest $request,
    ): AutContentPackage {
        if ($request === null) {
            throw new DriveFailure('request_unavailable', retryable: true);
        }
        if (
            $request->environment !== $environment || $request->driveFileId !== $file['id']
            || $request->driveVersion !== $file['version'] || $request->zipSha256 !== $file['sha256Checksum']
        ) {
            throw new DriveFailure('request_mismatch');
        }
        $formal = in_array($request->rule, [AutQualityRule::VERSION, AutQualityRule::BATCH], true);
        if (!$formal && $request->rule !== AutContentPackage::RULE_VERSION) {
            throw new DriveFailure('rule_unapproved');
        }
        if ($formal ? $request->evidenceVerification === null : !$request->externalEvidenceVerified) {
            throw new DriveFailure('external_evidence', retryable: true);
        }
        $support = SupportReceipts::read($work, $request->snapshotId);
        try {
            $pkg = AutContentPackage::verify(
                $path,
                $environment,
                $request->certification,
                $request->exam,
                $support,
                rule: $request->rule,
                issuedFormat: $request->approved === null ? null : ApprovedProduction::FORMAT,
            );
        } catch (AdminDenied) {
            throw new DriveFailure('package_invalid');
        }
        $manifest = $pkg->manifest;
        if (
            $pkg->zipSha256 !== $file['sha256Checksum'] || $pkg->zipSize !== $file['size']
            || $manifest['request_id'] !== $request->requestId || $manifest['run_id'] !== $request->runId
            || $manifest['counts']['requested'] !== $request->requested || $manifest['rule_version'] !== $request->rule
        ) {
            throw new DriveFailure('request_mismatch');
        }

        if ($formal) {
            if (!$request->evidenceVerification?->matches($request, $pkg)) {
                throw new DriveFailure('external_evidence', retryable: true);
            }
            if ($request->approved === null) {
                self::requireRule($manifest, $environment);
            }
        }

        return $pkg;
    }

    /**
     * @param array{id:string,mimeType:string,size:int,sha256Checksum:string,version:string} $file Verified Drive record.
     * @param array<string,mixed>|null $prior Latest result for these bytes.
     * @return array<string,mixed>
     */
    private static function register(
        Connection $db,
        string $environment,
        array $file,
        ?AutContentPackage $pkg,
        ?DriveFailure $failure,
        ?array $prior,
        int $started,
        ?ApprovedRegistration $approved,
        ?string $recoverHeldResultId,
    ): array {
        $manifest = $pkg?->manifest;
        $reviews = [];
        if ($pkg !== null && $failure === null) {
            try {
                if ($approved !== null) {
                    $approved->admit();
                } elseif ($pkg->manifest['rule_version'] !== AutContentPackage::RULE_VERSION) {
                    self::requireRule($pkg->manifest, $environment);
                }
                self::requireUnregistered($db, $pkg);
                SupportSnapshot::lockForRegistration($db);
                $plan = new ImportPlan($db, $pkg->content, draftRegistration: true);
                if ($plan->counts['errors'] || $plan->counts['warnings']) {
                    throw new DriveFailure('draft_conflict');
                }

                $db->createSavePoint('aut_drafts');
                try {
                    $reviews = self::apply($db, $plan, $pkg);
                    $approved?->admit();
                } catch (DriveFailure $error) {
                    $db->rollbackSavepoint('aut_drafts');
                    $reviews = [];
                    throw $error;
                } catch (AdminDenied) {
                    $db->rollbackSavepoint('aut_drafts');
                    throw new DriveFailure('draft_scope');
                }
            } catch (DriveFailure $error) {
                if (
                    $approved !== null
                    && in_array($error->category, ['queue_stopped', 'queue_selection', 'approval_history'], true)
                ) {
                    throw $error;
                }
                $failure = $error;
            }
        }
        if ($recoverHeldResultId !== null && $failure !== null) {
            throw $failure;
        }
        if ($prior !== null && $failure !== null && $prior['error'] === $failure->category) {
            return $prior;
        }

        $counts = $manifest['counts'] ?? array_fill_keys(['requested', 'produced', 'passed', 'held', 'failed'], null);
        $counts['registered'] = count($reviews);
        if ($reviews === [] && $counts['passed'] !== null) {
            $counts['held'] += $counts['passed'];
        }
        $status = match ($failure?->category) {
            null => 'REGISTERED',
            'request_mismatch', 'rule_unapproved', 'package_invalid', 'package_collision', 'request_registered'
                => 'REJECTED',
            default => 'HELD',
        };
        $processed = $db->execute("SELECT DATE_FORMAT(UTC_TIMESTAMP(6), '%Y-%m-%dT%H:%i:%s.%fZ')")->fetchColumn(0);
        $result = [
            'environment' => $environment,
            'request_id' => $manifest['request_id'] ?? null,
            'run_id' => $manifest['run_id'] ?? null,
            'package_id' => $manifest['package_id'] ?? null,
            'zip_sha256' => $file['sha256Checksum'],
            'drive_file_id' => $file['id'],
            'drive_version' => $file['version'],
            'processed_at' => $processed,
            'status' => $status,
            'counts' => $counts,
            'registered' => array_map(static fn(array $review): array => [
                'question_code' => $review['question_code'], 'version_no' => $review['version_no'],
            ], $reviews),
            'error' => $failure?->category,
            'retryable' => $failure->retryable ?? false,
        ];
        if ($approved !== null && $pkg !== null) {
            $result['approved_production'] = $approved->receipt($pkg);
        }
        if ($recoverHeldResultId !== null) {
            $result['recovered_from_result_id'] = $recoverHeldResultId;
        }

        return AutRegistrationResults::save($db, $result, $reviews, $pkg, $started);
    }

    /** @param array<string,mixed> $manifest */
    private static function requireRule(array $manifest, string $environment): void
    {
        try {
            AutQualityRule::requireActive($manifest, AutContentPackage::instant($manifest['created_at']), $environment);
        } catch (AdminDenied) {
            throw new DriveFailure('rule_inactive', retryable: true);
        }
    }

    /** Lock both identities before the first consistent content read. */
    private static function requireUnregistered(Connection $db, AutContentPackage $pkg): void
    {
        $manifest = $pkg->manifest;
        $original = $db->execute(
            'SELECT LOWER(HEX(zip_sha256)) FROM aut_registration_results WHERE package_id=?
             ORDER BY id LIMIT 1 FOR UPDATE',
            [$manifest['package_id']],
        )->fetchColumn(0);
        if ($original !== false && $original !== $pkg->zipSha256) {
            throw new DriveFailure('package_collision');
        }
        $registered = $db->execute(
            'SELECT id FROM aut_registration_results WHERE registered_request_id=? FOR UPDATE',
            [$manifest['request_id']],
        )->fetchColumn(0);
        if ($registered !== false) {
            throw new DriveFailure('request_registered');
        }
        // S050 and review-1.0 share a human-owned UUID namespace.
        if (
            $db->execute('SELECT id FROM import_batches WHERE package_uuid=? FOR UPDATE', [$manifest['package_id']])
            ->fetchColumn(0) !== false
        ) {
            throw new DriveFailure('package_collision');
        }
    }

    /**
     * Write only new versions and read back the actual content and scope under the same locks.
     *
     * @return list<array<string,mixed>>
     */
    private static function apply(Connection $db, ImportPlan $plan, AutContentPackage $pkg): array
    {
        $hashes = $plan->apply();
        $manifest = $pkg->manifest;
        $questions = [];
        foreach ($pkg->content->data['questions'] as $question) {
            $questions[$question['local_id'] ?? $question['code']] = $question;
        }
        $inclusions = array_column($pkg->content->data['exam_questions'], null, 'question');
        $evidence = [];
        foreach ($pkg->evidence['items'] as $item) {
            $evidence[$item['target']['production_id']] = $item;
        }
        $master = AutContentPackage::masterDigest($pkg->content->data);
        $registrations = [];
        foreach ($pkg->reviews['reviews'] as $review) {
            $target = $review['target'];
            $importId = $target['import_id'];
            $code = $plan->questionCode($importId);
            $version = $target['import_version_no'];
            $row = ReviewTarget::inspectDraft($db, [
                'question_code' => $code, 'version_no' => $version,
                'certification' => $manifest['certification'], 'exam' => $manifest['exam'],
            ]);
            $dbHash = QuestionContent::hash($db, (int)$row['id']);
            $question = $questions[$importId];
            $inclusion = $inclusions[$importId];
            $domains = array_values(array_unique(array_column($row['domains'], 'code')));
            $claim = $question;
            foreach (['change_type', 'change_reason'] as $field) {
                if (isset($claim[$field]) || $row[$field] !== null) {
                    $claim[$field] = $row[$field];
                }
            }
            $actual = ['domains' => $domains, 'sort_order' => (int)$row['sort_order']] + $inclusion;
            $scopedKnowledge = array_column($row['domains'], 'knowledge');
            $urls = array_column($row['sources'], 'url', 'code');
            foreach ($evidence[$target['production_id']]['sources'] as $source) {
                AutContentPackage::require(($urls[$source['code']] ?? null) === $source['url'], '根拠資料のURLが異なります。');
            }
            AutContentPackage::require(
                $row['registration_digest'] === $target['content_hash']
                    && $dbHash === $row['digest'] && $dbHash === ($hashes["$code/$version"] ?? null)
                    && in_array($target['knowledge'], $scopedKnowledge, true)
                    && in_array($row['knowledge_status'], ['DRAFT', 'PUBLISHED'], true)
                    && !$row['similar']
                    && ($row['recheck_after'] === null || AutContentPackage::instant($review['reviewed_at'])
                        ->format('Y-m-d H:i:s.u') > $row['recheck_after'])
                    && AutContentPackage::scopeDigest($master, $claim, $actual, $manifest) === $target['scope_hash'],
                '実登録内容・出題範囲または根拠資料を確認してください。',
            );
            $registrations[] = [
                'question_code' => $code, 'version_no' => $version, 'question_id' => (int)$row['question_id'],
                'version_id' => (int)$row['id'], 'inclusion_id' => (int)$row['inclusion'],
                'production_id' => $target['production_id'], 'production_revision' => $target['production_revision'],
                'version_hash' => $dbHash, 'scope_hash' => $row['scope_hash'],
            ];
        }

        return $registrations;
    }
}
