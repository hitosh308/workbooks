<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Poc07\AtomicFile;
use App\Service\Admin\AdminDenied;
use App\Service\Content\AutContentPackage;
use App\Service\Content\AutQualityRule;
use App\Service\Content\AutRegistration;
use App\Service\Content\AutRegistrationRequest;
use App\Service\Content\AutRegistrationResults;
use App\Service\Content\ImportPackage;
use App\Service\Content\Queue\ApprovedProduction;
use App\Service\Content\Queue\ApprovedRegistration;
use App\Service\Content\Queue\BatchEvidence;
use App\Service\Content\Queue\BatchQueue;
use App\Service\Content\Queue\OfficialExampleIndex;
use App\Service\Content\Queue\ProductionSnapshot;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Content\Queue\QueueProfile;
use Cake\Database\Connection;
use Closure;
use DateTimeImmutable;
use Throwable;

/** Profile 3 uses the same two CLI slots, lock, admission, transaction and ledger as the old queue. */
final class BatchCommands
{
    private const RECOVERY = [
        'request' => [
            'request_id' => 'AUT-REQ-011', 'environment' => 'staging', 'certification' => 'NOUKEN-3',
            'exam' => 'text-2024', 'run_id' => 'run-5e1f8482e43d2e73cd043f7d9ba9a4ea',
        ],
        'attempt_id' => '530afe86-3c04-477f-8e19-70aace980b1e',
        'package_id' => 'ea7e2347-49c4-4653-932f-eb19c3e77d41',
        'completion' => [
            'id' => '1pJ-3_7Ag8PiZe-muvDSsY-tWYJDQxfMh',
            'sha256Checksum' => '21abef54ca4e8afadbabca96458c89c2f84b0e2a08d0936b0e8f22360d28dfb7',
        ],
        'evidence' => [
            'id' => '1IU-NHF7R4LWJ0Fx9ecZfN4uJrpb5Ultn',
            'sha256Checksum' => '17bc65d5bc22e5479ac8c79a5109835ee447b663292983eec2343b07f0675ce4',
        ],
        'counts' => ['requested' => 50, 'produced' => 50, 'passed' => 47, 'held' => 1, 'failed' => 2],
        'result_id' => '6',
    ];

    private BatchQueue $queue;
    private DriveClient $drive;
    private Connection $db;
    private BatchFiles $files;

    /**
     * @param \Closure():\App\Service\Drive\DriveClient $client
     * @param \Closure():\Cake\Database\Connection $database
     * @param (\Closure(array<string,mixed>):void)|null $audit
     * @param array<string,mixed>|null $recoveryFixture Pins for the isolated MySQL fixture.
     */
    public function __construct(
        private string $private,
        private string $work,
        private DriveSettings $settings,
        private DriveRun $run,
        private Closure $client,
        private Closure $database,
        private QueueProfile $profile,
        private ?Closure $audit = null,
        private bool $isolatedApprovalPath = false,
        private bool $isolatedRegistration = false,
        private ?array $recoveryFixture = null,
    ) {
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function execute(string $command, array $input, bool $manualIssue = false): array
    {
        $this->settings->resultsSheetUrl();
        $queue = $this->queue = new BatchQueue($this->private, $this->profile, $command === 'queue-initialize');
        if ($command === 'queue-recover-aut-req-011') {
            $target = $this->isolatedRegistration ? $this->recoveryFixture : null;

            return $this->recover($target ?? self::RECOVERY);
        }
        $entry = $queue->active();
        $requested = $command === 'queue-state' && isset($input['request_id'])
            ? $queue->state()['entries'][$input['request_id']] ?? null : $entry;
        $enabled = $this->settings->approvedProductionEnabled();
        $approved = ($entry['request']['format'] ?? null) === ApprovedProduction::FORMAT;
        if ($requested !== null && ($requested['request']['format'] ?? null) === ApprovedProduction::FORMAT) {
            if ($command === 'queue-state') {
                ApprovedProduction::restore($this->private, $this->work, $requested);

                return $requested;
            }
            if (!$enabled) {
                QueueDocument::check(
                    $this->isolatedApprovalPath && $command === 'queue-tick',
                    'approval_path_inactive',
                );
                ApprovedProduction::restore($this->private, $this->work, $requested);
                $this->run->admitQueue();
                $queue->next(($this->client)()->queueRows(), new DateTimeImmutable(), approvedPath: true);

                return $requested;
            }
        }
        if ($command === 'queue-state' && $approved) {
            return $requested ?? throw new DriveFailure('queue_request');
        }
        if (!$approved && (isset($entry['production_ref']) || isset($entry['production_snapshot']))) {
            $this->profile = $this->profile->withProduction(
                isset($entry['production_ref'])
                    ? ProductionSnapshot::restore($this->private, $entry['production_ref'])
                    : $entry['production_snapshot'],
                $this->settings->queueScope(),
            );
            QueueDocument::check($entry['profile'] === $this->profile->digest, 'queue_profile_changed');
            $queue = $this->queue = new BatchQueue($this->private, $this->profile);
        }

        if ($command === 'queue-initialize' || $command === 'queue-state') {
            return isset($input['request_id'])
                ? $queue->state()['entries'][$input['request_id']] ?? throw new DriveFailure('queue_request')
                : ($entry ?? ['state' => 'IDLE']) + ['sheet_error' => $queue->state()['sheet_error'] ?? null];
        }
        if ($command === 'queue-hold') {
            if (isset($input['partial'])) {
                $id = $input['request_id'] ?? '';
                $held = $queue->state()['entries'][$id] ?? null;
                QueueDocument::check(($held['state'] ?? null) === 'HELD' && !isset($held['attempt_id'])
                    && !$held['db_resolution_required'] && !isset($input['finding']), 'queue_transition');
                $files = new BatchFiles($this->work, ($this->client)(), $this->settings->maxBytes());
                $scope = $files->partial($held)['scope'];

                return $queue->partial($id, $held['attempts'], $scope, $input['partial'], $input['reason'] ?? '');
            }
            if (isset($input['finding'])) {
                return $queue->finding($input['request_id'] ?? '', $input['finding']);
            }
            QueueDocument::check($entry !== null && $entry['state'] === 'READY' && $entry['published']
                && ($input['request_id'] ?? null) === $entry['request']['request_id']
                && QueueDocument::code($input['reason'] ?? null), 'queue_transition');
            $this->hold($entry, $input['reason']);

            return $entry;
        }
        QueueDocument::check(in_array($command, ['queue-tick', 'queue-register'], true), 'queue_transition');
        $this->run->admitQueue();
        $this->db = ($this->database)();
        $this->drive = ($this->client)();
        $this->files = new BatchFiles($this->work, $this->drive, $this->settings->maxBytes());
        $queue->legacy();
        $checkpoint = $queue->state()['checkpoint'];
        if ($checkpoint !== null) {
            $saved = AutRegistrationResults::byId($this->db, $checkpoint['result_id']);
            QueueDocument::check(
                ImportPackage::digest($checkpoint) === ImportPackage::digest($saved),
                'queue_generation',
            );
        }
        $this->ledger();
        if (!$entry && isset($queue->state()['outbox'])) {
            $queue->sync($this->drive);
        }
        if (!$entry && $command === 'queue-tick') {
            $entry = $this->prepare($manualIssue);
            $queue = $this->queue;
            $approved = ($entry['request']['format'] ?? null) === ApprovedProduction::FORMAT;
            if ($entry !== null && $approved && !$enabled) {
                return $entry;
            }
        }
        if (!$entry) {
            if ($queue->state()['waiting']) {
                $queue->sync($this->drive);
            }

            return ['state' => 'IDLE'];
        }
        $request = $entry['request'];
        $fixed = $approved ? ApprovedProduction::restore($this->private, $this->work, $entry) : null;
        QueueDocument::check($approved || $entry['profile'] === $this->profile->digest, 'queue_profile_changed');
        if ($approved) {
            $this->requireProfile($request);
        }
        if ($entry['db_resolution_required']) {
            $prior = AutRegistrationResults::previous($this->db, $entry['completion']['sha256Checksum']);
            if ($prior !== null && !$prior['retryable']) {
                foreach (['completion', 'evidence'] as $role) {
                    $this->files->preserve($entry[$role], $request['run_id'], 'batch-' . $role);
                }
                $this->record($entry, $prior);
            }
        }
        if ($approved && $entry['state'] === 'PREPARED') {
            $queue->next($this->drive->queueRows(), new DateTimeImmutable(), approvedPath: true);
            $this->admitPrepared($entry);
        }
        if (!in_array($entry['state'], ['DONE', 'HELD'], true)) {
            $official = $fixed['official'] ?? (new OfficialExampleIndex($this->private, $this->profile))->population();
            QueueDocument::check($request['official_sha256'] === ImportPackage::digest($official), 'official_index');
            if ($entry['published']) {
                $this->publish($entry, $official);
            } else {
                if ($fixed !== null) {
                    $this->publishApprovedInput($request, $fixed['approval'], $fixed['index']);
                }
                $entry['publication'] = $this->publish(['state' => 'READY'] + $entry, $official);
                $entry['state'] = 'READY';
                $entry['published'] = true;
                $queue->put($entry);
            }
            if ($command === 'queue-register') {
                $this->settings->requireQueueRegistration();
                $queue->next($this->drive->queueRows(), new DateTimeImmutable());
                $this->receive($entry, $official, $fixed['production'] ?? null);
            }
        }
        if ($entry['results_pending']) {
            $this->run->admitQueue();
            RegistrationDrive::resend($this->settings, $this->db, $this->drive, $this->work);
            $entry['results_pending'] = false;
            $queue->put($entry);
        }
        $terminal = in_array($entry['state'], ['DONE', 'HELD'], true);
        if ($terminal) {
            if ($approved) {
                $this->run->admitQueue();
                $this->approvedInput()->closePending($this->profile);
            }
            $this->publish($entry, null);
            if ($approved && !$entry['published']) {
                $entry['published'] = true;
                $queue->put($entry);
            }
        }
        try {
            $queue->sync($this->drive);
        } catch (DriveFailure $failure) {
            $entry['sheet_pending'] = true;
            $queue->put($entry);
            throw $failure;
        }
        $entry['sheet_pending'] = false;
        $queue->put($entry);
        if ($terminal) {
            $queue->delivered($entry);
        }

        return $entry;
    }

    /** Check the complete previous Drive ledger against the database. */
    private function ledger(): void
    {
        AutRegistrationResults::requireCompatible(
            $this->db,
            $this->drive,
            $this->profile->environment,
            $this->settings->maxBytes(),
        );
    }

    /**
     * Recover the pinned terminal receipt, then reconcile the existing result destinations.
     *
     * @param array<string,mixed> $target
     * @return array<string,mixed>
     */
    private function recover(array $target): array
    {
        $this->settings->requireQueueRegistration();
        $this->run->admitQueue();
        $this->queue->legacy();
        $id = $target['request']['request_id'];
        $state = $this->queue->state();
        $entry = $state['entries'][$id] ?? [];
        $oldId = $target['result_id'];
        QueueDocument::check(
            $this->settings->environment === 'staging' && $this->queue->active() === null
            && isset($state['waiting'][$id]) && ($entry['published'] ?? false)
            && !$entry['db_resolution_required'] && empty($entry['batch_hold']) && empty($entry['findings'])
            && in_array($entry['state'], ['HELD', 'DONE'], true)
            && ($entry['attempt_id'] ?? null) === $target['attempt_id']
            && ($entry['package_id'] ?? null) === $target['package_id'],
            'recovery_selection',
        );
        foreach (['request', 'completion', 'evidence', 'counts'] as $key) {
            QueueDocument::check(
                ImportPackage::digest(array_intersect_key($entry[$key], $target[$key]))
                    === ImportPackage::digest($target[$key]),
                'recovery_selection',
            );
        }
        $request = $entry['request'];
        $this->requireProfile($request);
        $approved = $request['format'] === ApprovedProduction::FORMAT;
        QueueDocument::check(!$approved || $this->settings->approvedProductionEnabled(), 'approval_path_inactive');

        $this->db = ($this->database)();
        $admission = new QueueRegistrationAdmission($this->settings, $this->isolatedRegistration);
        $admission->verify($this->db);
        $checkpoint = $state['checkpoint'];
        if ($checkpoint !== null) {
            QueueDocument::check(ImportPackage::digest($checkpoint) === ImportPackage::digest(
                AutRegistrationResults::byId($this->db, $checkpoint['result_id']),
            ), 'queue_generation');
        }
        $old = AutRegistrationResults::byId($this->db, $oldId);
        QueueDocument::check(
            ($old['status'] ?? null) === 'HELD' && $old['error'] === 'support_stale'
            && $old['retryable'] === false && $old['counts']['registered'] === 0 && $old['registered'] === [],
            'recovery_result',
        );
        $this->requireResult($entry, $old);
        $latest = AutRegistrationResults::previous($this->db, $entry['completion']['sha256Checksum']);
        $registered = $latest !== null && ($latest['recovered_from_result_id'] ?? null) === $oldId
            && $latest['status'] === 'REGISTERED' ? $latest : null;
        $journalResult = $entry['result'] ?? null;
        $expected = $entry['state'] === 'DONE' ? $registered : $old;
        QueueDocument::check(
            $expected !== null && ImportPackage::digest($journalResult) === ImportPackage::digest($expected)
            && ($registered !== null || ImportPackage::digest($latest) === ImportPackage::digest($old)),
            'recovery_result',
        );

        $this->drive = ($this->client)();
        $this->files = new BatchFiles($this->work, $this->drive, $this->settings->maxBytes());
        $this->ledger();
        if ($registered === null) {
            $fixed = $approved ? ApprovedProduction::restore($this->private, $this->work, $entry) : null;
            if (!$approved) {
                $production = isset($entry['production_ref'])
                    ? ProductionSnapshot::restore($this->private, $entry['production_ref'])
                    : $entry['production_snapshot'] ?? null;
                QueueDocument::check(is_array($production), 'queue_profile_changed');
                $this->profile = $this->profile->withProduction($production, $this->settings->queueScope());
                QueueDocument::check($entry['profile'] === $this->profile->digest, 'queue_profile_changed');
            }
            $official = $fixed['official'] ?? (new OfficialExampleIndex($this->private, $this->profile))->population();
            QueueDocument::check($request['official_sha256'] === ImportPackage::digest($official), 'official_index');
            $support = $this->pinnedSupport($request, $fixed['production'] ?? null);
            $path = $this->files->preserve($entry['completion'], $request['run_id'], 'batch-completion');
            $this->files->preserve($entry['evidence'], $request['run_id'], 'batch-evidence');
            [$proof, $evidence, $completion] = $this->files->select($entry, $support, $official)
                ?? throw new DriveFailure('recovery_selection');
            QueueDocument::check(
                DriveClient::matches($entry['evidence'], $evidence ?? [])
                && DriveClient::matches($entry['completion'], $completion ?? [])
                && $proof->submission['package_id'] === $target['package_id']
                && !$proof->report['batch_hold']
                && ImportPackage::digest($proof->report['counts']) === ImportPackage::digest($target['counts']),
                'recovery_selection',
            );
            $this->register($entry, $proof, $path, $oldId);
        } elseif ($entry['state'] === 'HELD') {
            $this->record($entry, $registered, $oldId);
        }
        if ($entry['results_pending']) {
            $this->run->admitQueue();
            RegistrationDrive::resend($this->settings, $this->db, $this->drive, $this->work);
            $entry['results_pending'] = false;
            $this->queue->put($entry, $oldId);
        }
        if ($entry['sheet_pending']) {
            $this->run->admitQueue();
            $this->queue->sync($this->drive);
            $entry['sheet_pending'] = false;
            $this->queue->put($entry, $oldId);
        }

        return $entry;
    }

    /** @param array<string,mixed> $request */
    private function requireProfile(array $request): void
    {
        QueueDocument::check(
            $request['created_by'] === $this->profile->worker
            && $request['generation'] === $this->profile->generation
            && $request['environment'] === $this->settings->environment
            && $request['completion_folder_id'] === $this->settings->id('pending_folder_id')
            && $request['evidence_folder_id'] === $this->settings->id('evidence_folder_id'),
            'queue_profile_changed',
        );
    }

    /**
     * @param array<string,mixed> $entry
     * @param array<string,mixed>|null $official
     * @return array<string,mixed>
     */
    private function publish(array $entry, ?array $official): array
    {
        $this->run->admitQueue();

        return (new QueuePublication($this->work, $this->drive))->sync([
            'format' => $entry['request']['format'] === ApprovedProduction::FORMAT
                ? ApprovedProduction::QUEUE_FORMAT : 'aut-drive-queue-2',
            'generation' => $this->profile->generation,
            'previous_generation' => $this->queue->state()['previous_generation'],
            'environment' => $this->profile->environment, 'state' => $entry['state'],
            'request' => $entry['request'], 'official_examples' => $official,
        ]);
    }

    /** @return array<string,mixed>|null */
    private function prepare(bool $manualIssue): ?array
    {
        $sheet = $this->drive->queueSnapshot();
        $enabled = $this->settings->approvedProductionEnabled();
        $input = $this->queue->next(
            $sheet['rows'],
            new DateTimeImmutable(),
            $manualIssue,
            approvedPath: $this->isolatedApprovalPath || $enabled,
            preserveLegacyScope: $enabled,
        );
        if ($input === null) {
            return null;
        }
        $source = $this->profile->productionSource();
        $approved = null;
        $official = [];
        if ($this->queue->hasApprovedSelection()) {
            QueueDocument::check($source === 'sheets', 'queue_configuration');
            $approved = ApprovedProduction::select(
                $this->private,
                $input,
                fn() => $this->drive->productionRows($sheet['version']),
            );
        } else {
            $snapshot = $source === 'sheets'
                ? ProductionProfiles::snapshot($this->drive->productionRows($sheet['version']))
                : $this->profile->production();
            $this->profile = $this->profile->withProduction($snapshot, $this->settings->queueScope());
            $this->queue = new BatchQueue($this->private, $this->profile);
            $official = (new OfficialExampleIndex($this->private, $this->profile))->population();
        }
        $projection = $this->files->projection($this->queue, $this->db);
        $update = SupportRefresh::run(
            $this->settings,
            $this->run,
            $this->work,
            fn() => $this->db,
            fn() => $this->drive,
            function (): void {
                $this->run->admitQueue();
            },
            $projection,
        );
        $receipt = SupportReceipts::readIssuance($this->work, $update['snapshot_id']);
        $data = $this->files->support($receipt);
        $acquired = AutContentPackage::instant($receipt['manifest']['acquired_at']);
        QueueDocument::check(
            $projection['rows'] === $data['projection']['rows'] && $data['authoring']['sources']
            && ($projection['incomplete'] ?? []) === ($data['projection']['incomplete'] ?? [])
            && $projection['registered_originals'] === $data['projection']['registered_originals']
            && $acquired->modify('+36 hours') >= new DateTimeImmutable(),
            'support_stale',
        );
        $archive = $this->work . '/support-' . $update['snapshot_id'] . '.zip';
        $raw = file_get_contents($this->work . '/support.zip');
        QueueDocument::check(is_string($raw) && hash('sha256', $raw) === $receipt['zip_sha256'], 'queue_storage');
        if (DriveSettings::exists($archive)) {
            ProductionSnapshot::supportPath($this->work, $receipt);
        } else {
            AtomicFile::replace($archive, $raw);
        }

        if ($approved !== null) {
            QueueDocument::check($this->drive->queueSnapshot() === $sheet, 'queue_request_changed');
            $this->run->admitQueue();

            return $this->queue->stageApproved($input, $receipt, $this->work, $approved, $this->settings);
        }

        return $this->queue->stage($input, $receipt, $data['coverage'], $official, $this->settings);
    }

    /** @param array<string,mixed> $entry */
    private function admitPrepared(array &$entry): void
    {
        try {
            ApprovedProduction::requireActive($this->private, $entry['request']);
        } catch (DriveFailure $failure) {
            if ($failure->category === 'queue_stopped') {
                throw $failure;
            }
            $this->hold($entry, 'approval_inactive');

            return;
        }
        $acquired = AutContentPackage::instant($entry['request']['support']['manifest']['acquired_at']);
        if ($acquired->modify('+36 hours') < new DateTimeImmutable()) {
            $this->hold($entry, 'support_stale');
        }
    }

    /**
     * @param array<string,mixed> $request
     * @param array<string,mixed> $approval
     * @param array<string,mixed> $index
     */
    private function publishApprovedInput(array $request, array $approval, array $index): void
    {
        $this->run->admitQueue();
        $this->approvedInput()->sync($this->profile, $request, $approval, $index);
        ApprovedProduction::requireActive($this->private, $request);
    }

    /** Use the verified Drive connection and shared deployment lock for the input outbox. */
    private function approvedInput(): ApprovedInputPublication
    {
        return new ApprovedInputPublication($this->private, $this->work, $this->drive, $this->settings->maxBytes());
    }

    /**
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $official
     * @param array<string,mixed>|null $production Restored v3 production inputs.
     */
    private function receive(array &$entry, array $official, ?array $production = null): void
    {
        $request = $entry['request'];
        $run = $request['run_id'];
        $support = $production === null ? $this->files->support($request['support'])
            : $this->pinnedSupport($request, $production);
        $observed = $this->files->inventory($run);
        try {
            self::observe($entry, $observed);
        } catch (DriveFailure $failure) {
            $this->hold($entry, $failure->category);

            return;
        }
        $this->queue->put($entry);
        $attempt = null;
        $phase = 'select';
        try {
            $selected = $this->files->select(
                $entry,
                $support,
                $official,
                static function (string $id, string $stage) use (&$attempt, &$phase): void {
                    $attempt = $id;
                    $phase = $stage;
                },
            );
            if ($selected !== null) {
                $phase = 'support_observe';
                SupportReceipts::observe(
                    $this->work,
                    $this->settings,
                    $this->drive,
                    $request['support'],
                    static function (): void {
                    },
                    $selected[0]->supportVersion,
                );
            }
        } catch (Throwable $error) {
            if (
                $error instanceof DriveFailure && ($error->retryable || in_array($error->category, [
                'transport', 'deadline', 'queue_stopped', 'maintenance', 'local_io',
                ], true))
            ) {
                throw $error;
            }
            if (!$error instanceof DriveFailure) {
                $this->auditInvalid($error, $request, $attempt, $phase);
            }
            $this->hold($entry, $error instanceof DriveFailure ? $error->category : 'batch_invalid');

            return;
        } finally {
            $this->queue->put($entry);
        }
        if ($selected !== null) {
            [$proof, $evidence, $completion, $path] = $selected;
            $submission = $proof->submission;
            $attempt = $submission['attempt_id'];
            $entry += [
                'evidence' => $evidence, 'completion' => $completion, 'attempt_id' => $attempt,
                'submitted_at' => $evidence['submitted_at'], 'package_id' => $submission['package_id'],
                'counts' => $proof->report['counts'], 'quality_summary' => $proof->report['quality_summary'],
                'work_issue_ids' => $proof->issueIds, 'batch_hold' => $proof->report['batch_hold'],
            ];
            if ($completion === null) {
                $this->hold($entry, $proof->report['batch_hold'] ? 'batch_major' : 'quality_disposition');

                return;
            }
            $entry['state'] = 'RECEIVED';
            $entry['sheet_pending'] = true;
            $entry['quality_summary']['residual_major_defects']['registration'] = 0;
            $this->queue->put($entry);
            $this->publish($entry, $official);
            $this->register($entry, $proof, $path);

            return;
        }
        $acquired = AutContentPackage::instant($request['support']['manifest']['acquired_at']);
        if ($entry['state'] === 'READY' && $acquired->modify('+36 hours') < new DateTimeImmutable()) {
            $this->hold($entry, $observed ? 'support_stale_submission' : 'support_stale');
        }
    }

    /**
     * @param array<string,mixed> $request
     * @param array<string,mixed>|null $production Restored v3 production inputs.
     * @return array{authoring:array<string,mixed>,coverage:array<string,mixed>,projection:array<string,mixed>}
     */
    private function pinnedSupport(array $request, ?array $production): array
    {
        $receipt = SupportReceipts::readIssuance($this->work, $request['support']['manifest']['snapshot_id']);
        QueueDocument::check(
            ImportPackage::digest($receipt) === ImportPackage::digest($request['support']),
            'support_integrity',
        );
        $support = BatchFiles::readSupport(
            ProductionSnapshot::supportPath($this->work, $receipt),
            $receipt,
            $this->settings->maxBytes(),
        );
        if ($production !== null) {
            $plan = $this->profile->withProduction($production, $this->settings->queueScope())
                ->plan(50, $support['coverage'], $request);
            QueueDocument::check(
                ImportPackage::digest($plan) === ImportPackage::digest($request['plan']),
                'queue_plan_scope',
            );
        }

        return $support;
    }

    /** @param array<string,mixed> $request */
    private function auditInvalid(Throwable $error, array $request, ?string $attempt, string $phase): void
    {
        if ($this->audit === null) {
            return;
        }
        $root = dirname(__DIR__, 3) . '/';
        $location = static fn(string $file, int $line): ?string => str_starts_with($file, $root . 'src/')
            ? substr($file, strlen($root)) . ':' . $line
            : null;
        $condition = null;
        foreach ($error->getTrace() as $frame) {
            if (isset($frame['file'], $frame['line'])) {
                $condition = $location($frame['file'], $frame['line']);
                if ($condition !== null) {
                    break;
                }
            }
        }
        ($this->audit)([
            'request_id' => $request['request_id'], 'run_id' => $request['run_id'], 'attempt_id' => $attempt,
            'phase' => $phase, 'exception_class' => get_class($error),
            'thrown_at' => $location($error->getFile(), $error->getLine()),
            'condition' => $error instanceof AdminDenied ? $error->validationCondition : null,
            'condition_at' => $condition,
        ]);
    }

    /**
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $observed
     */
    public static function observe(array &$entry, array $observed): void
    {
        ksort($observed, SORT_STRING);
        foreach ($entry['attempts'] as $id => $prior) {
            foreach (['completion', 'evidence'] as $role) {
                foreach ($prior[$role] ?? [] as $key => $previous) {
                    QueueDocument::check(
                        DriveClient::matches($previous, $observed[$id][$role][$key] ?? []),
                        'queue_artifact_changed',
                    );
                }
            }
        }
        foreach ($observed as $id => $files) {
            foreach ($files as $list) {
                QueueSubmissions::select(array_values($list));
            }
            $entry['attempts'][$id] = $files + ($entry['attempts'][$id] ?? []);
        }
    }

    /** @param array<string,mixed> $entry */
    private function register(
        array &$entry,
        BatchEvidence $proof,
        string $path,
        ?string $recoverHeldResultId = null,
    ): void {
        $request = $entry['request'];
        $file = $entry['completion'];
        $admission = new QueueRegistrationAdmission($this->settings, $this->isolatedRegistration);
        $admission->verify($this->db);
        $this->ledger();
        $run = $request['run_id'];
        foreach (['completion', 'evidence'] as $role) {
            $original = $entry[$role];
            $current = $entry['attempts'][$entry['attempt_id']][$role][$original['id']];
            QueueDocument::check(DriveClient::matches($original, $current), 'queue_artifact_changed');
            $latest = $this->drive->inspectQueueArtifact($current, $run, 'batch-' . $role, static function (): void {
            });
            $entry['attempts'][$entry['attempt_id']][$role][$original['id']] = $latest;
        }
        $trusted = new AutRegistrationRequest(
            $request['environment'],
            $request['request_id'],
            $request['run_id'],
            $request['certification'],
            $request['exam'],
            50,
            AutQualityRule::BATCH,
            $file['id'],
            $file['version'],
            $file['sha256Checksum'],
            $request['support']['manifest']['snapshot_id'],
            evidenceVerification: $proof,
            approved: $request['format'] === ApprovedProduction::FORMAT
                ? new ApprovedRegistration($this->private, $entry, $recoverHeldResultId) : null,
        );
        if ($recoverHeldResultId === null) {
            $entry['db_resolution_required'] = true;
            $this->queue->put($entry);
        }
        $result = AutRegistration::process(
            $this->db,
            $this->work,
            $path,
            $request['environment'],
            $file,
            static fn() => $trusted,
            $this->run->admitQueue(...),
            $admission,
            $recoverHeldResultId,
        );
        $this->record($entry, $result, $recoverHeldResultId);
    }

    /**
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $result
     */
    private function requireResult(array $entry, array $result): void
    {
        $file = $entry['completion'];
        QueueDocument::check($result['request_id'] === $entry['request']['request_id']
            && $result['run_id'] === $entry['request']['run_id'] && $result['package_id'] === $entry['package_id']
            && $result['environment'] === $this->profile->environment
            && $result['zip_sha256'] === $file['sha256Checksum']
            && $result['drive_file_id'] === $file['id']
            && $result['drive_version'] === $file['version'], 'queue_result');
    }

    /**
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $result
     */
    private function record(array &$entry, array $result, ?string $recoverHeldResultId = null): void
    {
        $this->requireResult($entry, $result);
        foreach ($entry['attempts'] as $id => $attempt) {
            if ($id !== $entry['attempt_id']) {
                foreach ($attempt['evidence'] ?? [] as $duplicate) {
                    $entry['duplicates'][$duplicate['id']] = $result['result_id'];
                }
            }
        }
        $entry['result'] = $result;
        $entry['processed_at'] = $result['processed_at'];
        $entry['error'] = $result['error'];
        $entry['results_pending'] = $entry['sheet_pending'] = true;
        $entry['db_resolution_required'] = $result['retryable'];
        if (!$result['retryable']) {
            $entry['state'] = $result['status'] === 'REGISTERED' ? 'DONE' : 'HELD';
        }
        $this->queue->put($entry, $recoverHeldResultId);
    }

    /** @param array<string,mixed> $entry */
    private function hold(array &$entry, string $reason): void
    {
        QueueDocument::check(!$entry['db_resolution_required'], 'database_unconfirmed');
        $entry['state'] = 'HELD';
        $entry['processed_at'] = BatchQueue::now();
        $entry['error'] = $reason;
        $entry['sheet_pending'] = true;
        $this->queue->put($entry);
    }
}
