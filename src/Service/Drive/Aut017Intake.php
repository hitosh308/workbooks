<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Poc07\AtomicFile;
use App\Service\Admin\AdminDenied;
use App\Service\Admin\AutProduction;
use App\Service\Content\Aut017Archive;
use App\Service\Content\Aut017Evidence;
use App\Service\Content\Aut017Quality;
use App\Service\Content\Aut017Registration;
use App\Service\Content\AutRegistrationResults;
use App\Service\Content\ImportFiles;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Content\SupportSnapshot;
use Cake\Database\Connection;
use Psr\Http\Message\StreamInterface;
use Throwable;
use TypeError;
use ValueError;

final readonly class Aut017Intake
{
    public const RESULT_PENDING = 'aut018_result_pending';
    private string $work;
    private Aut017Jobs $jobs;

    /** Bind to the environment and its private storage and database. */
    public function __construct(
        string $private,
        private DriveSettings $settings,
        private DriveRun $run,
        private Connection $db,
        private DriveClient $drive,
    ) {
        $this->work = $private . '/drive-work';
        $this->jobs = new Aut017Jobs($db);
    }

    /** @return array<string,mixed> */
    public function receive(): array
    {
        QueueDocument::check(
            !$this->db->inTransaction() && !$this->db->getWriteDriver()->inTransaction(),
            'aut017_transaction',
        );
        $this->settings->requireAut017();
        SupportSnapshot::requireInnoDb($this->db);
        $this->run->admitQueue();
        $single = $this->job();
        if ($single !== null) {
            return $this->receiveSingle($single);
        }
        // Switching the issue format does not strand already open legacy requests.
        $legacySql = "SELECT 1 FROM aut_jobs WHERE issued_revision_id IS NOT NULL AND issued_conditions->>'$.format'=?";
        $params = [Aut017Package::DAY];
        if ($this->settings->singleRequestEnabled()) {
            $legacySql .= " AND status IN ('ISSUED','RECEIPT_PENDING') AND scheduled_on<=?";
            $params[] = AutProduction::today()->format('Y-m-d');
        }
        $legacy = $this->db->execute($legacySql . ' LIMIT 1', $params)->fetchColumn(0);
        if ($legacy === false) {
            return ['state' => 'IDLE', 'results' => []];
        }

        return $this->receiveLegacy();
    }

    /**
     * @param array<string,mixed> $job The active single request.
     * @return array<string,mixed>
     */
    private function receiveSingle(array $job): array
    {
        if (!(bool)(new AutProduction($this->db))->system()['enabled']) {
            return ['state' => 'STOPPED', 'results' => []];
        }
        $this->settings->requireRegistrationEnabled();
        $uuid = $job['request_uuid'];
        $history = new Aut017History($this->work);
        $history->requireCommit($this->db, $uuid, $this->settings->environment);
        try {
            $files = $this->drive->listAut018Result($uuid);
            if ($files === []) {
                $result = $job['scheduled_on'] < AutProduction::today()->format('Y-m-d')
                    ? $this->waiting($uuid, [], self::RESULT_PENDING)
                    : ['request_id' => $uuid, 'state' => 'RECEIPT_PENDING',
                        'error' => self::missingResultReason(Aut017Jobs::conditions($job))];
            } else {
                $result = $this->intake($job, ['result' => $files]);
            }
        } catch (DriveFailure $error) {
            if (in_array($error->category, ['maintenance', 'aut017_stopped'], true)) {
                throw $error;
            }
            $result = str_starts_with($error->category, 'database_')
                ? ['request_id' => $uuid, 'state' => 'RECEIPT_PENDING',
                    'error' => $error->category, 'retryable' => $error->retryable]
                : $this->waiting($uuid, [], $error->category);
        }
        if (isset($result['result_id'])) {
            $history->rememberCommit($result);
        }

        return ['state' => 'PROCESSED', 'results' => [$result]];
    }

    /** @return array<string,mixed> */
    private function receiveLegacy(): array
    {
        $inventory = [];
        foreach ($this->drive->listAut017() as $file) {
            $inventory[$file['request_uuid']][$file['role']][] = $file;
        }
        $this->confirmAbsent($inventory);
        if (!(bool)(new AutProduction($this->db))->system()['enabled']) {
            return ['state' => 'STOPPED', 'results' => []];
        }
        $this->settings->requireRegistrationEnabled();
        // A pinned legacy original can be rechecked even after its Drive entry becomes unavailable.
        $retained = $this->db->execute("SELECT j.request_uuid FROM aut_jobs j
            LEFT JOIN aut_registration_results r ON r.id=j.registration_result_id
            WHERE j.issued_revision_id IS NOT NULL AND j.issued_conditions->>'$.format'=? AND (
                (j.status='ABANDONED' AND (JSON_CONTAINS_PATH(j.issued_conditions,'one','$.receipt_waiting',
                    '$.comparison_recovery.artifacts.evidence','$.comparison_recovery.artifacts.completion')=1))
                OR (j.status='FAILED' AND r.id IS NOT NULL
                    AND JSON_UNQUOTE(JSON_EXTRACT(r.result,'$.artifacts.verified'))='false'
                    AND JSON_UNQUOTE(JSON_EXTRACT(r.result,'$.error'))<>'aut017_simulated')
            )", [Aut017Package::DAY]);
        while ($row = $retained->fetch('assoc')) {
            $inventory[$row['request_uuid']] ??= [];
        }
        $ordered = [];
        $results = [];
        $history = new Aut017History($this->work);
        foreach ($inventory as $uuid => $files) {
            $job = $this->job($uuid);
            $format = $job === null ? null : (Aut017Jobs::conditions($job)['format'] ?? null);
            if ($format === Aut017Package::SINGLE) {
                continue;
            }
            $history->requireCommit($this->db, $uuid, $this->settings->environment);
            if (
                $job === null || !in_array($job['status'], [
                    'ISSUED', 'RECEIPT_PENDING', 'COMPLETED', 'COMPLETED_ZERO',
                    'PARTIALLY_COMPLETED', 'FAILED', 'ABANDONED',
                ], true) || $job['issued_revision_id'] === null
            ) {
                $results[] = ['request_id' => $uuid, 'state' => 'REJECTED', 'error' => 'aut017_unissued'];
                continue;
            }
            $conditions = Aut017Jobs::conditions($job);
            $ordered[] = [$job, $files, [
                $job['scheduled_on'], Aut017Jobs::publicationSequence($conditions),
                $conditions['entry']['order'] ?? 0, $job['id'],
            ]];
        }
        usort($ordered, static fn(array $a, array $b): int => $a[2] <=> $b[2]);
        foreach ($ordered as [$job, $files]) {
            $this->guard();
            try {
                $receipt = $job['status'] === 'FAILED' && $job['registration_result_id'] !== null
                    ? AutRegistrationResults::byId($this->db, (string)$job['registration_result_id']) : null;
                if (
                    $job['status'] === 'ABANDONED' || ($receipt !== null
                        && !($receipt['artifacts']['verified'] ?? false)
                        && ($receipt['error'] ?? '') !== 'aut017_simulated')
                ) {
                    $results[] = $this->recoverComparison($job, $files, $receipt ?? []);
                    continue;
                }
                $result = $this->intake($job, $files);
                if (isset($result['result_id'])) {
                    $history->rememberCommit($result);
                }
                $results[] = $result;
            } catch (DriveFailure $error) {
                if (in_array($error->category, ['maintenance', 'aut017_stopped'], true)) {
                    throw $error;
                }
                if (
                    in_array($job['status'], ['ISSUED', 'RECEIPT_PENDING'], true)
                    && !str_starts_with($error->category, 'database_')
                ) {
                    $results[] = $this->waiting($job['request_uuid'], [], $error->category);
                } else {
                    $results[] = ['request_id' => $job['request_uuid'],
                        'state' => $error->retryable ? 'RECEIPT_PENDING' : 'REJECTED',
                        'error' => $error->category, 'retryable' => $error->retryable];
                }
            }
        }

        return ['state' => $results ? 'PROCESSED' : 'IDLE', 'results' => $results];
    }

    /**
     * Record absence only after a complete Drive listing. A missing previously observed file remains unconfirmed.
     *
     * @param array<string,array<string,list<array<string,mixed>>>> $inventory Complete Drive listing.
     */
    private function confirmAbsent(array $inventory): void
    {
        $today = AutProduction::today()->format('Y-m-d');
        $sql = "SELECT id,request_uuid,issued_conditions FROM aut_jobs WHERE scheduled_on<?
                AND status IN ('ISSUED','RECEIPT_PENDING') AND issued_revision_id IS NOT NULL
                AND issued_conditions->>'$.format'=?";
        $params = [$today, Aut017Package::DAY];
        $pending = $this->db->execute($sql, $params)->fetchAll('assoc');
        if ($pending === []) {
            return;
        }
        $this->db->transactional(function () use ($sql, $params, $inventory): void {
            $this->run->admitQueue();
            $this->jobs->system();
            foreach ($this->db->execute($sql . ' FOR UPDATE', $params)->fetchAll('assoc') as $row) {
                $conditions = Aut017Jobs::conditions($row);
                $observed = isset($inventory[$row['request_uuid']]);
                $previous = isset($conditions['receipt_error']) || !empty($conditions['receipt_waiting']);
                $check = [
                    'state' => $observed || $previous ? 'UNCONFIRMED' : 'ABSENT',
                    'reason' => $observed ? 'aut017_receipt_present' : ($previous ? 'aut017_receipt_missing' : null),
                ];
                if (!Aut017Quality::same($check, array_intersect_key($conditions['recovery_check'] ?? [], $check))) {
                    $conditions['recovery_check'] = $check + ['at' => Aut017Jobs::utcTimestamp()];
                    $this->jobs->save((int)$row['id'], $conditions);
                }
            }
        });
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,list<array<string,mixed>>> $files
     * @return array<string,mixed>
     */
    private function intake(array $job, array $files): array
    {
        $started = hrtime(true);
        $uuid = $job['request_uuid'];
        $artifacts = $paths = [];
        $single = (Aut017Jobs::conditions($job)['format'] ?? null) === Aut017Package::SINGLE;
        $receiptError = null;
        foreach ($files as $kind => $members) {
            if (count($members) !== 1 || isset($members[0]['error'])) {
                $receiptError ??= $members[0]['error'] ?? 'aut017_duplicate_submission';
                continue;
            }
            $file = $members[0];
            $max = ($kind === 'completion' ? 8 : 32) * Aut017Archive::MIB;
            if ($file['size'] <= 0 || $file['size'] > $max) {
                $receiptError ??= 'capacity';
                continue;
            }
            $artifacts[$kind] = $this->identity($file);
            $paths[$kind] = Aut017History::path($this->work, $file);
        }
        $previous = $this->previous($job, $artifacts);
        self::requirePartial($job, $artifacts);
        foreach ($artifacts as $kind => $file) {
            $artifacts[$kind] = $this->retainFile($file);
        }
        if ($previous !== null) {
            return $previous;
        }
        if ($receiptError !== null) {
            return $this->waiting($uuid, $artifacts, $receiptError);
        }
        if (!$single) {
            $inventory = [];
            foreach ($this->drive->listAut017($uuid) as $observed) {
                $kind = $observed['role'];
                if (isset($inventory[$kind]) || isset($observed['error'])) {
                    return $this->waiting($uuid, [], $observed['error'] ?? 'aut017_duplicate_submission');
                }
                $inventory[$kind] = $this->identity($observed);
            }
            try {
                self::requireArtifacts($artifacts, $inventory, 'receipt-inventory', 'aut017_receipt_changed');
            } catch (DriveFailure $error) {
                return $this->waiting($uuid, $artifacts, $error->category);
            }
            $artifacts = $inventory;
            if (!isset($paths['evidence'])) {
                return $this->waiting($uuid, $artifacts, 'aut017_evidence_pending');
            }
        }
        $binding = ['environment' => $this->settings->environment];
        $verified = $issue = null;
        $error = null;
        try {
            $evidence = $single
                ? Aut017Archive::result($paths['result'])
                : Aut017Archive::submission($paths['evidence'], true);
            $manifest = $evidence['manifest'];
            $claimed = $manifest['binding'];
            QueueDocument::check(
                $claimed['request_uuid'] === $uuid,
                $single ? 'aut017_issue_mismatch' : 'aut017_binding',
            );
            // The exact namespace and issue revision have to match before associating an attempt.
            $issue = Aut017IssueOriginal::read($this->work, $this->settings, $this->db, $job, $claimed);
            $binding = $claimed;
            QueueDocument::check($binding['verification'] === 'AI_WORK_PROCESS', 'aut017_simulated');
            $completion = null;
            if (!$single) {
                $reference = $manifest['completion'];
                if ($reference !== null && !isset($paths['completion'])) {
                    return $this->waiting($uuid, $artifacts, 'aut017_completion_pending');
                }
                $partial = Aut017Jobs::conditions($job)['receipt_waiting'] ?? [];
                QueueDocument::check(($reference !== null) === isset($paths['completion'])
                    && ($reference !== null || !isset($partial['completion'])), 'aut017_completion');
                if ($reference !== null) {
                    self::requireCompletion($artifacts['completion'], $reference);
                    $completion = Aut017Archive::submission($paths['completion'], false);
                }
            }
            $registered = [];
            $earlier = function () use ($issue, &$registered): array {
                $history = (new Aut017History($this->work))->earlier($this->db, $issue['earlier']);
                $registered = $history['registered'];

                return $history['rows'];
            };
            $verified = Aut017Evidence::verify($evidence, $completion, $issue, $earlier);
            $verified['originals'] += $registered;
            $error = $verified['result']['batch_hold'] !== null ? 'aut017_batch_hold' : null;
        } catch (DriveFailure | AdminDenied | TypeError | ValueError $failure) {
            $error = $failure instanceof DriveFailure ? $failure->category : 'aut017_evidence';
            if ($failure instanceof DriveFailure && $failure->retryable) {
                return $this->waiting($uuid, $artifacts, $error);
            }
            if (in_array($error, ['aut017_original', 'aut017_issue_mismatch'], true) && $issue === null) {
                return $this->waiting($uuid, [], $error);
            }
        }

        if ($verified !== null) {
            $artifacts['production'] = (new Aut017History($this->work))->retain(
                $verified['produced'],
                $verified['producedRevisions'],
                $verified['result']['slots'],
            );
        }
        $mediaFiles = null;
        $collectImages = true;
        try {
            foreach ($verified['verified'] ?? [] as $member) {
                if ($member['slotImages'] !== []) {
                    $mediaFiles = new ImportFiles($this->db);
                    $mediaFiles->acquire();
                    break;
                }
            }

            return $this->db->transactional(function () use (
                $uuid,
                $binding,
                $artifacts,
                $verified,
                $issue,
                $error,
                $started,
                $job,
                $mediaFiles,
            ): array {
                $this->guard(lock: true);
                $locked = $this->job($uuid, true);
                QueueDocument::check($locked !== null, 'aut017_unissued');
                $previous = $this->previous($locked, $artifacts);
                if ($previous !== null) {
                    return $previous;
                }
                self::requirePartial($locked, $artifacts);
                $issued = Aut017Jobs::conditions($job);
                $current = Aut017Jobs::conditions($locked);
                $mutable = ['receipt_error' => true, 'receipt_waiting' => true, 'recovery_check' => true];
                QueueDocument::check(
                    in_array($locked['status'], ['ISSUED', 'RECEIPT_PENDING'], true)
                    && $locked['issued_revision_id'] === $job['issued_revision_id']
                    && $locked['settings_hash'] === $job['settings_hash']
                    && $locked['approval_status'] === $job['approval_status']
                    && Aut017Quality::same(array_diff_key($issued, $mutable), array_diff_key($current, $mutable)),
                    'aut017_issue_mismatch',
                );

                return Aut017Registration::finalize(
                    $this->db,
                    $locked,
                    $binding,
                    $artifacts,
                    $verified,
                    $issue,
                    $error,
                    $started,
                    $mediaFiles,
                );
            });
        } catch (DriveFailure $failure) {
            throw $failure;
        } catch (Throwable) {
            if ($this->db->inTransaction()) {
                try {
                    $this->db->rollback(false);
                } catch (Throwable) {
                    // A disconnected driver is reset below.
                }
            }
            // A lost commit response is resolved using a fresh connection to the write database.
            try {
                $this->db->getWriteDriver()->disconnect();
                $current = $this->job($uuid);
                $committed = $current !== null ? $this->previous($current, $artifacts) : null;
                if ($committed !== null) {
                    return $committed;
                }
            } catch (DriveFailure $failure) {
                throw $failure;
            } catch (Throwable) {
                $collectImages = false;
                throw new DriveFailure('database_unconfirmed', retryable: true);
            }

            throw new DriveFailure('database_retry', retryable: true);
        } finally {
            $mediaFiles?->release($collectImages && !$this->db->inTransaction());
        }
    }

    /**
     * @param array<string,mixed> $file Authenticated Drive observation.
     * @return array<string,mixed> Verified read-back.
     */
    private function retainFile(array $file): array
    {
        $path = Aut017History::path($this->work, $file);
        $observed = $this->drive->inspectAut017($file, function (StreamInterface $stream) use ($file, $path): void {
            $bytes = $stream->read($file['size']);
            QueueDocument::check(strlen($bytes) === $file['size']
                && hash('sha256', $bytes) === $file['sha256Checksum'], 'aut017_original');
            if (DriveSettings::exists($path)) {
                (new Aut017History($this->work))->requireBytes($file);

                return;
            }
            try {
                AtomicFile::replace($path, $bytes);
            } catch (Throwable) {
                throw new DriveFailure('local_io', retryable: true);
            }
        });

        return $this->identity($observed);
    }

    /**
     * Recheck terminal receipts for comparison. The original result, attempt and status remain authoritative.
     *
     * @param array<string,mixed> $job Existing execution.
     * @param array<string,list<array<string,mixed>>> $files Current Drive inventory.
     * @param array<string,mixed> $receipt Immutable failed receipt, when present.
     * @return array<string,mixed>
     */
    private function recoverComparison(array $job, array $files, array $receipt): array
    {
        $uuid = $job['request_uuid'];
        $conditions = Aut017Jobs::conditions($job);
        $previous = $conditions['comparison_recovery'] ?? [];
        $roles = ['completion' => true, 'evidence' => true];
        $artifacts = array_intersect_key(
            ($receipt['artifacts'] ?? []) + ($conditions['receipt_waiting'] ?? []) + ($previous['artifacts'] ?? []),
            $roles,
        );
        $paths = [];
        $reason = null;
        $history = new Aut017History($this->work);
        foreach ($roles as $kind => $_) {
            $members = $files[$kind] ?? [];
            $ambiguous = count($members) > 1;
            if ($ambiguous) {
                $reason ??= 'aut017_duplicate_submission';
            }
            foreach ($members as $observed) {
                if (isset($observed['error'])) {
                    $reason ??= $observed['error'];
                    continue;
                }
                $file = $this->identity($observed);
                $limit = ($kind === 'evidence' ? 32 : 8) * Aut017Archive::MIB;
                if ($file['size'] <= 0 || $file['size'] > $limit) {
                    $reason ??= 'capacity';
                    continue;
                }
                try {
                    if (isset($artifacts[$kind])) {
                        Aut017DriveCheck::requireMatch(
                            'receipt-recovery',
                            $kind,
                            $artifacts[$kind],
                            $file,
                            'aut017_original_conflict',
                        );
                    }
                    if (!$ambiguous || isset($artifacts[$kind])) {
                        $artifacts[$kind] = $this->retainFile($file);
                        $paths[$kind] = Aut017History::path($this->work, $file);
                    }
                } catch (DriveFailure $error) {
                    $reason ??= $error->category;
                }
            }
            if (isset($artifacts[$kind]) && !isset($paths[$kind])) {
                try {
                    $path = Aut017History::path($this->work, $artifacts[$kind]);
                    if (!DriveSettings::exists($path)) {
                        $artifacts[$kind] = $this->retainFile($artifacts[$kind]);
                    }
                    $paths[$kind] = $history->requireBytes($artifacts[$kind]);
                } catch (DriveFailure $error) {
                    $reason ??= $error->category;
                }
            }
        }
        $attempt = null;
        $missing = 'evidence';
        $complete = false;
        if (isset($paths['evidence'])) {
            try {
                $evidence = Aut017Archive::submission($paths['evidence'], true);
                $manifest = $evidence['manifest'];
                $binding = $manifest['binding'];
                QueueDocument::check(
                    $binding['request_uuid'] === $uuid
                    && (($receipt['package_id'] ?? null) === null || $receipt['package_id'] === $binding['attempt_id']),
                    'aut017_binding',
                );
                $issue = Aut017IssueOriginal::read($this->work, $this->settings, $this->db, $job, $binding);
                $proof = Aut017Evidence::verify($evidence, null, $issue, [], comparisonOnly: true);
                $attempt = $binding['attempt_id'];
                $artifacts['production'] = $history->retain(
                    $proof['produced'],
                    $proof['producedRevisions'],
                    $proof['result']['slots'],
                );
                $complete = count($proof['produced']) === (int)$job['question_count'];
                $reference = $manifest['completion'];
                $missing = $reference !== null && !isset($paths['completion']) ? 'completion' : null;
                if ($reference !== null && isset($paths['completion'])) {
                    try {
                        self::requireCompletion($artifacts['completion'], $reference);
                    } catch (DriveFailure $error) {
                        $missing = 'completion';
                        $reason ??= $error->category;
                    }
                } elseif ($reference === null && isset($artifacts['completion'])) {
                    $reason ??= 'aut017_completion';
                }
            } catch (DriveFailure | AdminDenied | TypeError | ValueError $error) {
                $reason ??= $error instanceof DriveFailure ? $error->category : 'aut017_evidence';
            }
        }
        $record = compact('artifacts', 'attempt', 'missing', 'reason');
        if (!Aut017Quality::same($record, array_intersect_key($previous, $record))) {
            $this->db->transactional(function () use ($job, $uuid, $record): void {
                $this->guard(lock: true);
                $locked = $this->job($uuid, true);
                QueueDocument::check($locked !== null && $job['status'] === $locked['status']
                    && $job['registration_result_id'] === $locked['registration_result_id'], 'aut017_issue_mismatch');
                $conditions = Aut017Jobs::conditions($locked);
                $conditions['comparison_recovery'] = $record + ['checked_at' => Aut017Jobs::utcTimestamp()];
                $this->jobs->save((int)$job['id'], $conditions);
            });
        }

        $state = $complete && $missing === null && $reason === null
            ? 'COMPARISON_READY' : 'COMPARISON_INCOMPLETE';

        return ['request_id' => $uuid, 'state' => $state, 'error' => $reason];
    }

    /**
     * @param array<string,mixed> $file Retained completion identity.
     * @param array<string,mixed> $reference Evidence manifest's completion reference.
     */
    private static function requireCompletion(array $file, array $reference): void
    {
        $receipt = $reference['readback'];
        Aut017DriveCheck::requireMatch('receipt-completion', 'completion', [
            'id' => $receipt['file_id'], 'parent' => $receipt['folder_id'], 'name' => $receipt['name'],
            'version' => $receipt['version'], 'size' => $reference['size'], 'sha256Checksum' => $reference['sha256'],
        ], $file, 'aut017_completion');
    }

    /**
     * @param array<string,mixed> $file
     * @return array<string,mixed>
     */
    private function identity(array $file): array
    {
        return array_intersect_key($file, array_flip(['id', 'mimeType', 'size', 'sha256Checksum', 'version', 'name']))
            + ['parent' => $this->settings->id('pending_folder_id'), 'principal' => $this->settings->aut017Submitter()];
    }

    /** @return array<string,mixed>|null */
    private function job(?string $uuid = null, bool $lock = false): ?array
    {
        $selection = $uuid === null
            ? "j.issued_conditions->>'$.format'=? AND j.issued_revision_id IS NOT NULL
                AND j.status IN ('ISSUED','RECEIPT_PENDING') AND j.registration_result_id IS NULL
                ORDER BY j.id LIMIT 2"
            : 'j.request_uuid=?';
        $rows = $this->db->execute(
            'SELECT j.*,e.id AS exam_id,e.code AS exam_code,c.code AS cert_code,
                r.revision_no,r.settings,r.approval_status,LOWER(HEX(r.settings_hash)) AS settings_hash
             FROM aut_jobs j JOIN aut_profiles p ON p.id=j.profile_id
             JOIN exam_versions e ON e.id=p.exam_version_id JOIN certifications c ON c.id=e.certification_id
             LEFT JOIN aut_profile_revisions r ON r.profile_id=j.profile_id AND r.id=j.issued_revision_id
             WHERE ' . $selection . ($lock ? ' FOR UPDATE' : ''),
            [$uuid ?? Aut017Package::SINGLE],
        )->fetchAll('assoc');
        QueueDocument::check(count($rows) <= 1, 'aut017_duplicate');

        return $rows[0] ?? null;
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $artifacts
     * @return array<string,mixed>|null
     */
    private function previous(array $job, array $artifacts): ?array
    {
        if ($job['registration_result_id'] === null) {
            return null;
        }
        $result = AutRegistrationResults::byId($this->db, (string)$job['registration_result_id']);
        QueueDocument::check($result !== null, 'database_unconfirmed');
        $fixed = $result['artifacts'];
        unset($fixed['verified'], $fixed['production'], $artifacts['production']);
        self::requireArtifacts($fixed, $artifacts, 'receipt-replay', 'aut017_original_conflict');

        return $result;
    }

    /**
     * @param array<string,mixed> $expected One record per artifact role.
     * @param array<string,mixed> $actual One record per artifact role.
     */
    private static function requireArtifacts(array $expected, array $actual, string $stage, string $category): void
    {
        foreach ($expected + $actual as $role => $_) {
            if (!isset($expected[$role], $actual[$role])) {
                Aut017DriveCheck::reject(
                    $stage,
                    $role,
                    $expected[$role]['version'] ?? null,
                    $actual[$role]['version'] ?? null,
                    ['inventory'],
                    $category,
                );
            }
            Aut017DriveCheck::requireMatch($stage, $role, $expected[$role], $actual[$role], $category);
        }
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $artifacts
     */
    private static function requirePartial(array $job, array $artifacts): void
    {
        $prior = Aut017Jobs::conditions($job)['receipt_waiting'] ?? [];
        foreach ($prior as $kind => $record) {
            if (isset($artifacts[$kind])) {
                Aut017DriveCheck::requireMatch(
                    'receipt-partial',
                    $kind,
                    $record,
                    $artifacts[$kind],
                    'aut017_original_conflict',
                );
            }
        }
    }

    /**
     * @param array<string,mixed> $artifacts
     * @return array<string,mixed>
     */
    private function waiting(string $uuid, array $artifacts, string $reason): array
    {
        return $this->db->transactional(function () use ($uuid, $artifacts, $reason): array {
            $this->guard(lock: true);
            $job = $this->job($uuid, true);
            QueueDocument::check($job !== null, 'aut017_unissued');
            $conditions = Aut017Jobs::conditions($job);
            $single = ($conditions['format'] ?? null) === Aut017Package::SINGLE;
            $active = in_array($job['status'], ['ISSUED', 'RECEIPT_PENDING'], true);
            if ($single && !$active) {
                return ['request_id' => $uuid, 'state' => 'IGNORED'];
            }
            $prior = $this->previous($job, $artifacts);
            if ($prior !== null) {
                return $prior;
            }
            QueueDocument::check($active, 'aut017_unissued');
            self::requirePartial($job, $artifacts);
            $original = $conditions;
            $missing = $reason === self::RESULT_PENDING;
            if ($missing) {
                $reason = self::missingResultReason($conditions);
            }
            if ($single && $job['scheduled_on'] < AutProduction::today()->format('Y-m-d')) {
                $absent = $reason === self::RESULT_PENDING;
                $check = ['state' => $absent ? 'ABSENT' : 'UNCONFIRMED', 'reason' => $absent ? null : $reason];
                $previous = array_intersect_key($conditions['recovery_check'] ?? [], $check);
                if (!Aut017Quality::same($check, $previous)) {
                    $conditions['recovery_check'] = $check + ['at' => Aut017Jobs::utcTimestamp()];
                }
            }
            if (!$missing) {
                $conditions['receipt_waiting'] = $artifacts + ($conditions['receipt_waiting'] ?? []);
                $conditions['receipt_error'] = $reason;
            }
            $status = $missing ? $job['status'] : 'RECEIPT_PENDING';
            if ($status !== $job['status'] || !Aut017Quality::same($conditions, $original)) {
                $this->jobs->save((int)$job['id'], $conditions, ['status' => $status]);
            }

            return ['request_id' => $uuid, 'state' => 'RECEIPT_PENDING', 'error' => $reason];
        });
    }

    /** @param array<string,mixed> $conditions */
    private static function missingResultReason(array $conditions): string
    {
        return $conditions['receipt_error']
            ?? (empty($conditions['receipt_waiting']) ? self::RESULT_PENDING : 'aut017_receipt_missing');
    }

    /** Check the existing runtime and production stops before reads and before committing. */
    private function guard(bool $lock = false): void
    {
        $this->run->admitQueue();
        $system = $lock ? $this->jobs->system() : (new AutProduction($this->db))->system();
        QueueDocument::check((bool)$system['enabled'], 'aut017_stopped');
    }
}
