<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Poc07\AtomicFile;
use App\Service\Content\AutContentPackage;
use App\Service\Content\AutQualityRule;
use App\Service\Content\AutRegistration;
use App\Service\Content\AutRegistrationRequest;
use App\Service\Content\AutRegistrationResults;
use App\Service\Content\ImportPackage;
use App\Service\Content\Queue\BatchEvidence;
use App\Service\Content\Queue\BatchQueue;
use App\Service\Content\Queue\OfficialExampleIndex;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Content\Queue\QueueEvidenceArchive;
use App\Service\Content\Queue\QueueProfile;
use Cake\Database\Connection;
use Closure;
use DateTimeImmutable;
use Throwable;

/** Profile 3 uses the same two CLI slots, lock, admission, transaction and ledger as the old queue. */
final class BatchCommands
{
    private BatchQueue $queue;
    private DriveClient $drive;
    private Connection $db;
    private BatchFiles $files;

    /**
     * @param \Closure():\App\Service\Drive\DriveClient $client
     * @param \Closure():\Cake\Database\Connection $database
     */
    public function __construct(
        private string $private,
        private string $work,
        private DriveSettings $settings,
        private DriveRun $run,
        private Closure $client,
        private Closure $database,
        private QueueProfile $profile,
    ) {
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function execute(string $command, array $input): array
    {
        $this->settings->resultsSheetUrl();
        $queue = $this->queue = new BatchQueue($this->private, $this->profile, $command === 'queue-initialize');
        $entry = $queue->active();
        if ($command === 'queue-initialize' || $command === 'queue-state') {
            return isset($input['request_id'])
                ? $queue->state()['entries'][$input['request_id']] ?? throw new DriveFailure('queue_request')
                : ($entry ?? ['state' => 'IDLE']) + ['sheet_error' => $queue->state()['sheet_error'] ?? null];
        }
        if ($command === 'queue-hold') {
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
        if (!$entry && $command === 'queue-tick') {
            $entry = $this->prepare();
        }
        if (!$entry) {
            if ($queue->state()['waiting']) {
                $queue->sync($this->drive);
            }

            return ['state' => 'IDLE'];
        }
        $request = $entry['request'];
        QueueDocument::check($entry['profile'] === $this->profile->digest, 'queue_profile_changed');
        if ($entry['db_resolution_required']) {
            $prior = AutRegistrationResults::previous($this->db, $entry['completion']['sha256Checksum']);
            if ($prior !== null && !$prior['retryable']) {
                $this->record($entry, $prior);
            }
        }
        if (!in_array($entry['state'], ['DONE', 'HELD'], true)) {
            $official = (new OfficialExampleIndex($this->private, $this->profile))->population();
            QueueDocument::check($request['official_sha256'] === ImportPackage::digest($official), 'official_index');
            if ($entry['published']) {
                $this->publish($entry, $official);
            } else {
                $entry['publication'] = $this->publish(['state' => 'READY'] + $entry, $official);
                $entry['state'] = 'READY';
                $entry['published'] = true;
                $queue->put($entry);
            }
            if ($command === 'queue-register') {
                $this->settings->requireQueueRegistration();
                $queue->next($this->drive->queueRows(), new DateTimeImmutable());
                $this->receive($entry, $official);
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
            $this->publish($entry, null);
        }
        try {
            $queue->sync($this->drive);
        } catch (DriveFailure $failure) {
            $entry['sheet_pending'] = true;
            $queue->put($entry);
            $queue->sheetFailure($failure->category);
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
     * @param array<string,mixed> $entry
     * @param array<string,mixed>|null $official
     * @return array<string,mixed>
     */
    private function publish(array $entry, ?array $official): array
    {
        $this->run->admitQueue();

        return (new QueuePublication($this->work, $this->drive))->sync([
            'format' => 'aut-drive-queue-2', 'generation' => $this->profile->generation,
            'previous_generation' => $this->queue->state()['previous_generation'],
            'environment' => $this->profile->environment, 'state' => $entry['state'],
            'request' => $entry['request'], 'official_examples' => $official,
        ]);
    }

    /** @return array<string,mixed>|null */
    private function prepare(): ?array
    {
        $input = $this->queue->next($this->drive->queueRows(), new DateTimeImmutable());
        if ($input === null) {
            return null;
        }
        $official = (new OfficialExampleIndex($this->private, $this->profile))->population();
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
            && $projection['registered_originals'] === $data['projection']['registered_originals']
            && $acquired->modify('+36 hours') >= new DateTimeImmutable(),
            'support_stale',
        );
        $archive = $this->work . '/support-' . $update['snapshot_id'] . '.zip';
        $raw = file_get_contents($this->work . '/support.zip');
        QueueDocument::check(is_string($raw) && hash('sha256', $raw) === $receipt['zip_sha256'], 'queue_storage');
        AtomicFile::replace($archive, $raw);

        return $this->queue->stage($input, $receipt, $data['coverage'], $official, $this->settings);
    }

    /**
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $official
     */
    private function receive(array &$entry, array $official): void
    {
        $request = $entry['request'];
        $run = $request['run_id'];
        $support = $this->files->support($request['support']);
        $current = $this->files->projection($this->queue, $this->db);
        if (
            $support['projection']['rows'] !== $current['rows']
            || $support['projection']['registered_originals'] !== $current['registered_originals']
        ) {
            $this->hold($entry, 'comparison_changed');

            return;
        }
        $observed = [];
        foreach (['completion', 'evidence'] as $role) {
            foreach ($this->drive->listQueueArtifacts($run, 'batch-' . $role) as $file) {
                QueueDocument::check(isset($file['attempt']), 'queue_submission');
                $observed[$file['attempt']][$role][$file['id']] = $file;
            }
        }
        try {
            self::observe($entry, $observed);
        } catch (DriveFailure $failure) {
            $this->hold($entry, $failure->category);

            return;
        }
        $this->queue->put($entry);
        foreach ($entry['attempts'] as $attempt => $files) {
            if (isset($entry['attempt_id']) && $attempt !== $entry['attempt_id']) {
                continue;
            }
            $evidence = QueueSubmissions::select(
                array_values($files['evidence'] ?? []),
                $entry['evidence']['id'] ?? null,
            );
            if ($evidence === null) {
                $entry['attempts'][$attempt]['error'] = 'evidence_pending';
                $this->queue->put($entry);
                continue;
            }
            $path = $this->files->preserve($evidence, $run, 'batch-evidence');
            $zip = null;
            try {
                $zip = new QueueEvidenceArchive($path, $this->settings->maxBytes());
                $submission = QueueDocument::decode($zip->member('submission.json', 16384));
                QueueDocument::check(($submission['format'] ?? null) === 'aut-drive-submission-2'
                    && ($submission['attempt_id'] ?? null) === $attempt
                    && ($submission['request_sha256'] ?? null) === $request['request_sha256']
                    && ($submission['run_id'] ?? null) === $run
                    && ($submission['generation'] ?? null) === $request['generation']
                    && ($submission['request_id'] ?? null) === $request['request_id']
                    && is_array($submission['slots'] ?? null) && count($submission['slots']) === 50
                    && array_key_exists('completion', $submission)
                    && ($submission['completion'] === null
                        || (is_string($submission['completion']['id'] ?? null)
                            && DriveSettings::validId($submission['completion']['id'])
                            && QueueDocument::digest($submission['completion']['sha256'] ?? null)
                            && is_int($submission['completion']['size'] ?? null))), 'queue_submission');
            } catch (DriveFailure $failure) {
                $zip?->close();
                if (isset($entry['attempt_id'])) {
                    throw $failure;
                }
                $entry['attempts'][$attempt]['error'] = $failure->category;
                $this->queue->put($entry);
                continue;
            }
            try {
                $completion = null;
                $package = null;
                if ($submission['completion'] !== null) {
                    $completion = QueueSubmissions::select(
                        array_values($files['completion'] ?? []),
                        $submission['completion']['id'],
                    );
                    if (!$completion) {
                        $entry['attempts'][$attempt]['error'] = 'completion_pending';
                        $this->queue->put($entry);
                        continue;
                    }
                    $path = $this->files->preserve($completion, $run, 'batch-completion');
                    $package = AutContentPackage::verify(
                        $path,
                        $request['environment'],
                        $request['certification'],
                        $request['exam'],
                        $request['support']['manifest'],
                        rule: AutQualityRule::BATCH,
                    );
                } else {
                    QueueDocument::check(empty($files['completion']), 'batch_completion');
                }
                $proof = BatchEvidence::verify($zip, $request, $support, $official, $package);
                QueueDocument::check(is_string($evidence['submitted_at'] ?? null), 'queue_submission');
                AutContentPackage::instant($evidence['submitted_at']);
            } catch (Throwable $error) {
                if ($error instanceof DriveFailure && $error->retryable) {
                    throw $error;
                }
                $entry['attempts'][$attempt]['error'] = $error instanceof DriveFailure
                    ? $error->category : 'batch_invalid';
                $this->hold($entry, $entry['attempts'][$attempt]['error']);

                return;
            } finally {
                $zip->close();
            }
            unset($entry['attempts'][$attempt]['error']);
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
        if ($entry['state'] === 'READY' && !$observed && $acquired->modify('+36 hours') < new DateTimeImmutable()) {
            $this->hold($entry, 'support_stale');
        }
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
    private function register(array &$entry, BatchEvidence $proof, string $path): void
    {
        $request = $entry['request'];
        $file = $entry['completion'];
        $admission = new QueueRegistrationAdmission($this->settings);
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
        );
        $entry['db_resolution_required'] = true;
        $this->queue->put($entry);
        $result = AutRegistration::process(
            $this->db,
            $this->work,
            $path,
            $request['environment'],
            $file,
            $this->settings->maxBytes(),
            static fn() => $trusted,
            $this->run->admitQueue(...),
            $admission,
        );
        $this->record($entry, $result);
    }

    /**
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $result
     */
    private function record(array &$entry, array $result): void
    {
        $file = $entry['completion'];
        QueueDocument::check($result['request_id'] === $entry['request']['request_id']
            && $result['run_id'] === $entry['request']['run_id'] && $result['package_id'] === $entry['package_id']
            && $result['environment'] === $this->profile->environment
            && $result['zip_sha256'] === $file['sha256Checksum']
            && $result['drive_file_id'] === $file['id']
            && $result['drive_version'] === $file['version'], 'queue_result');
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
        $this->queue->put($entry);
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
