<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Content\AutContentPackage;
use App\Service\Content\AutQualityRule;
use App\Service\Content\ImportPackage;
use App\Service\Drive\DriveClient;
use App\Service\Drive\DriveFailure;
use App\Service\Drive\DriveSettings;
use DateTimeImmutable;
use DateTimeZone;

/** Private journal under the existing deploy.lock. Waiting rows are separate from issued requests. */
final class BatchQueue
{
    public const HEADER = [
        'request_id', 'state', 'run_id', 'attempt_id', 'package_id', 'prepared_at', 'submitted_at', 'processed_at',
        'produced', 'passed', 'held', 'failed', 'unproduced', 'registered', 'evidence_id', 'completion_id',
        'result_id', 'error', 'results_pending', 'sheet_pending',
    ];
    private const LIMIT = 8388608;
    /**
     * @var array<string,mixed>
     */
    private array $state;
    private string $file;

    /** Migrate only a drained journal. Retain the old journal and its publication bytes verbatim. */
    public function __construct(private string $private, private QueueProfile $profile, bool $initialize = false)
    {
        $this->file = $private . '/aut-batch-state.json';
        if ($initialize) {
            QueueDocument::check(!DriveSettings::exists($this->file), 'queue_state');
            $old = QueueDocument::read($private . '/aut-queue-state.json', self::LIMIT);
            QueueDocument::check(
                $old['format'] === 'aut-production-queue-1' && $old['active'] === null
                && $old['environment'] === $profile->environment && $old['generation'] !== $profile->generation,
                'queue_generation',
            );
            $used = [];
            foreach ($old['entries'] as $id => $entry) {
                QueueDocument::check(in_array($entry['state'], [
                    'REGISTERED', 'PARTIALLY_REGISTERED', 'HELD', 'REJECTED', 'WAITING',
                ], true) && empty($entry['archive_pending']), 'queue_drain');
                if ($entry['state'] !== 'WAITING') {
                    $used[] = $id;
                }
            }
            $this->state = [
                'format' => 'aut-production-queue-2', 'environment' => $profile->environment,
                'generation' => $profile->generation, 'previous' => ImportPackage::digest($old),
                'previous_generation' => $old['generation'], 'used' => $used, 'last_day' => $old['last_day'],
                'checkpoint' => $old['checkpoint'] ?? null, 'waiting' => [], 'entries' => [], 'active' => null,
                'sheet' => [self::HEADER],
            ];
            $this->save();
        }
        $this->state = QueueDocument::read($this->file, self::LIMIT);
        QueueDocument::check($profile->batch && $this->state['format'] === 'aut-production-queue-2'
            && $this->state['generation'] === $profile->generation
            && $this->state['environment'] === $profile->environment, 'queue_generation');
    }

    /** @return array<string,mixed> */
    public function legacy(): array
    {
        $old = QueueDocument::read($this->private . '/aut-queue-state.json', self::LIMIT);
        QueueDocument::check(ImportPackage::digest($old) === $this->state['previous'], 'queue_generation');

        return $old;
    }

    /** @return array<string,mixed> */
    public function state(): array
    {
        return $this->state;
    }

    /** @return array<string,mixed>|null */
    public function active(): ?array
    {
        return $this->state['entries'][$this->state['active']] ?? null;
    }

    /**
     * @param list<list<mixed>> $rows
     * @return array<string,mixed>|null
     */
    public function next(array $rows, DateTimeImmutable $now, bool $manualIssue = false): ?array
    {
        QueueDocument::check(array_shift($rows) === ProductionQueue::INPUTS && count($rows) <= 500, 'queue_sheet');
        $day = $now->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d');
        QueueDocument::check($day >= $this->state['last_day'], 'queue_clock');
        $pending = $incoming = [];
        foreach ($rows as $row) {
            if (!$row || $row === ['']) {
                continue;
            }
            $input = ProductionQueue::parseInput($row, 500);
            $id = $input['request_id'];
            QueueDocument::check(!isset($incoming[$id]), 'queue_duplicate');
            $incoming[$id] = $input;
            if (in_array($id, $this->state['used'], true) || isset($this->state['entries'][$id])) {
                continue;
            }
            $this->state['waiting'][$id] ??= count($this->state['waiting']);
            if ($input['enabled']) {
                QueueDocument::check($input['requested'] === 50, 'queue_counts');
                $pending[] = [$input['priority'], $this->state['waiting'][$id], $id];
            }
        }
        $active = $this->active();
        if ($active !== null) {
            QueueDocument::check(($incoming[$this->state['active']] ?? null) === $active['input']
                && $active['profile'] === $this->profile->digest, 'queue_request_changed');

            return null;
        }
        $this->save();
        if (!$pending || ($day === $this->state['last_day'] && !$manualIssue)) {
            return null;
        }
        sort($pending);
        AutQualityRule::requireActive($this->profile->identity(), $now, $this->profile->environment);

        return $incoming[$pending[0][2]];
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed> $receipt
     * @param array<string,mixed> $coverage
     * @param array<string,mixed> $official
     * @return array<string,mixed>
     */
    public function stage(
        array $input,
        array $receipt,
        array $coverage,
        array $official,
        DriveSettings $settings,
    ): array {
        $id = $input['request_id'];
        $request = $this->profile->identity() + [
            'format' => 'aut-production-request-2', 'request_id' => $id, 'generation' => $this->profile->generation,
            'run_id' => 'run-' . bin2hex(random_bytes(16)), 'created_by' => $this->profile->worker,
            'requested' => 50, 'conditions' => $input['conditions'], 'plan' => $this->profile->plan(50, $coverage),
            'approvals' => ['AUT010-J15', 'AUT010-J16', 'AUT010-J17', 'AUT010-J18', 'AUT010-J19', 'AUT010-J20',
                'AUT010-J21', 'AUT-012-REV01'],
            'evidence_policy' => $this->profile->evidencePolicy(), 'support' => $receipt,
            'official_sha256' => ImportPackage::digest($official), 'prepared_at' => self::now(),
            'completion_folder_id' => $settings->id('pending_folder_id'),
            'evidence_folder_id' => $settings->id('evidence_folder_id'),
        ];
        $request['request_sha256'] = ImportPackage::digest($request);
        $entry = ['request' => $request, 'input' => $input, 'profile' => $this->profile->digest,
            'attempts' => [], 'state' => null, 'published' => false, 'results_pending' => false,
            'sheet_pending' => true, 'db_resolution_required' => false,
            'production_ref' => ProductionSnapshot::preserve($this->private, $this->profile->production())];
        $this->state['active'] = $id;
        $this->state['last_day'] = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d');
        $this->put($entry);

        return $entry;
    }

    /** @param array<string,mixed> $entry */
    public function put(array $entry): void
    {
        $id = $entry['request']['request_id'];
        QueueDocument::check($id === $this->state['active'], 'queue_transition');
        $previous = $this->active();
        if ($previous !== null && isset($previous['attempt_id'])) {
            foreach (['attempt_id', 'completion', 'evidence', 'package_id'] as $field) {
                QueueDocument::check($entry[$field] === $previous[$field], 'queue_selection');
            }
        }
        if ($entry['db_resolution_required']) {
            QueueDocument::check($entry['state'] === 'RECEIVED', 'database_unconfirmed');
        }
        if (isset($entry['result'])) {
            $this->state['checkpoint'] = $entry['result'];
        }
        $this->state['entries'][$id] = $entry;
        $this->save();
    }

    /** @param array<string,mixed> $entry */
    public function delivered(array $entry): void
    {
        QueueDocument::check(!$entry['results_pending'] && !$entry['sheet_pending']
            && in_array($entry['state'], ['DONE', 'HELD'], true), 'queue_transition');
        $this->state['active'] = null;
        $this->save();
    }

    /**
     * Keep the observed originals and owner decision without reopening a terminal request.
     *
     * @param array<string,mixed> $attempts
     * @param list<array<string,mixed>> $scope
     * @return array<string,mixed>
     */
    public function partial(string $id, array $attempts, array $scope, string $decision, string $reason): array
    {
        $entry = &$this->state['entries'][$id];
        QueueDocument::check($entry['state'] === 'HELD' && !$entry['db_resolution_required']
            && !isset($entry['attempt_id']) && !isset($entry['result']) && !isset($entry['evidence'])
            && $scope && !isset($entry['partial']['approved_at']), 'queue_transition');
        $digest = ImportPackage::digest($scope);
        $record = ['scope' => $scope, 'sha256' => $digest];
        if ($decision !== 'inspect') {
            QueueDocument::check($decision === $digest && ($entry['partial']['sha256'] ?? null) === $digest
                && QueueDocument::code($reason), 'comparison_changed');
            $record += ['approved_at' => self::now(), 'reason' => $reason];
        }
        $entry['attempts'] = $attempts;
        $entry['partial'] = $record;
        $this->save();

        return $record;
    }

    /** @param array<string,mixed> $attempts Latest verified versions, separate from the owner decision. */
    public function observePartial(string $id, array $attempts): void
    {
        $entry = &$this->state['entries'][$id];
        QueueDocument::check($entry['state'] === 'HELD' && isset($entry['partial']['approved_at']), 'queue_transition');
        if ($entry['attempts'] !== $attempts) {
            $entry['attempts'] = $attempts;
            $this->save();
        }
    }

    /** @param array<string,mixed> $file Late evidence is a duplicate, never a replacement. */
    public function duplicate(string $id, array $file): void
    {
        $entry = &$this->state['entries'][$id];
        $attempt = $file['attempt'];
        $previous = $entry['attempts'][$attempt]['evidence'] ?? [];
        QueueDocument::check(
            !$previous || reset($previous)['sha256Checksum'] === $file['sha256Checksum'],
            'queue_artifact_conflict',
        );
        $entry['attempts'][$attempt]['evidence'][$file['id']] = $file;
        if (($entry['evidence']['id'] ?? null) !== $file['id']) {
            $entry['duplicates'][$file['id']] = $entry['result']['result_id'] ?? null;
        }
        $this->save();
    }

    /**
     * Append an observed finding to a terminal receipt without changing the selected attempt or DB facts.
     *
     * @param array<string,mixed> $issue
     * @return array<string,mixed>
     */
    public function finding(string $id, array $issue): array
    {
        $entry = $this->state['entries'][$id] ?? null;
        $stage = $issue['stage'] ?? null;
        $config = json_decode((string)getenv('AUT_QUALITY_APPROVED_RULE_V2'), true);
        QueueDocument::check(
            $entry && !$entry['db_resolution_required']
            && (($stage === 'RECEIPT' && $entry['state'] === 'HELD')
                || ($stage === 'PUBLICATION' && $entry['state'] === 'DONE'
                    && in_array($entry['package_id'], $config['publication_holds'] ?? [], true)))
            && QueueDocument::code($issue['id'] ?? null)
            && isset($entry['request']['plan'][$issue['production_id'] ?? ''])
            && in_array($issue['revision'] ?? null, [1, 2], true)
            && is_string($issue['reason'] ?? null) && trim($issue['reason']) !== ''
            && is_string($issue['at'] ?? null)
            && AutContentPackage::instant($issue['at']) <= new DateTimeImmutable()
            && AutContentPackage::instant($issue['at']) >= AutContentPackage::instant($entry['request']['prepared_at']),
            'batch_major',
        );
        $key = $issue['id'];
        QueueDocument::check(!in_array($key, $entry['work_issue_ids'] ?? [], true), 'batch_major');
        $previous = $entry['findings'][$key] ?? null;
        QueueDocument::check(!$previous || $previous === $issue, 'batch_major');
        if (!$previous) {
            $entry['findings'][$key] = $issue;
            $entry['quality_summary']['detected_major_defects'] = 1
                + ($entry['quality_summary']['detected_major_defects'] ?? 0);
            $phase = $stage === 'RECEIPT' ? 'registration' : 'publication';
            $entry['quality_summary']['residual_major_defects'][$phase] = null;
            $entry['batch_hold'] = true;
            $this->state['entries'][$id] = $entry;
            $this->save();
        }

        return $entry;
    }

    /** @return list<list<mixed>> */
    public function rows(): array
    {
        $rows = [self::HEADER];
        foreach ($this->state['waiting'] as $id => $sequence) {
            $entry = $this->state['entries'][$id] ?? null;
            if (!$entry || !$entry['published']) {
                $rows[] = array_pad([$id], 20, '');
                continue;
            }
            $counts = $entry['counts'] ?? [];
            $result = $entry['result'] ?? [];
            $values = $entry + $entry['request'] + $counts + [
                'unproduced' => $counts ? 50 - $counts['produced'] : '',
                'registered' => $result['counts']['registered'] ?? ($entry['state'] === 'HELD' ? 0 : ''),
                'result_id' => $result['result_id'] ?? '', 'evidence_id' => $entry['evidence']['id'] ?? '',
                'completion_id' => $entry['completion']['id'] ?? '',
            ];
            $values['sheet_pending'] = false;
            $rows[] = array_map(static fn($key) => $values[$key] ?? '', self::HEADER);
        }

        return $rows;
    }

    /** Persist the intended rows before sending. Replay an uncertain write first. */
    public function sync(DriveClient $drive): void
    {
        do {
            $rows = $this->state['outbox'] ?? $this->rows();
            $this->state['outbox'] = $rows;
            $this->save();
            try {
                $drive->syncResults($this->state['sheet'], $rows);
            } catch (DriveFailure $failure) {
                $this->state['sheet_error'] = $failure->category;
                $this->save();
                throw $failure;
            }
            $this->state['sheet'] = $rows;
            unset($this->state['outbox'], $this->state['sheet_error']);
            $this->save();
        } while ($rows !== $this->rows());
    }

    /** UTC journal instant. */
    public static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    }

    /** Atomically persist before an external operation. */
    private function save(): void
    {
        QueueDocument::save($this->file, $this->state, self::LIMIT);
    }
}
