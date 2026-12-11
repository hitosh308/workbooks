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
        if ($command === 'queue-register') {
            $this->settings->requireQueueRegistration();
            try {
                return $this->register($queue, $profile, $now);
            } catch (DriveFailure $failure) {
                $entry = $queue->active();
                if ($entry !== null) {
                    $retryable = $failure->retryable || in_array($failure->category, ['busy', 'deadline'], true);
                    $queue->note($entry, $failure->category, $retryable);
                }
                throw $failure;
            }
        }
        if ($command === 'queue-hold' || $command === 'queue-resume') {
            $entry = $queue->entry($this->code($input, 'request_id'));

            return $command === 'queue-hold' ? $queue->hold($entry, $this->code($input, 'reason'), $now)
                : $queue->resume($entry);
        }
        $client = ($this->drive)();
        if ($command === 'queue-claim') {
            $this->requireLedger($queue, ($this->database)(), $client);

            return $queue->claim($client->queueRows(), $this->code($input, 'session'), $now);
        }
        if ($command === 'queue-archived') {
            return $this->archived($queue, $client, $input);
        }

        $entry = $queue->owned($this->code($input, 'session'), $this->code($input, 'run_id'));
        $queue->requireUnchanged($client->queueRows(), $entry);

        return match ($command) {
            'queue-plan' => $this->plan($queue, $entry, $client, $input, $now),
            'queue-reserve' => $queue->reserve($entry, $input, $this->settings),
            'queue-seal' => $queue->sealEvidence($entry, $input['evidence'] ?? [], $this->settings),
            'queue-submit' => $this->submit($queue, $entry, $client, $input, $now),
            'queue-note' => $queue->note($entry, $this->code($input, 'reason'), ($input['retryable'] ?? null) === true),
            default => throw new DriveFailure('queue_command'),
        };
    }

    /**
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function plan(
        ProductionQueue $queue,
        array $entry,
        DriveClient $client,
        array $input,
        DateTimeImmutable $now,
    ): array {
        if (isset($entry['request']['plan'])) {
            QueueDocument::check(
                ($input['snapshot_id'] ?? null) === $entry['request']['support']['snapshot_id'],
                'queue_plan_changed',
            );

            return $entry;
        }
        $snapshot = $input['snapshot_id'] ?? null;
        QueueDocument::check(is_string($snapshot), 'support_receipt');
        $receipt = SupportReceipts::readIssuance($this->work, $snapshot);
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

        $name = 'queue-plan-support.zip';
        $client->inspectFixed('support', fn(StreamInterface $body) => $this->saveBody($name, $body), $file);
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

        return $queue->plan($entry, $receipt, $coverage, $now);
    }

    /**
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function submit(
        ProductionQueue $queue,
        array $entry,
        DriveClient $client,
        array $input,
        DateTimeImmutable $now,
    ): array {
        $run = $entry['request']['run_id'];
        $evidence = $this->record($entry['evidence_seal'] ?? [], $input['evidence_version'] ?? null);
        $completion = $entry['reservation']['completion'] ?? null;
        if ($completion !== null) {
            $completion = $this->record($completion, $input['completion_version'] ?? null);
        }
        if (isset($entry['evidence'])) {
            QueueDocument::check(
                $entry['evidence'] === $evidence && $entry['completion'] === $completion,
                'queue_artifact_changed',
            );

            return $entry;
        }
        $path = $this->preserve($client, $evidence, $run);
        $archive = new QueueEvidenceArchive($path, $this->settings->maxBytes());
        try {
            $report = QueueDocument::decode($archive->member('result.json', 262144));
            QueueDocument::check(ImportPackage::digest($report['counts'] ?? null)
                === ImportPackage::digest($entry['counts'])
                && array_key_exists('zip_sha256', $report)
                && $report['zip_sha256'] === ($completion['sha256Checksum'] ?? null), 'queue_counts');
        } finally {
            $archive->close();
        }
        if ($completion !== null) {
            $client->inspectQueueArtifact($completion, $run, 'completion', static function (): void {
                // DriveClient has read and checked all bytes against the reservation.
            });
        }

        return $queue->submit($entry, $evidence, $completion, $now);
    }

    /** @return array<string,mixed> */
    private function register(ProductionQueue $queue, QueueProfile $profile, DateTimeImmutable $now): array
    {
        $entry = $queue->active();
        $ready = ['REGISTRATION_WAIT', 'RESULT_UNKNOWN', 'RESULT_UNSENT'];
        if ($entry === null || !in_array($entry['state'], $ready, true)) {
            return ['state' => 'IDLE'];
        }
        $db = ($this->database)();
        $admission = new QueueRegistrationAdmission($this->settings);
        $admission->verify($db);
        $client = ($this->drive)();
        $this->requireLedger($queue, $db, $client);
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
        $evidencePath = $this->preserve($client, $entry['evidence'], $runId);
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
                    $queue,
                    &$entry,
                ) {
                    ProductionQueue::matchFile($expected, $file);
                    $request = $provider->verify($entry, $evidencePath, $path);
                    $entry = $queue->beforeRegistration($entry);

                    return $request;
                },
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

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function archived(ProductionQueue $queue, DriveClient $client, array $input): array
    {
        $entry = $queue->entry($this->code($input, 'request_id'));
        QueueDocument::check(in_array($entry['state'], ['REGISTERED', 'PARTIALLY_REGISTERED'], true)
            && $entry['session'] === $this->code($input, 'session'), 'queue_transition');
        $file = $this->record($entry['completion'], $input['version'] ?? null);
        $client->inspectQueueArtifact($file, $entry['request']['run_id'], 'processed', static function (): void {
        });

        return $queue->archive($entry);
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

    /**
     * @param array<string,mixed> $expected
     * @return array{id:string,mimeType:string,size:int,sha256Checksum:string,version:string}
     */
    private function record(array $expected, mixed $version): array
    {
        QueueDocument::check(isset($expected['id'], $expected['size'], $expected['sha256Checksum'])
            && is_string($version) && preg_match('/\A[1-9][0-9]{0,19}\z/', $version) === 1, 'queue_artifact');

        return [
            'id' => $expected['id'], 'mimeType' => DriveSettings::ZIP, 'size' => $expected['size'],
            'sha256Checksum' => $expected['sha256Checksum'], 'version' => $version,
        ];
    }

    /** @param array<string,mixed> $input */
    private function code(array $input, string $key): string
    {
        $value = $input[$key] ?? null;
        QueueDocument::check(is_string($value) && QueueDocument::code($value), 'queue_command');

        return $value;
    }
}
