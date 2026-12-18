<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Service\Admin\AutProduction;
use App\Service\Content\Queue\Aut017Plan;
use App\Service\Content\Queue\BatchQueue;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Content\Queue\QueueProfile;
use Cake\Database\Connection;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\StreamInterface;

// Classify private filesystem errors without printing paths.
// phpcs:disable Generic.PHP.NoSilencedErrors
/** @phpstan-import-type DriveRecord from \App\Service\Drive\DriveClient */
final class Aut017Publication
{
    private readonly Aut017Jobs $jobs;
    private readonly Aut017Package $packages;
    private readonly AutProduction $production;
    private readonly string $work;
    private readonly string $date;

    /**
     * @param \Closure():\App\Service\Drive\DriveClient $drive Lazily start the Drive HTTP budget.
     * @param (\Closure():\DateTimeImmutable)|null $clock Clock override for isolated tests.
     */
    public function __construct(
        private readonly string $private,
        private readonly DriveSettings $settings,
        private readonly DriveRun $run,
        private readonly Connection $db,
        private readonly Closure $drive,
        private readonly ?Closure $clock = null,
    ) {
        $this->work = $private . '/drive-work';
        $this->jobs = new Aut017Jobs($db);
        $this->packages = new Aut017Package($this->work, $settings->maxBytes());
        $this->production = new AutProduction($db);
        $this->date = $this->today();
    }

    /**
     * Run under DriveRun::exclusive.
     *
     * @return array<string,mixed>
     */
    public function publish(): array
    {
        $this->settings->requireAut017();
        QueueDocument::check(!$this->db->inTransaction(), 'aut017_transaction');
        $selection = $this->db->transactional(function (): array {
            $system = $this->jobs->system();
            $blockedDate = $this->production->priorIssuingDay($this->date);
            if ($blockedDate !== null) {
                return ['blocked_date' => $blockedDate];
            }
            $rows = $this->jobs->day($this->date);
            $fixed = [];
            foreach ($rows as $row) {
                $conditions = Aut017Jobs::conditions($row);
                if (($conditions['format'] ?? null) === Aut017Package::DAY) {
                    QueueDocument::check($conditions['environment'] === $this->settings->environment, 'environment');
                    $fixed[(int)$row['id']] = $conditions + ['job_status' => $row['status']];
                }
            }
            if ($fixed !== []) {
                uasort($fixed, static fn(array $a, array $b): int => $a['entry']['order'] <=> $b['entry']['order']);

                return ['fixed' => $fixed, 'enabled' => (bool)$system['enabled']];
            }

            return $this->jobs->candidates($rows, $system);
        });
        if (isset($selection['blocked_date'])) {
            return $this->blocked($selection['blocked_date']);
        }
        if (isset($selection['fixed'])) {
            $fixed = $selection['fixed'];
            if (!in_array('ISSUING', array_column($fixed, 'job_status'), true)) {
                return $this->result('ALREADY_ISSUED', count($fixed));
            }
            if (!$selection['enabled']) {
                return $this->result('STOPPED');
            }

            return $this->deliver($fixed, ($this->drive)());
        }
        if ($selection['eligible'] === []) {
            return $this->result($selection['rejected'] === 0 ? 'IDLE' : 'BLOCKED', rejected: $selection['rejected']);
        }

        $directory = $this->work . '/.aut017-build-' . bin2hex(random_bytes(16));
        QueueDocument::check(@mkdir($directory, 0700), 'local_io');
        try {
            $client = ($this->drive)();
            $input = $this->prepare($directory, $client);
            $ready = $this->db->transactional(fn(): array => $this->freeze($directory, $input));
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($directory);
        }
        if (isset($ready['blocked_date'])) {
            return $this->blocked($ready['blocked_date']);
        }
        if ($ready['fixed'] === []) {
            return $this->result('BLOCKED', rejected: $ready['rejected']);
        }

        return $this->deliver($ready['fixed'], $client, $ready['rejected']);
    }

    /** @return array<string,mixed> */
    private function prepare(string $directory, DriveClient $client): array
    {
        $legacy = $batch = null;
        if (DriveSettings::exists($this->private . '/aut-batch-state.json')) {
            $batch = new BatchQueue($this->private, QueueProfile::load($this->private, $this->settings));
        } elseif (DriveSettings::exists($this->private . '/aut-queue-state.json')) {
            $journal = QueueDocument::read($this->private . '/aut-queue-state.json', 8388608);
            QueueDocument::check(
                ($journal['format'] ?? null) === 'aut-production-queue-1'
                    && ($journal['environment'] ?? null) === $this->settings->environment
                    && ($journal['active'] ?? null) === null && is_array($journal['entries'] ?? null),
                'comparison_missing',
            );
            $legacy = $journal['entries'];
        }
        $comparison = (new BatchFiles($this->work, $client, $this->settings->maxBytes()))
            ->projection($batch, $this->db, $legacy, observe: false);
        $comparison = (new Aut017History($this->work))->append(
            $this->db,
            $comparison,
            $this->date,
            $this->settings->environment,
        );
        $planning = [];
        SupportArchive::create(
            $this->db,
            $directory,
            $this->settings->environment,
            $this->settings->maxBytes(),
            $comparison,
            static function (string $coverage, array $sources) use (&$planning): void {
                $planning = ['coverage' => QueueDocument::decode($coverage), 'sources' => $sources];
            },
        );
        $support = $this->packages->record($directory . '/' . Aut017Package::SUPPORT);
        $queue = $client->inspectFixed('aut017-queue', function (StreamInterface $body): void {
            if ($body->getSize() === 0) {
                return;
            }
            $current = QueueDocument::decode((string)$body);
            QueueDocument::check(($current['format'] ?? null) === Aut017Package::QUEUE
                && ($current['environment'] ?? null) === $this->settings->environment
                && is_string($current['production_date'] ?? null)
                && $current['production_date'] < $this->date, 'aut017_queue_conflict');
        });
        $zip = $client->inspectFixed('aut017-requests', static function (): void {
        });

        return $planning + [
            'zip_base' => $zip, 'queue_base' => $queue, 'support' => [
                'path' => Aut017Package::SUPPORT, 'size' => $support['size'], 'sha256' => $support['sha256Checksum'],
            ],
        ];
    }

    /**
     * Fix every eligible edition and the day archive in one DB commit.
     *
     * @param array<string,mixed> $input Verified support and Drive bases.
     * @return array{fixed:array<int,array<string,mixed>>,rejected:int,blocked_date?:string}
     */
    private function freeze(string $directory, array $input): array
    {
        $this->run->admit();
        $system = $this->jobs->system();
        QueueDocument::check($this->today() === $this->date, 'aut017_date');
        $blockedDate = $this->production->priorIssuingDay($this->date);
        if ($blockedDate !== null) {
            return ['fixed' => [], 'rejected' => 0, 'blocked_date' => $blockedDate];
        }
        $rows = $this->jobs->day($this->date);
        foreach ($rows as $row) {
            QueueDocument::check((Aut017Jobs::conditions($row)['format'] ?? null) !== Aut017Package::DAY, 'busy');
        }
        $selection = $this->jobs->candidates($rows, $system);
        $rejected = $selection['rejected'];
        $context = $this->context();
        $entries = $fixed = [];
        foreach ($selection['eligible'] as $row) {
            $settings = $row['verified_settings'];
            try {
                $counts = Aut017Plan::coverage(
                    $settings,
                    $row['cert_code'],
                    $row['exam_code'],
                    $input['coverage'],
                    $input['sources'],
                );
            } catch (DriveFailure $failure) {
                $this->jobs->reject((int)$row['id'], $failure->category);
                $rejected++;
                continue;
            }
            $entry = [
                'order' => count($entries) + 1, 'request_uuid' => $row['request_uuid'],
                'certification' => $row['cert_code'], 'exam' => $row['exam_code'],
                'question_count' => (int)$row['question_count'],
                'profile_revision' => (int)$row['active_revision_no'], 'profile_sha256' => $row['settings_hash'],
                'quality_rule' => $system['quality_rule_version'], 'skill_sha' => $system['skill_version'],
                'submission' => ['folder_id' => $this->settings->id('pending_folder_id')],
            ];
            $plan = Aut017Plan::generate($entry['question_count'], $settings, $counts);
            try {
                $entry['request'] = $this->packages->request(
                    $directory,
                    $entry + $context,
                    $settings,
                    $plan,
                    $input['support'],
                );
            } catch (DriveFailure $failure) {
                if ($failure->category !== 'capacity') {
                    throw $failure;
                }
                $this->jobs->reject((int)$row['id'], 'aut017_request_capacity');
                $rejected++;
                continue;
            }
            $entries[] = $entry;
            $fixed[(int)$row['id']] = [
                'format' => Aut017Package::DAY, 'entry' => $entry, 'revision_id' => (int)$row['revision_id'],
            ] + $context;
        }
        if ($fixed === []) {
            return compact('fixed', 'rejected');
        }

        $archive = $this->packages->day($directory, $context, $input['support'], $entries);
        $publication = [
            'zip_original' => $archive, 'zip_base' => $input['zip_base'], 'queue_base' => $input['queue_base'],
            'support' => $input['support'], 'frozen_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        foreach ($fixed as $id => &$conditions) {
            $conditions['day_sha256'] = $archive['sha256Checksum'];
            if ($id === array_key_first($fixed)) {
                $conditions['publication'] = $publication;
            }
            $this->jobs->save($id, $conditions, [
                'status' => 'ISSUING', 'issued_revision_id' => $conditions['revision_id'],
            ]);
        }
        unset($conditions);

        return compact('fixed', 'rejected');
    }

    /**
     * Reconcile each transfer against the exact already durable original before attempting a PATCH.
     *
     * @param array<int,array<string,mixed>> $fixed Locked issue projection from DB.
     * @return array<string,mixed>
     */
    private function deliver(array $fixed, DriveClient $client, int $rejected = 0): array
    {
        $leader = array_key_first($fixed) ?? throw new DriveFailure('aut017_original');
        $issue = $fixed[$leader];
        unset($issue['job_status']);
        $publication = $issue['publication'] ?? [];
        $zip = Aut017Package::descriptor($publication['zip_original'] ?? null);
        foreach ($fixed as $id => $row) {
            QueueDocument::check(($row['job_status'] ?? 'ISSUING') === 'ISSUING'
                && $row['day_sha256'] === $zip['sha256Checksum']
                && ($id === $leader || !isset($row['publication'])), 'aut017_original');
        }
        $verify = static function (): void {
        };
        try {
            $this->guard();
            $this->packages->requireOriginal($zip, 'zip');
            if (!isset($publication['queue_original'])) {
                $file = $this->send(
                    $client,
                    'aut017-requests',
                    $zip,
                    $publication['zip_base'],
                    'zip',
                    $this->guard(...),
                );
                $entries = array_values(array_column($fixed, 'entry'));
                $publication['zip_file'] = $file;
                $publication['queue_original'] = $this->packages->retainQueue([
                    'format' => Aut017Package::QUEUE, 'support' => $publication['support'],
                    'requests' => $entries, 'day_zip' => [
                        'file_id' => $file['id'], 'version' => $file['version'],
                        'size' => $file['size'], 'sha256' => $file['sha256Checksum'],
                    ],
                ] + $this->context());
                $issue['publication'] = $publication;
                $this->db->transactional(function () use ($leader, $issue): void {
                    $this->jobs->system();
                    $this->jobs->save($leader, $issue);
                });
            }
            $file = $publication['zip_file'];
            $checkZip = function () use ($client, $file, $verify): void {
                $observed = $client->inspectFixed('aut017-requests', $verify, $file);
                QueueDocument::check($observed['version'] === $file['version'], 'changed');
            };
            $checkZip();
            $queue = $this->send(
                $client,
                'aut017-queue',
                Aut017Package::descriptor($publication['queue_original']),
                $publication['queue_base'],
                'json',
                function () use ($checkZip): void {
                    $checkZip();
                    $this->guard();
                },
            );
            $checkZip();
        } catch (DriveFailure $failure) {
            $this->db->transactional(function () use ($leader, $issue, $failure): void {
                $this->jobs->system();
                $issue['delivery_error'] = $failure->category;
                $this->jobs->save($leader, $issue);
            });
            throw $failure;
        }
        $this->db->transactional(function () use ($fixed, $leader, $issue, $queue): void {
            $this->jobs->system();
            foreach ($fixed as $id => $conditions) {
                $conditions = $id === $leader ? $issue : $conditions;
                unset($conditions['job_status'], $conditions['delivery_error']);
                $conditions['queue_file'] = $queue;
                $conditions['confirmed_at'] = gmdate('Y-m-d\TH:i:s\Z');
                $this->jobs->save($id, $conditions, ['status' => 'ISSUED']);
            }
        });

        return $this->result('ISSUED', count($fixed), $rejected);
    }

    /**
     * @param array{size:int,sha256Checksum:string} $original Exact local payload.
     * @param DriveRecord $base Verified remote file before this issue.
     * @param \Closure():void $beforeWrite Last check before PATCH.
     * @return DriveRecord
     */
    private function send(
        DriveClient $client,
        string $role,
        array $original,
        array $base,
        string $extension,
        Closure $beforeWrite,
    ): array {
        $name = $this->packages->requireOriginal($original, $extension);
        $current = $client->inspectFixed($role, static function (): void {
        });
        QueueDocument::check($current['id'] === $base['id'] && $current['mimeType'] === $base['mimeType'], 'changed');
        if ($current['size'] === $original['size'] && $current['sha256Checksum'] === $original['sha256Checksum']) {
            QueueDocument::check(QueuePublication::newer($current['version'], $base['version']), 'changed');

            return $current;
        }
        QueueDocument::check(
            DriveClient::matches($base, $current) && $current['version'] === $base['version'],
            'changed',
        );
        $updated = $client->update(
            $role,
            localName: $name,
            expectedBase: $base,
            expectedSource: $original,
            beforeWrite: $beforeWrite,
        )['file'];
        QueueDocument::check(QueuePublication::newer($updated['version'], $base['version']), 'changed');

        return $updated;
    }

    /** Recheck operational gates with no DB transaction open when Drive is called. */
    private function guard(): void
    {
        $this->run->admit();
        QueueDocument::check($this->today() === $this->date, 'aut017_date');
        QueueDocument::check((bool)$this->production->system()['enabled'], 'aut017_stopped');
    }

    /** @return array{environment:string,production_date:string} */
    private function context(): array
    {
        return ['environment' => $this->settings->environment, 'production_date' => $this->date];
    }

    /** Resolve the date independent of the server's timezone. */
    private function today(): string
    {
        return ($this->clock === null ? new DateTimeImmutable() : ($this->clock)())
            ->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d');
    }

    /** @return array<string,mixed> */
    private function result(string $state, int $issued = 0, int $rejected = 0): array
    {
        return ['state' => $state, 'issued' => $issued, 'rejected' => $rejected] + $this->context();
    }

    /** @return array<string,mixed> */
    private function blocked(string $date): array
    {
        return $this->result('BLOCKED') + ['reason' => 'aut017_prior_issuing', 'blocked_production_date' => $date];
    }
}
