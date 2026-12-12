<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Service\Admin\AdminDenied;
use App\Service\Content\AutRegistrationResults;
use App\Service\Content\ImportPackage;
use App\Service\Content\Queue\OfficialExampleIndex;
use App\Service\Content\Queue\ProductionQueue;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Content\Queue\QueueEvidence;
use App\Service\Content\Queue\QueueEvidenceArchive;
use App\Service\Content\Queue\QueueProfile;
use Cake\Database\Connection;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\StreamInterface;
use ZipArchive;

final readonly class QueueCommands
{
    /**
     * @param \Closure():\App\Service\Drive\DriveClient $drive
     * @param \Closure():\Cake\Database\Connection $database
     */
    public function __construct(
        private string $private,
        private string $work,
        private DriveSettings $settings,
        private DriveRun $run,
        private Closure $drive,
        private Closure $database,
    ) {
    }

    /**
     * All commands run inside DriveRun::exclusive and take JSON input only on stdin.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function execute(string $command, array $input): array
    {
        $this->settings->requireQueue();
        $profile = QueueProfile::load($this->private, $this->settings);
        $stopped = DriveSettings::exists($this->private . '/aut-queue.stop');
        if ($command === 'queue-official') {
            return (new OfficialExampleIndex($this->private, $profile))->population();
        }
        if (in_array($command, ['queue-hold', 'queue-resume', 'queue-initialize'], true)) {
            QueueDocument::check($stopped, 'queue_stop_required');
        } elseif ($command !== 'queue-state') {
            QueueDocument::check(!$stopped, 'queue_stopped');
        }
        if ($profile->batch) {
            return (new BatchCommands(
                $this->private,
                $this->work,
                $this->settings,
                $this->run,
                $this->drive,
                $this->database,
                $profile,
            ))->execute($command, $input);
        }
        $queue = new ProductionQueue(
            $this->private . '/aut-queue-state.json',
            $profile,
            initialize: $command === 'queue-initialize',
        );
        $now = new DateTimeImmutable();
        if ($command === 'queue-initialize') {
            return ['state' => 'IDLE'];
        }
        if ($command === 'queue-state') {
            return isset($input['request_id']) ? $queue->entry($this->code($input, 'request_id'))
                : ($queue->active() ?? ['state' => 'IDLE']);
        }
        if ($command === 'queue-hold' || $command === 'queue-resume') {
            $entry = $queue->entry($this->code($input, 'request_id'));

            return $command === 'queue-hold' ? $queue->hold($entry, $this->code($input, 'reason'), $now)
                : $queue->resume($entry);
        }
        QueueDocument::check(in_array($command, ['queue-tick', 'queue-register'], true), 'queue_command');
        if ($command === 'queue-register') {
            $this->settings->requireQueueRegistration();
        }
        $db = ($this->database)();
        $client = ($this->drive)();
        $this->requireLedger($queue, $db, $client);
        $publication = new QueuePublication($this->work, $client);
        $projection = fn(): array => $queue->projection() + [
            'official_examples' => $queue->active() !== null && isset($queue->active()['request']['plan'])
                ? (new OfficialExampleIndex($this->private, $profile))->population() : null,
        ];
        $this->run->admitQueue();
        $published = $publication->sync($projection());
        try {
            $result = $command === 'queue-register'
                ? $this->register($queue, $profile, $now, $db, $client)
                : $this->tick($queue, $profile, $client, $now, $published);
        } catch (DriveFailure $failure) {
            $entry = $queue->active();
            if ($entry !== null) {
                $retryable = $failure->retryable || in_array($failure->category, ['busy', 'deadline'], true);
                $queue->note($entry, $failure->category, $retryable);
            }
            throw $failure;
        }
        $this->run->admitQueue();
        $publication->sync($projection());

        return $result;
    }

    /**
     * @param array{number:int,sha256:string} $published
     * @return array<string,mixed>
     */
    private function tick(
        ProductionQueue $queue,
        QueueProfile $profile,
        DriveClient $client,
        DateTimeImmutable $now,
        array $published,
    ): array {
        $this->confirmArchives($queue, $client);
        $entry = $queue->active();
        if ($entry === null) {
            if ($queue->dispatchSpent($now)) {
                return ['state' => 'IDLE'];
            }
            // Check today's support before spending the day's single dispatch slot.
            [$receipt, $coverage] = $this->support($client, $now);
            $entry = $queue->claim($client->queueRows(), 'server', $now);
            if ($entry['state'] === 'IDLE') {
                return $entry;
            }

            return $queue->plan($entry, $receipt, $coverage, $now);
        }
        if (!in_array($entry['state'], ['PRODUCING', 'EXECUTION_ERROR'], true)) {
            return $entry;
        }
        $queue->requireUnchanged($client->queueRows(), $entry);
        if (!isset($entry['request']['plan'])) {
            [$receipt, $coverage] = $this->support($client, $now);

            return $queue->plan($entry, $receipt, $coverage, $now);
        }
        $run = $entry['request']['run_id'];
        if (!isset($entry['grant'])) {
            $claims = $client->listQueueArtifacts($run, 'claim');
            usort($claims, static fn(array $left, array $right): int => strcmp($left['id'], $right['id']));
            foreach ($claims as $file) {
                $raw = $this->readJson($client, $file, $run, 'claim', 16384);
                $claim = QueueDocument::decode($raw);
                $execution = $claim['execution'] ?? null;
                if (
                    ($claim['format'] ?? null) === 'aut-drive-claim-1'
                    && ($claim['environment'] ?? null) === $profile->environment
                    && ($claim['generation'] ?? null) === $profile->generation
                    && ($claim['run_id'] ?? null) === $run
                    && ($claim['package_id'] ?? null) === $entry['request']['package_id']
                    && ($claim['number'] ?? null) === $published['number']
                    && ($claim['queue_sha256'] ?? null) === $published['sha256']
                    && is_string($execution) && preg_match('/\Awork-[a-f0-9]{32}\z/', $execution) === 1
                ) {
                    return $queue->grant($entry, $execution, ['file' => $file] + $published);
                }
            }

            return $entry;
        }

        return $this->submit($queue, $profile, $entry, $client, $now);
    }

    /** @return array{array<string,mixed>,array<string,mixed>} */
    private function support(DriveClient $client, DateTimeImmutable $now): array
    {
        $local = SupportArchive::verify(
            $this->work . '/support.zip',
            $this->settings->environment,
            $this->settings->maxBytes(),
        );
        $receipt = SupportReceipts::readIssuance($this->work, $local['snapshot_id']);
        $jst = new DateTimeZone('Asia/Tokyo');
        $issued = new DateTimeImmutable($receipt['manifest']['generated_at']);
        QueueDocument::check(
            $issued->setTimezone($jst)->format('Y-m-d') === $now->setTimezone($jst)->format('Y-m-d'),
            'support_not_refreshed',
        );
        $file = $client->metadata($this->settings->id('support_file_id'));
        ProductionQueue::matchFile([
            'id' => $receipt['drive_file_id'], 'sha256Checksum' => $receipt['zip_sha256'],
            'size' => $receipt['zip_size'], 'version' => $receipt['drive_version'],
        ], $file);
        QueueDocument::check(
            $receipt['drive_parent_id'] === $this->settings->id('support_folder_id'),
            'support_integrity',
        );

        foreach (glob($this->work . '/support-observation-' . $local['snapshot_id'] . '-*.json') ?: [] as $path) {
            $prior = QueueDocument::read($path);
            ProductionQueue::matchFile($prior['after'], $file);
        }
        $name = 'queue-plan-support.zip';
        $observed = $client->inspectFixed('support', fn(StreamInterface $body) => $this->saveBody($name, $body), $file);
        // Preserve issuance values; record this later, byte-verified observation separately.
        $audit = $this->work . '/support-observation-' . $local['snapshot_id'] . '-'
            . $observed['version'] . '.json';
        if (!DriveSettings::exists($audit)) {
            QueueDocument::save($audit, ['issuance' => $receipt, 'before' => $file, 'after' => $observed]);
        }
        $path = $this->work . '/in-' . $name;
        $limit = $this->settings->maxBytes();
        QueueDocument::check(SupportArchive::verify($path, $this->settings->environment, $limit)
            === $receipt['manifest'], 'support_integrity');
        $zip = new ZipArchive();
        QueueDocument::check($zip->open($path, ZipArchive::RDONLY) === true, 'support_integrity');
        try {
            $bytes = $zip->getFromName(SupportArchive::COVERAGE);
            QueueDocument::check(is_string($bytes), 'support_integrity');
            $coverage = QueueDocument::decode($bytes);
        } finally {
            $zip->close();
        }

        return [$receipt, $coverage];
    }

    /**
     * @param array<string,mixed> $entry
     * @return array<string,mixed>
     */
    private function submit(
        ProductionQueue $queue,
        QueueProfile $profile,
        array $entry,
        DriveClient $client,
        DateTimeImmutable $now,
    ): array {
        $run = $entry['request']['run_id'];
        $evidenceFiles = $client->listQueueArtifacts($run, 'evidence');
        $evidence = QueueSubmissions::select($evidenceFiles);
        $completions = $client->listQueueArtifacts($run, 'completion');
        QueueSubmissions::select($completions);
        $entry = $queue->receive($entry, 'completion', $completions);
        $entry = $queue->receive($entry, 'evidence', $evidenceFiles);
        if ($evidence === null) {
            return $entry;
        }
        $path = $this->preserve($client, $evidence, $run);
        $archive = new QueueEvidenceArchive($path, $this->settings->maxBytes());
        try {
            $report = QueueDocument::decode($archive->member('result.json', 262144));
            $submission = QueueDocument::decode($archive->member('submission.json', 16384));
            $hold = $archive->has('queue-hold.json')
                ? QueueDocument::decode($archive->member('queue-hold.json', 262144))
                : [];
        } finally {
            $archive->close();
        }
        QueueDocument::check(
            ($submission['format'] ?? null) === 'aut-drive-submission-1'
            && ($submission['environment'] ?? null) === $profile->environment
            && ($submission['generation'] ?? null) === $profile->generation
            && ($submission['run_id'] ?? null) === $run
            && ($submission['package_id'] ?? null) === $entry['request']['package_id']
            && ($submission['execution'] ?? null) === $entry['session']
            && ($submission['claim_sha256'] ?? null) === $entry['grant']['file']['sha256Checksum']
            && ($submission['request_sha256'] ?? null) === ImportPackage::digest($entry['request'])
            && is_array($report['counts'] ?? null) && array_key_exists('zip_sha256', $report)
            && array_key_exists('completion_id', $submission),
            'queue_submission',
        );
        $completion = null;
        $observation = null;
        if ($report['zip_sha256'] !== null) {
            QueueDocument::check(
                is_string($submission['completion_id']) && QueueDocument::digest($report['zip_sha256']),
                'queue_submission',
            );
            $completion = QueueSubmissions::select($completions, $submission['completion_id']);
            if ($completion === null) {
                return $entry;
            }
            QueueDocument::check($completion['sha256Checksum'] === $report['zip_sha256'], 'queue_artifact_conflict');
            if ($profile->method !== QueueProfile::WORK_PROCESS) {
                $observations = $client->listQueueArtifacts($run, 'observation', $profile->observerEmail);
                $observation = QueueSubmissions::select($observations);
                $entry = $queue->receive($entry, 'observation', $observations);
                if ($observation === null) {
                    return $queue->note($entry, 'observation_pending', true);
                }
            }
            $client->inspectQueueArtifact($completion, $run, 'completion', static function (): void {
            });
        } else {
            QueueDocument::check(
                $completions === [] && empty($entry['received']['completion']) && $submission['completion_id'] === null,
                'queue_artifact_conflict',
            );
        }

        $reason = $hold['reason'] ?? 'quality_disposition';
        QueueDocument::check(QueueDocument::code($reason), 'queue_submission');

        return $queue->submit($entry, $evidence, $completion, $report['counts'], $observation, $now, $reason);
    }

    /** @return array<string,mixed> */
    private function register(
        ProductionQueue $queue,
        QueueProfile $profile,
        DateTimeImmutable $now,
        Connection $db,
        DriveClient $client,
    ): array {
        $entry = $queue->active();
        $ready = ['REGISTRATION_WAIT', 'RESULT_UNKNOWN', 'RESULT_UNSENT'];
        if ($entry === null || !in_array($entry['state'], $ready, true)) {
            return ['state' => 'IDLE'];
        }
        $admission = new QueueRegistrationAdmission($this->settings);
        $admission->verify($db);
        $expected = $entry['completion'];
        $prior = AutRegistrationResults::previous($db, $expected['sha256Checksum']);
        if (isset($entry['result'])) {
            $saved = AutRegistrationResults::byId($db, $entry['result']['result_id']);
            QueueDocument::check(
                $prior !== null && $saved !== null
                    && ImportPackage::digest($saved) === ImportPackage::digest($entry['result']),
                'queue_generation',
            );
        }
        if ($entry['state'] !== 'REGISTRATION_WAIT' && $prior !== null && !$prior['retryable']) {
            $entry = $queue->result($entry, $prior, false, $now);
            $this->run->admitQueue();
            RegistrationDrive::resend($this->settings, $db, $client, $this->work);

            return $queue->result($entry, $prior, true, $now);
        }
        QueueDocument::check($entry['state'] !== 'REGISTRATION_WAIT' || $prior === null, 'queue_result');
        $queue->requireUnchanged($client->queueRows(), $entry);
        $runId = $entry['request']['run_id'];
        $workProcess = $profile->method === QueueProfile::WORK_PROCESS;
        $roles = $workProcess ? ['completion', 'evidence'] : ['completion', 'evidence', 'observation'];
        $completionFile = null;
        $observedFile = null;
        $evidenceFile = null;
        foreach ($roles as $role) {
            $principal = $role === 'observation' ? $profile->observerEmail : null;
            $current = QueueSubmissions::select(
                $client->listQueueArtifacts($runId, $role, $principal),
                $entry[$role]['id'],
            );
            QueueDocument::check(
                $current !== null && DriveClient::matches($entry[$role], $current),
                'queue_artifact_changed',
            );
            if ($role === 'completion') {
                $completionFile = $current;
            }
            if ($role === 'evidence') {
                $evidenceFile = $current;
            }
            if ($role === 'observation') {
                $observedFile = $current;
            }
        }
        $evidencePath = $this->preserve($client, $evidenceFile, $runId);
        $observation = null;
        if (!$workProcess) {
            QueueDocument::check($observedFile !== null, 'queue_submission');
            $observation = $this->readJson(
                $client,
                $observedFile,
                $runId,
                'observation',
                4194304,
                $profile->observerEmail,
            );
        }
        $provider = new QueueEvidence(
            $this->private,
            $this->work,
            $profile,
            $this->settings->maxBytes(),
            $this->settings->id('pending_folder_id'),
            $this->settings->id('support_folder_id'),
            $this->settings->id('support_file_id'),
        );
        try {
            $result = RegistrationDrive::register(
                $this->settings,
                $this->run,
                $this->work,
                $expected['id'],
                static fn() => $db,
                static fn() => $client,
                null,
                static function (array $result) use ($queue, &$entry, $now): void {
                    $entry = $queue->result($entry, $result, false, $now);
                },
                $admission,
                $expected,
                static function (
                    array $file,
                    string $path,
                ) use (
                    $expected,
                    $provider,
                    $evidencePath,
                    $observation,
                    $queue,
                    &$entry,
                ) {
                    ProductionQueue::matchFile($expected, $file);
                    $request = $provider->verify($entry, $evidencePath, $path, $observation);
                    $entry = $queue->beforeRegistration($entry);

                    return $request;
                },
                current: $completionFile,
                queueRun: $runId,
            );
        } catch (AdminDenied) {
            throw new DriveFailure('external_evidence');
        }

        return $queue->result($entry, $result['registration'], true, $now);
    }

    /** Check the private checkpoint and the independently read Drive ledger before work. */
    private function requireLedger(ProductionQueue $queue, Connection $db, DriveClient $client): void
    {
        $checkpoint = $queue->checkpoint();
        if ($checkpoint !== null) {
            $saved = AutRegistrationResults::byId($db, $checkpoint['result_id']);
            QueueDocument::check(
                $saved !== null && ImportPackage::digest($saved) === ImportPackage::digest($checkpoint),
                'queue_generation',
            );
        }
        AutRegistrationResults::requireCompatible(
            $db,
            $client,
            $this->settings->environment,
            $this->settings->maxBytes(),
        );
    }

    /** Confirm the move only after independently reading the known ID in the processed folder. */
    private function confirmArchives(ProductionQueue $queue, DriveClient $client): void
    {
        foreach ($queue->pendingArchives() as $entry) {
            $run = $entry['request']['run_id'];
            $expected = $entry['completion'];
            try {
                $moved = QueueSubmissions::select($client->listQueueArtifacts($run, 'processed'), $expected['id']);
                if ($moved === null) {
                    continue;
                }
                ProductionQueue::matchFile(array_diff_key($expected, ['version' => true]), $moved);
                QueueDocument::check(
                    QueuePublication::newer($moved['version'], $expected['version']),
                    'queue_artifact_changed',
                );
                $client->inspectQueueArtifact($moved, $run, 'processed', static function (): void {
                });
                $queue->archive($entry);
            } catch (DriveFailure $failure) {
                $queue->archiveFailed($entry, $failure->category);
            }
        }
    }

    /** @param array{id:string,mimeType:string,size:int,sha256Checksum:string,version:string} $file */
    private function readJson(
        DriveClient $client,
        array $file,
        string $run,
        string $role,
        int $limit,
        ?string $principal = null,
    ): string {
        QueueDocument::check($file['size'] <= $limit, 'queue_capacity');
        $raw = '';
        $client->inspectQueueArtifact($file, $run, $role, static function (StreamInterface $body) use (&$raw): void {
            $raw = (string)$body;
        }, $principal);

        return $raw;
    }

    /** @param array{id:string,mimeType:string,size:int,sha256Checksum:string,version:string} $expected */
    private function preserve(DriveClient $client, array $expected, string $run): string
    {
        $name = $run . '-evidence.zip';
        $client->inspectQueueArtifact(
            $expected,
            $run,
            'evidence',
            fn(StreamInterface $body) => $this->saveBody($name, $body),
        );

        return $this->work . '/in-' . $name;
    }

    /** Retain verified media in the existing private work area. */
    private function saveBody(string $name, StreamInterface $body): void
    {
        $source = $body->detach();
        if (!is_resource($source)) {
            throw new DriveFailure('local_io');
        }
        try {
            (new DriveFiles($this->work))->publish($name, $source);
        } finally {
            fclose($source);
        }
    }

    /** @param array<string,mixed> $input */
    private function code(array $input, string $key): string
    {
        $value = $input[$key] ?? null;
        QueueDocument::check(is_string($value) && QueueDocument::code($value), 'queue_command');

        return $value;
    }
}
