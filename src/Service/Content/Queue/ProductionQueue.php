<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Content\AutContentPackage;
use App\Service\Content\AutQualityRule;
use App\Service\Drive\DriveClient;
use App\Service\Drive\DriveFailure;
use App\Service\Drive\DriveSettings;
use DateTimeImmutable;
use DateTimeZone;

/** The caller holds DriveRun::exclusive for the entire read/modify/write operation. */
final class ProductionQueue
{
    public const INPUTS = [
        'request_id', 'priority', 'certification', 'exam', 'requested', 'conditions', 'enabled',
    ];
    public const OUTPUTS = [
        'state', 'run_id', 'package_id', 'started_at', 'ended_at', 'produced', 'passed', 'held', 'failed',
        'registered', 'evidence_id', 'completion_id', 'result_id', 'error', 'archive_pending',
    ];
    private const TERMINAL = ['REGISTERED', 'PARTIALLY_REGISTERED', 'HELD', 'REJECTED'];
    private const STORAGE_LIMIT = 8388608;
    /**
     * @var array<string,mixed>
     */
    private array $state;

    /** Read an initialized queue or create it once during a stopped setup. */
    public function __construct(
        private readonly string $file,
        private readonly QueueProfile $profile,
        bool $initialize = false,
    ) {
        if ($initialize) {
            QueueDocument::check(!DriveSettings::exists($file), 'queue_state');
            QueueDocument::save($file, [
                'format' => 'aut-production-queue-1', 'environment' => $profile->environment,
                'generation' => $profile->generation, 'last_day' => null, 'active' => null, 'entries' => [],
            ]);
        }
        $this->state = QueueDocument::read($file, self::STORAGE_LIMIT);
        QueueDocument::check(
            ($this->state['format'] ?? null) === 'aut-production-queue-1'
                && ($this->state['environment'] ?? null) === $profile->environment
                && ($this->state['generation'] ?? null) === $profile->generation,
            'queue_generation',
        );
    }

    /**
     * Import owner inputs, then claim once per JST date unless the owner explicitly issues another run.
     *
     * @param list<list<mixed>> $rows
     * @return array<string,mixed>
     */
    public function claim(array $rows, string $execution, DateTimeImmutable $now, bool $manualIssue = false): array
    {
        QueueDocument::check(QueueDocument::code($execution), 'queue_executor');
        QueueDocument::check(array_shift($rows) === self::INPUTS && count($rows) <= 500, 'queue_sheet');
        $incoming = [];
        foreach ($rows as $row) {
            if (!$row || $row === ['']) {
                continue;
            }
            $input = self::parseInput($row, $this->profile->maxRequested);
            $id = $input['request_id'];
            QueueDocument::check(!isset($incoming[$id]), 'queue_duplicate');
            $incoming[$id] = $input;
        }

        $day = $now->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d');
        QueueDocument::check($this->state['last_day'] === null || $day >= $this->state['last_day'], 'queue_clock');
        $pending = [];
        foreach ($incoming as $id => $input) {
            $entry = $this->state['entries'][$id] ?? [
                'state' => 'WAITING', 'sequence' => count($this->state['entries']),
            ];
            if ($entry['state'] === 'WAITING') {
                $entry['input'] = $input;
                $this->state['entries'][$id] = $entry;
                if ($input['enabled']) {
                    $pending[] = [$input['priority'], $entry['sequence'], $id];
                }
            }
        }

        $active = $this->active();
        if ($active !== null) {
            $id = $active['input']['request_id'];
            QueueDocument::check(($incoming[$id] ?? null) === $active['input'], 'queue_request_changed');
            if ($active['session'] !== $execution) {
                throw new DriveFailure('queue_active');
            }
            $this->save();

            return $active;
        }
        if (!$pending || ($this->state['last_day'] === $day && !$manualIssue)) {
            $this->save();

            return ['state' => 'IDLE'];
        }

        sort($pending);
        $id = $pending[0][2];
        $entry = $this->state['entries'][$id];
        $identity = $this->profile->identity();
        QueueDocument::check($entry['input']['certification'] === $identity['certification']
            && $entry['input']['exam'] === $identity['exam'], 'queue_plan_scope');
        AutQualityRule::requireActive($identity, $now, $this->profile->environment);
        $uuid = random_bytes(16);
        $uuid[6] = chr((ord($uuid[6]) & 0x0f) | 0x40);
        $uuid[8] = chr((ord($uuid[8]) & 0x3f) | 0x80);
        $policy = $this->profile->evidencePolicy();
        $entry['request'] = $identity + [
            'request_id' => $id, 'run_id' => 'run-' . bin2hex(random_bytes(16)),
            'package_id' => vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($uuid), 4)),
            'requested' => $entry['input']['requested'], 'created_by' => $this->profile->worker,
            'conditions' => $entry['input']['conditions'],
        ] + ($policy === [] ? [] : ['evidence_policy' => $policy]);
        $entry['approval_sha256'] = $this->profile->digest;
        $entry['session'] = $execution;
        $entry['started_at'] = self::time($now);
        $entry['state'] = 'PRODUCING';
        $this->state['last_day'] = $day;
        $this->state['active'] = $id;
        $this->replace($entry);

        return $entry;
    }

    /**
     * @param list<list<mixed>> $rows
     * @param array<string,mixed> $entry
     */
    public function requireUnchanged(array $rows, array $entry): void
    {
        QueueDocument::check(array_shift($rows) === self::INPUTS && count($rows) <= 500, 'queue_sheet');
        $matches = array_values(array_filter($rows, static fn($row) => is_array($row)
            && ($row[0] ?? null) === $entry['input']['request_id']));
        QueueDocument::check(
            count($matches) === 1 && self::parseInput($matches[0], $this->profile->maxRequested) === $entry['input'],
            'queue_request_changed',
        );
        QueueDocument::check($entry['approval_sha256'] === $this->profile->digest, 'queue_profile_changed');
    }

    /** @return list<array<string,mixed>> */
    public function pendingArchives(): array
    {
        return array_values(array_filter(
            $this->state['entries'],
            static fn(array $entry): bool => ($entry['archive_pending'] ?? false) === true,
        ));
    }

    /** Report whether the configured environment has spent today's dispatch slot. */
    public function dispatchSpent(DateTimeImmutable $now): bool
    {
        $day = $now->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d');
        QueueDocument::check($this->state['last_day'] === null || $day >= $this->state['last_day'], 'queue_clock');

        return $day === $this->state['last_day'];
    }

    /**
     * Publish the private state without the DB checkpoint or private publication journal.
     *
     * @return array<string,mixed>
     */
    public function projection(): array
    {
        $entries = $this->state['entries'];
        foreach ($entries as &$entry) {
            unset($entry['approval_sha256'], $entry['resume_state']);
        }
        unset($entry);

        return [
            'environment' => $this->profile->environment, 'generation' => $this->profile->generation,
            'active' => $this->state['active'], 'entries' => $entries,
        ];
    }

    /**
     * Grant one execution once, after the plan has been frozen and published.
     *
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $ticket
     * @return array<string,mixed>
     */
    public function grant(array $entry, string $execution, array $ticket): array
    {
        $this->requireProduction($entry);
        QueueDocument::check(
            $entry['session'] === 'server' && !isset($entry['grant'])
            && isset($entry['request']['plan']) && preg_match('/\Awork-[a-f0-9]{32}\z/', $execution) === 1,
            'queue_executor',
        );
        $entry['session'] = $execution;
        $entry['grant'] = $ticket;
        $this->replace($entry);

        return $entry;
    }

    /** @return array<string,mixed>|null */
    public function active(): ?array
    {
        $id = $this->state['active'];

        return $id === null ? null : $this->state['entries'][$id];
    }

    /** @return array<string,mixed> */
    public function entry(string $id): array
    {
        QueueDocument::check(isset($this->state['entries'][$id]), 'queue_request');

        return $this->state['entries'][$id];
    }

    /**
     * Freeze an independently verified support issuance and the approved allocation.
     *
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $receipt
     * @param array<string,mixed> $coverage
     * @return array<string,mixed>
     */
    public function plan(array $entry, array $receipt, array $coverage, DateTimeImmutable $now): array
    {
        $this->requireProduction($entry);
        $manifest = $receipt['manifest'];
        QueueDocument::check(
            $manifest['environment'] === $this->profile->environment
                && $now <= AutContentPackage::instant($manifest['acquired_at'])->modify('+36 hours'),
            'support_stale',
        );
        $support = [
            'snapshot_id' => $manifest['snapshot_id'], 'comparison_digest' => $manifest['comparison_digest'],
            'file_id' => $receipt['drive_file_id'], 'parent_id' => $receipt['drive_parent_id'],
            'mime_type' => $receipt['mime_type'], 'version' => $receipt['drive_version'],
            'before_version' => $receipt['drive_version'], 'after_version' => $receipt['drive_version'],
            'sha256' => $receipt['zip_sha256'], 'size' => $receipt['zip_size'],
        ];
        $request = $entry['request'];
        $plan = $this->profile->plan($request['requested'], $coverage);
        QueueDocument::check(!isset($request['support']) || ($request['support'] === $support
            && $request['plan'] === $plan), 'queue_plan_changed');
        $entry['request'] = $request + ['support' => $support, 'plan' => $plan];
        $this->replace($entry);

        return $entry;
    }

    /** @return array<string,mixed>|null */
    public function checkpoint(): ?array
    {
        return $this->state['checkpoint'] ?? null;
    }

    /**
     * Remember independently observed versions while waiting for the other artifacts.
     *
     * @param array<string,mixed> $entry
     * @param list<array<string,mixed>> $files
     * @return array<string,mixed>
     */
    public function receive(array $entry, string $role, array $files): array
    {
        $this->requireProduction($entry);
        QueueDocument::check($this->active() === $entry && isset($entry['grant'])
            && in_array($role, ['completion', 'evidence', 'observation'], true), 'queue_executor');
        $prior = $entry['received'][$role] ?? [];
        $seen = $prior;
        $baseline = reset($prior);
        foreach ($files as $file) {
            $existing = $seen[$file['id']] ?? null;
            QueueDocument::check(
                $existing === null || DriveClient::matches($existing, $file),
                'queue_artifact_changed',
            );
            QueueDocument::check($baseline === false || ($baseline['sha256Checksum'] === $file['sha256Checksum']
                && $baseline['size'] === $file['size']), 'queue_artifact_conflict');
            $seen[$file['id']] = $file;
        }
        QueueDocument::check(count($seen) <= 100, 'queue_capacity');
        if ($seen !== $prior) {
            $entry['received'][$role] = $seen;
            $this->replace($entry);
        }

        return $entry;
    }

    /**
     * Confirm a read-back and move to the registration or terminal quality state.
     *
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $evidence
     * @param array<string,mixed>|null $completion
     * @param array<string,mixed> $counts
     * @param array<string,mixed>|null $observation
     * @return array<string,mixed>
     */
    public function submit(
        array $entry,
        array $evidence,
        ?array $completion,
        array $counts,
        ?array $observation,
        DateTimeImmutable $now,
        string $holdReason = 'quality_disposition',
    ): array {
        $this->requireProduction($entry);
        QueueDocument::check($this->active() === $entry && isset($entry['grant']), 'queue_executor');
        $requested = $entry['input']['requested'];
        foreach (['produced', 'passed', 'held', 'failed'] as $key) {
            $n = $counts[$key] ?? null;
            QueueDocument::check(is_int($n) && $n >= 0 && $n <= $requested, 'queue_counts');
        }
        QueueDocument::check(count($counts) === 5 && ($counts['requested'] ?? null) === $requested
            && $counts['produced'] === $counts['passed'] + $counts['held'] + $counts['failed']
            && ($completion === null) === ($counts['passed'] === 0)
            && (($completion === null || $this->profile->method === QueueProfile::WORK_PROCESS)
                === ($observation === null)), 'queue_counts');
        $entry['counts'] = $counts;
        $entry['observation'] = $observation;
        $entry['evidence'] = $evidence;
        $entry['completion'] = $completion;
        $entry['error'] = null;
        $entry['state'] = 'REGISTRATION_WAIT';
        if ($completion === null) {
            $entry['state'] = $entry['counts']['failed'] === $entry['counts']['requested'] ? 'REJECTED' : 'HELD';
            $entry['ended_at'] = self::time($now);
            $entry['error'] = $holdReason;
        }
        $this->replace($entry);

        return $entry;
    }

    /**
     * @param array<string,mixed> $entry
     * @return array<string,mixed>
     */
    public function beforeRegistration(array $entry): array
    {
        QueueDocument::check(
            in_array($entry['state'], ['REGISTRATION_WAIT', 'RESULT_UNKNOWN', 'RESULT_UNSENT'], true),
            'queue_transition',
        );
        if ($entry['state'] === 'REGISTRATION_WAIT') {
            $entry['state'] = 'RESULT_UNKNOWN';
            $this->replace($entry);
        }

        return $entry;
    }

    /**
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    public function result(array $entry, array $result, bool $delivered, DateTimeImmutable $now): array
    {
        QueueDocument::check(in_array($entry['state'], ['RESULT_UNKNOWN', 'RESULT_UNSENT'], true), 'queue_transition');
        $request = $entry['request'];
        $file = $entry['completion'];
        QueueDocument::check(
            ($result['environment'] ?? null) === $this->profile->environment
                && ($result['zip_sha256'] ?? null) === $file['sha256Checksum']
                && ($result['drive_file_id'] ?? null) === $file['id']
                && ($result['drive_version'] ?? null) === $file['version'],
            'queue_result',
        );
        foreach (['request_id', 'run_id', 'package_id'] as $key) {
            QueueDocument::check(($result[$key] ?? null) === $request[$key], 'queue_result');
        }
        $registered = $result['counts']['registered'] ?? null;
        QueueDocument::check(is_int($registered) && $registered >= 0 && $registered <= $entry['counts']['passed']
            && (($result['status'] === 'REGISTERED') === ($registered > 0)), 'queue_result');
        if ($delivered && !$result['retryable']) {
            $this->state['checkpoint'] = $result;
        }
        $entry['result'] = $result;
        $entry['error'] = $result['error'];
        $entry['state'] = 'RESULT_UNSENT';
        if ($delivered) {
            if ($result['retryable']) {
                // A retryable DB outcome is distinct from a terminal quality hold.
                $entry['state'] = 'RESULT_UNKNOWN';
            } else {
                $entry['state'] = $registered === $request['requested'] ? 'REGISTERED'
                    : ($registered > 0 ? 'PARTIALLY_REGISTERED' : $result['status']);
                $entry['ended_at'] = self::time($now);
                $entry['archive_pending'] = $registered > 0;
            }
        }
        $this->replace($entry);

        return $entry;
    }

    /**
     * @param array<string,mixed> $entry
     * @return array<string,mixed>
     */
    public function note(array $entry, string $error, bool $retryable): array
    {
        $entry['error'] = $error;
        if (in_array($entry['state'], ['PRODUCING', 'EXECUTION_ERROR'], true)) {
            $entry['state'] = $retryable ? 'EXECUTION_ERROR' : 'OWNER_REVIEW';
        } elseif ($entry['state'] === 'REGISTRATION_WAIT' && !$retryable) {
            $entry['resume_state'] = $entry['state'];
            $entry['state'] = 'OWNER_REVIEW';
        }
        $this->replace($entry);

        return $entry;
    }

    /**
     * Resume only a stopped pre-DB attempt, keeping its original executor, package and artifacts.
     *
     * @param array<string,mixed> $entry
     * @return array<string,mixed>
     */
    public function resume(array $entry): array
    {
        QueueDocument::check(in_array($entry['state'], ['OWNER_REVIEW', 'EXECUTION_ERROR'], true)
            && $entry['approval_sha256'] === $this->profile->digest, 'queue_transition');
        $entry['state'] = $entry['resume_state'] ?? 'PRODUCING';
        $entry['error'] = null;
        unset($entry['resume_state']);
        $this->replace($entry);

        return $entry;
    }

    /**
     * Operator stops an unregistered run after work is drained. Unknown DB results must be reconciled first.
     *
     * @param array<string,mixed> $entry
     * @return array<string,mixed>
     */
    public function hold(array $entry, string $reason, DateTimeImmutable $now): array
    {
        QueueDocument::check(in_array($entry['state'], ['PRODUCING', 'EXECUTION_ERROR', 'OWNER_REVIEW',
            'REGISTRATION_WAIT'], true) && QueueDocument::code($reason), 'queue_transition');
        $entry['state'] = 'HELD';
        $entry['ended_at'] = self::time($now);
        $entry['error'] = $reason;
        $this->replace($entry);

        return $entry;
    }

    /**
     * @param array<string,mixed> $entry
     * @return array<string,mixed>
     */
    public function archive(array $entry): array
    {
        QueueDocument::check(
            in_array($entry['state'], ['REGISTERED', 'PARTIALLY_REGISTERED'], true),
            'queue_transition',
        );
        $entry['archive_pending'] = false;
        unset($entry['archive_error']);
        $this->replace($entry);

        return $entry;
    }

    /** @param array<string,mixed> $entry */
    public function archiveFailed(array $entry, string $category): void
    {
        if (($entry['archive_error'] ?? null) !== $category) {
            $entry['archive_error'] = $category;
            $this->replace($entry);
        }
    }

    /**
     * @param list<mixed> $row
     * @return array{request_id:string,priority:int,certification:string,exam:string,requested:int,conditions:string,enabled:bool}
     */
    public static function parseInput(array $row, int $maximum): array
    {
        QueueDocument::check(array_is_list($row) && count($row) === 7
            && QueueDocument::code($row[0]) && is_int($row[1]) && $row[1] >= 0 && $row[1] <= 999999
            && QueueDocument::code($row[2]) && QueueDocument::examCode($row[3])
            && is_int($row[4]) && $row[4] >= 1 && $row[4] <= $maximum
            && is_string($row[5]) && strlen($row[5]) <= 4096 && !str_starts_with(ltrim($row[5]), '=')
            && is_bool($row[6]), 'queue_sheet');

        return array_combine(self::INPUTS, $row);
    }

    /**
     * @param array<string,mixed> $expected
     * @param array<string,mixed> $actual
     */
    public static function matchFile(array $expected, array $actual): void
    {
        QueueDocument::check(DriveClient::matches($expected, $actual)
            && ($actual['mimeType'] ?? null) === DriveSettings::ZIP, 'queue_artifact_changed');
    }

    /** @param array<string,mixed> $entry */
    private function requireProduction(array $entry): void
    {
        QueueDocument::check(in_array($entry['state'], ['PRODUCING', 'EXECUTION_ERROR'], true), 'queue_transition');
    }

    /** @param array<string,mixed> $entry */
    private function replace(array $entry): void
    {
        $id = $entry['input']['request_id'];
        if ($this->state['active'] === $id && in_array($entry['state'], self::TERMINAL, true)) {
            $this->state['active'] = null;
        }
        $this->state['entries'][$id] = $entry;
        $this->save();
    }

    /** Atomically store the queue and its idempotency records. */
    private function save(): void
    {
        QueueDocument::save($this->file, $this->state, self::STORAGE_LIMIT);
    }

    /** Serialize internal timestamps in UTC. */
    private static function time(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
