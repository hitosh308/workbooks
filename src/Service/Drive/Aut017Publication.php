<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Service\Admin\AutProduction;
use App\Service\Content\Aut017ComparisonMedia;
use App\Service\Content\Aut017Groups;
use App\Service\Content\Aut017Media;
use App\Service\Content\Aut017Quality;
use App\Service\Content\Aut017QualityContract;
use App\Service\Content\Aut017Skill;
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
     * @param (\Closure():?string)|null $deployed Deployment receipt reader for isolated tests.
     */
    public function __construct(
        private readonly string $private,
        private readonly DriveSettings $settings,
        private readonly DriveRun $run,
        private readonly Connection $db,
        private readonly Closure $drive,
        private readonly ?Closure $clock = null,
        private readonly ?Closure $deployed = null,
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
    public function publish(bool $retryOnly = false): array
    {
        return $this->publishRequest($retryOnly);
    }

    /**
     * Under DriveRun::exclusive, issue or resume the exact caller-supplied UUID on the current JST day.
     * Supply either a profile and count, or the UUID of the terminal execution to retry.
     *
     * @return array<string,mixed>
     */
    public function publishAdHoc(
        string $request,
        ?int $profile = null,
        ?int $count = null,
        ?string $source = null,
        ?string $expectedDate = null,
    ): array {
        QueueDocument::check($expectedDate === null || $expectedDate === $this->date, 'aut017_date');
        $uuid = '/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/';
        QueueDocument::check(
            preg_match($uuid, $request) === 1 && ($source === null
                ? $profile > 0 && $count > 0
                : $request !== $source && preg_match($uuid, $source) === 1 && $profile === null && $count === null),
            'aut017_request',
        );

        return $this->publishRequest(false, $request, $profile, $count, $source)
            + ['request_uuid' => $request] + ($source === null ? [] : ['retry_source_uuid' => $source]);
    }

    /**
     * Retry only the publication that contains this confirmed request identity.
     *
     * @return array<string,mixed>
     */
    public function recover(string $request, string $expectedDate): array
    {
        QueueDocument::check($expectedDate === $this->date, 'aut017_date');

        return $this->publishRequest(true, $request, recover: true) + ['request_uuid' => $request];
    }

    /** @return array<string,mixed> */
    private function publishRequest(
        bool $retryOnly,
        ?string $request = null,
        ?int $profile = null,
        ?int $count = null,
        ?string $source = null,
        bool $recover = false,
    ): array {
        $this->settings->requireAut017();
        $this->run->admitQueue();
        QueueDocument::check(!$this->db->inTransaction(), 'aut017_transaction');
        $selection = $this->db->transactional(function () use (
            $retryOnly,
            $request,
            $profile,
            $count,
            $source,
            $recover,
        ): array {
            $system = $this->jobs->system();
            QueueDocument::check($this->today() === $this->date, 'aut017_date');
            $blockedDate = $this->production->priorIssuingDay($this->date);
            if ($blockedDate !== null) {
                return ['blocked_date' => $blockedDate];
            }
            $rows = $this->jobs->day($this->date);
            $groups = $this->fixed($rows);
            if ($request !== null) {
                $existing = $this->db->execute(
                    'SELECT * FROM aut_jobs WHERE request_uuid=? FOR UPDATE',
                    [$request],
                )->fetch('assoc');
                if ($recover) {
                    QueueDocument::check(
                        $existing !== false && $existing['scheduled_on'] === $this->date
                        && isset($groups[Aut017Jobs::conditions($existing)['day_sha256'] ?? '']),
                        'aut017_unissued',
                    );
                    $sha = Aut017Jobs::conditions($existing)['day_sha256'];

                    return ['fixed' => $groups[$sha], 'enabled' => (bool)$system['enabled']];
                }
                if ($existing === false) {
                    $this->requireComparisonScope();
                    if ($this->settings->singleRequestEnabled()) {
                        Aut017Jobs::requireSingleReservation($rows, $request);
                    }
                    $this->production->reserveAdHoc($system, $this->date, $request, $profile, $count, $source);
                    $rows = $this->jobs->day($this->date);
                } else {
                    $conditions = Aut017Jobs::conditions($existing);
                    QueueDocument::check(
                        $existing['scheduled_on'] === $this->date && $existing['status'] !== 'CANCELLED'
                        && ($conditions['publication_kind'] ?? null) === Aut017Jobs::AD_HOC
                        && ($conditions['retry_source_uuid'] ?? null) === $source
                        && ($source !== null || ((int)$existing['profile_id'] === $profile
                            && (int)$existing['question_count'] === $count)),
                        'aut017_request_conflict',
                    );
                    if (isset($conditions['day_sha256'])) {
                        return ['fixed' => $groups[$conditions['day_sha256']], 'enabled' => (bool)$system['enabled']];
                    }
                }
            } else {
                $nightly = [];
                foreach ($groups as $group) {
                    $leader = reset($group);
                    if (
                        $retryOnly && ($leader['format'] ?? null) === Aut017Package::DAY
                        && in_array('ISSUING', array_column($group, 'job_status'), true)
                    ) {
                        return ['fixed' => $group, 'enabled' => (bool)$system['enabled']];
                    }
                    if (($leader['publication_kind'] ?? Aut017Jobs::NIGHTLY) === Aut017Jobs::NIGHTLY) {
                        $nightly = $group;
                    }
                }
                $nightlyFormat = reset($nightly)['format'] ?? null;
                if ($nightly !== [] && (!$retryOnly || $nightlyFormat === Aut017Package::DAY)) {
                    if ($nightlyFormat === Aut017Package::SINGLE) {
                        Aut017Jobs::requireSingleReservation($rows, null);
                    }

                    return ['fixed' => $nightly, 'enabled' => (bool)$system['enabled']];
                }
            }
            if ($retryOnly) {
                return ['eligible' => [], 'rejected' => 0];
            }

            if ($this->settings->singleRequestEnabled()) {
                Aut017Jobs::requireSingleReservation($rows, $request);
            }

            return $this->jobs->candidates($rows, $system, $this->deployedSkill(), $request) + ['groups' => $groups];
        });
        if (isset($selection['blocked_date'])) {
            return $this->blocked($selection['blocked_date']);
        }
        if (isset($selection['fixed'])) {
            $fixed = $selection['fixed'];
            if (!in_array('ISSUING', array_column($fixed, 'job_status'), true)) {
                return $this->result('ALREADY_ISSUED', count($fixed)) + $this->identity($fixed);
            }
            if (!$selection['enabled']) {
                return $this->result('STOPPED') + $this->identity($fixed);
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
            $knowledge = [];
            $groupContract = $this->requiresGroups($selection['eligible']);
            foreach ($selection['eligible'] as $row) {
                $settings = $row['verified_settings'];
                if ($groupContract || Aut017Media::rule($settings) === Aut017Media::RULE) {
                    $knowledge = [...$knowledge, ...array_column($settings['allocations'], 'knowledge_code')];
                }
            }
            $input = $this->prepare(
                $directory,
                $client,
                array_values(array_unique($knowledge)),
                $groupContract,
                $selection['groups'],
            ) + ['group_contract' => $groupContract, 'groups' => $selection['groups'], 'request' => $request];
            $ready = $this->db->transactional(fn(): array => $this->freeze($directory, $input));
        } catch (DriveFailure $failure) {
            if (
                in_array($failure->category, [
                    'aut017_prior_pending', 'aut017_prior_unverified', 'aut017_distribution_unconfirmed',
                    'comparison_missing', 'aut017_original',
                ], true)
            ) {
                $ids = array_column($selection['eligible'], 'id');
                $this->db->transactional(function () use ($failure, $ids): void {
                    $this->jobs->system();
                    foreach ($this->jobs->day($this->date) as $row) {
                        if (in_array($row['id'], $ids, true) && Aut017Jobs::unissued($row)) {
                            $this->jobs->reject($row, $failure->category);
                        }
                    }
                });
            }
            throw $failure;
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

        return $this->deliver($ready['fixed'], $client, $ready['rejected'], fresh: true);
    }

    /** @param list<array<string,mixed>> $jobs Eligible reservations. */
    private function requiresGroups(array $jobs): bool
    {
        foreach ($jobs as $job) {
            if (isset($job['verified_settings']['question_groups'])) {
                return true;
            }
        }

        return $this->db->execute('SELECT 1 FROM question_group_versions LIMIT 1')->fetchColumn(0) !== false
            || $this->db->execute(
                "SELECT 1 FROM aut_jobs WHERE issued_conditions->>'$.has_question_groups'='true' LIMIT 1",
            )->fetchColumn(0) !== false;
    }

    /**
     * Inspect a past issue while holding the shared batch lock. There are no Drive writes in this path.
     *
     * @return array<string,mixed>
     */
    public function reconcilePast(): array
    {
        $this->settings->requireAut017();
        $this->run->admitQueue();
        $target = $this->db->transactional(function (): ?array {
            $this->jobs->system();
            $date = $this->production->priorIssuingDay($this->date);
            $closed = $date === null ? $this->jobs->latestPublication($this->date) : null;
            if (
                $closed !== null && $closed['scheduled_on'] < $this->date && $closed['status'] === 'ABANDONED'
                && (Aut017Jobs::conditions($closed)['format'] ?? null) === Aut017Package::DAY
                && !isset(Aut017Jobs::conditions($closed)['confirmed_at'])
            ) {
                $date = $closed['scheduled_on'];
            }
            if ($date === null) {
                return null;
            }
            foreach ($this->fixed($this->jobs->day($date)) as $sha => $group) {
                if (
                    $closed !== null ? $sha === Aut017Jobs::conditions($closed)['day_sha256']
                    : in_array('ISSUING', array_column($group, 'job_status'), true)
                ) {
                    return [$date, $sha, $group];
                }
            }

            return null;
        });
        if ($target === null) {
            return $this->result('IDLE');
        }
        [$date, $sha, $fixed] = $target;
        $leader = reset($fixed);
        if ($leader === false || !in_array($leader['job_status'], ['ISSUING', 'ABANDONED'], true)) {
            return $this->result('IDLE');
        }
        $remote = [];
        $reason = null;
        $source = $leader['publication'] ?? [];
        $single = $leader['format'] === Aut017Package::SINGLE;
        $readyAt = $source['queue_prepared_at'] ?? $source['frozen_at'] ?? null;
        try {
            $client = ($this->drive)();
            $publication = $source;
            $zip = Aut017Package::descriptor($publication['zip_original'] ?? null);
            $queue = isset($publication['queue_original'])
                ? Aut017Package::descriptor($publication['queue_original']) : null;
            foreach ($fixed as $row) {
                QueueDocument::check($row['job_status'] === $leader['job_status']
                    && $row['day_sha256'] === $zip['sha256Checksum'], 'aut017_original');
            }
            $zipFile = $client->inspectFixed('aut017-requests', function (StreamInterface $body) use ($zip): void {
                $this->packages->recoverMissing($zip, 'zip', $body);
            }, $publication['zip_file'] ?? null, stage: 'reconcile-past');
            if ($single) {
                $this->packages->requireOriginal($zip, 'zip');
                $remote = ['zip' => $zipFile];
                $state = 'CONFIRMED';
                if (!self::transferred($zip, $publication['zip_base'], $zipFile)) {
                    Aut017DriveCheck::requireMatch(
                        'reconcile-past',
                        'aut017-requests',
                        $publication['zip_base'],
                        $zipFile,
                    );
                    $state = 'ABSENT';
                }
            } else {
                $queueFile = $client->inspectFixed('aut017-queue', function (StreamInterface $body) use ($queue): void {
                    if ($queue !== null) {
                        $this->packages->recoverMissing($queue, 'json', $body);
                    }
                }, stage: 'reconcile-past');
                $this->packages->requireOriginal($zip, 'zip');
                if ($queue !== null) {
                    $this->packages->requireOriginal($queue, 'json');
                }
                $zipFile = $client->inspectFixed('aut017-requests', static function (): void {
                }, $zipFile, stage: 'reconcile-past');
                $remote = ['zip' => $zipFile, 'queue' => $queueFile];
                $zipMatches = self::transferred($zip, $publication['zip_base'], $zipFile);
                if ($queue !== null && self::transferred($queue, $publication['queue_base'], $queueFile)) {
                    QueueDocument::check(is_string($readyAt) && isset($publication['zip_file']), 'aut017_original');
                    $this->requireTransferred(
                        $zip,
                        $publication['zip_base'],
                        $zipFile,
                        'reconcile-past',
                        'aut017-requests',
                    );
                    $state = 'CONFIRMED';
                } else {
                    Aut017DriveCheck::requireMatch(
                        'reconcile-past',
                        'aut017-queue',
                        $publication['queue_base'],
                        $queueFile,
                    );
                    if (!$zipMatches) {
                        Aut017DriveCheck::requireMatch(
                            'reconcile-past',
                            'aut017-requests',
                            $publication['zip_base'],
                            $zipFile,
                        );
                    }
                    $state = 'ABSENT';
                }
            }
        } catch (DriveFailure $failure) {
            $state = 'UNCONFIRMED';
            $reason = $failure->category;
        }
        $check = [
            'state' => $state, 'at' => Aut017Jobs::utcTimestamp($this->now()), 'reason' => $reason, 'remote' => $remote,
        ];
        $saved = $this->db->transactional(function () use ($date, $sha, $fixed, $check, $readyAt, $single): bool {
            $this->run->admitQueue();
            $this->jobs->system();
            $groups = $this->fixed($this->jobs->day($date));
            if (!Aut017Quality::same($groups[$sha] ?? [], $fixed)) {
                return false;
            }
            foreach ($fixed as $id => $row) {
                $status = $row['job_status'];
                unset($row['job_status']);
                $comparison = array_diff_key($check, ['at' => true]);
                if (Aut017Quality::same($comparison, array_intersect_key($row['recovery_check'] ?? [], $comparison))) {
                    continue;
                }
                $row['recovery_check'] = $check;
                $fields = [];
                if ($check['state'] === 'CONFIRMED') {
                    QueueDocument::check(is_string($readyAt), 'aut017_original');
                    if ($single && isset($check['remote']['zip'])) {
                        $row['publication']['zip_file'] = $check['remote']['zip'];
                    } elseif (!$single && isset($check['remote']['queue'])) {
                        $row['queue_file'] = $check['remote']['queue'];
                    } else {
                        throw new DriveFailure('aut017_original');
                    }
                    $row['confirmed_at'] = $check['at'];
                    $row['issuance_not_before'] = $readyAt;
                    if ($status === 'ISSUING') {
                        $fields['status'] = 'ISSUED';
                    }
                }
                $this->jobs->save($id, $row, $fields);
            }

            return true;
        });

        return ['state' => $saved ? $state : 'CHANGED', 'production_date' => $date, 'reason' => $reason]
            + $this->identity($fixed);
    }

    /**
     * @param list<array<string,mixed>> $rows Day's executions.
     * @return array<string,array<int,array<string,mixed>>>
     */
    private function fixed(array $rows): array
    {
        $groups = $order = [];
        foreach ($rows as $row) {
            $conditions = Aut017Jobs::conditions($row);
            if (!in_array($conditions['format'] ?? null, [Aut017Package::DAY, Aut017Package::SINGLE], true)) {
                QueueDocument::check(
                    !isset($conditions['publication']) && !isset($conditions['day_sha256']),
                    'aut017_original',
                );
                continue;
            }
            QueueDocument::check($conditions['environment'] === $this->settings->environment, 'environment');
            $sha = $conditions['day_sha256'] ?? null;
            QueueDocument::check(
                QueueDocument::digest($sha) && $conditions['production_date'] === $row['scheduled_on'],
                'aut017_original',
            );
            $groups[$sha][(int)$row['id']] = $conditions + ['job_status' => $row['status']];
        }
        foreach ($groups as $sha => &$group) {
            $leader = reset($group);
            $single = $leader['format'] === Aut017Package::SINGLE;
            if ($single) {
                QueueDocument::check(count($group) === 1 && isset($leader['publication'])
                    && !isset($leader['entry']['order']), 'aut017_original');
            } else {
                uasort($group, static fn(array $a, array $b): int => $a['entry']['order'] <=> $b['entry']['order']);
                $leader = reset($group);
            }
            $sequence = Aut017Jobs::publicationSequence($leader);
            $kind = $leader['publication_kind'] ?? Aut017Jobs::NIGHTLY;
            QueueDocument::check(
                !isset($order[$sequence]) && in_array($kind, [Aut017Jobs::NIGHTLY, Aut017Jobs::AD_HOC], true),
                'aut017_original',
            );
            $order[$sequence] = $sha;
            $position = 0;
            foreach ($group as $row) {
                $position++;
                QueueDocument::check(
                    $row['format'] === $leader['format'] && Aut017Jobs::publicationSequence($row) === $sequence
                    && ($row['publication_kind'] ?? Aut017Jobs::NIGHTLY) === $kind
                    && ($single || $row['entry']['order'] === $position)
                    && isset($row['publication']) === ($position === 1),
                    'aut017_original',
                );
            }
        }
        unset($group);
        ksort($order);
        QueueDocument::check(!$order || array_keys($order) === range(1, count($order)), 'aut017_original');

        return array_replace(array_fill_keys($order, []), $groups);
    }

    /**
     * @param array<int,array<string,mixed>> $fixed One issuance.
     * @return array<string,mixed>
     */
    private function identity(array $fixed): array
    {
        $first = reset($fixed);
        QueueDocument::check($first !== false, 'aut017_original');

        return [
            'day_sha256' => $first['day_sha256'],
            'publication_sequence' => Aut017Jobs::publicationSequence($first),
            'publication_kind' => $first['publication_kind'] ?? Aut017Jobs::NIGHTLY,
        ];
    }

    /**
     * @param array{size:int,sha256Checksum:string} $original Durable payload.
     * @param DriveRecord $base Before publication.
     * @param DriveRecord $current Read-back.
     */
    private static function transferred(array $original, array $base, array $current): bool
    {
        return $current['id'] === $base['id'] && $current['mimeType'] === $base['mimeType']
            && $current['size'] === $original['size'] && $current['sha256Checksum'] === $original['sha256Checksum']
            && QueuePublication::newer($current['version'], $base['version']);
    }

    /**
     * @param array{size:int,sha256Checksum:string} $original Durable payload.
     * @param DriveRecord $base Before publication.
     * @param DriveRecord $current Read-back.
     */
    private function requireTransferred(array $original, array $base, array $current, string $stage, string $role): void
    {
        Aut017DriveCheck::requireMatch($stage, $role, $original + $base, $current);
        if (!QueuePublication::newer($current['version'], $base['version'])) {
            Aut017DriveCheck::reject($stage, $role, $base['version'], $current['version'], ['version']);
        }
    }

    /**
     * @param list<string> $comparisonKnowledge
     * @param array<string,array<int,array<string,mixed>>> $groups Earlier issues on the same day.
     * @return array<string,mixed>
     */
    private function prepare(
        string $directory,
        DriveClient $client,
        array $comparisonKnowledge,
        bool $groupContract,
        array $groups,
    ): array {
        $this->requireComparisonScope();
        foreach ($groups as $group) {
            $leader = reset($group);
            QueueDocument::check($leader !== false, 'aut017_original');
            $this->requireRetainedDistribution($leader);
            foreach ($group as $member) {
                QueueDocument::check(
                    isset($member['confirmed_at'])
                    && ($leader['format'] === Aut017Package::SINGLE
                        || Aut017Quality::same($member['queue_file'] ?? null, $leader['queue_file'] ?? null)),
                    'aut017_distribution_unconfirmed',
                );
            }
        }
        $legacy = $batch = null;
        if (DriveSettings::exists($this->private . '/aut-batch-state.json')) {
            $batch = new BatchQueue($this->private, QueueProfile::load($this->private, $this->settings));
            QueueDocument::check($batch->state()['active'] === null
                && ($batch->legacy()['active'] ?? null) === null, 'comparison_missing');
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
            includeToday: $groups !== [],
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
            $comparisonKnowledge,
            $groupContract,
        );
        $support = $this->packages->record($directory . '/' . Aut017Package::SUPPORT);
        $zip = $client->inspectFixed('aut017-requests', static function (): void {
        });
        $this->requirePreviousDistribution('zip', $zip, $this->jobs->latestPublication($this->date));
        $input = $planning + ['zip_base' => $zip];
        if (!$this->settings->singleRequestEnabled()) {
            $queue = $client->inspectFixed('aut017-queue', function (StreamInterface $body): void {
                if ($body->getSize() === 0) {
                    return;
                }
                $current = QueueDocument::decode((string)$body);
                QueueDocument::check(($current['format'] ?? null) === Aut017Package::QUEUE
                    && ($current['environment'] ?? null) === $this->settings->environment
                    && is_string($current['production_date'] ?? null)
                    && $current['production_date'] <= $this->date, 'aut017_queue_conflict');
            });
            $previousQueue = $this->jobs->latestPublication($this->date, legacyOnly: true);
            $this->requirePreviousDistribution('queue', $queue, $previousQueue);
            $input += ['queue_base' => $queue, 'support' => [
                'path' => Aut017Package::SUPPORT,
                'size' => $support['size'], 'sha256' => $support['sha256Checksum'],
            ]];
        }

        return $input;
    }

    /** Open earlier requests still need receipt or a disposition before another distribution. */
    private function requireComparisonScope(): void
    {
        $prior = $this->db->execute(
            "SELECT 1 FROM aut_jobs
             WHERE scheduled_on<=? AND issued_revision_id IS NOT NULL
               AND status IN ('ISSUING','ISSUED','RECEIPT_PENDING') LIMIT 1",
            [$this->date],
        )->fetchColumn(0);
        QueueDocument::check($prior === false, 'aut017_prior_pending');
    }

    /**
     * A restored DB may be older than Drive. Admit only a fixed file known to this DB.
     *
     * @param DriveRecord $remote Verified current fixed file.
     * @param array<string,mixed>|null $leader Latest publication that wrote this file.
     */
    private function requirePreviousDistribution(string $kind, array $remote, ?array $leader): void
    {
        if ($leader === null) {
            QueueDocument::check($remote['size'] === 0, 'aut017_distribution_unconfirmed');

            return;
        }
        $conditions = Aut017Jobs::conditions($leader);
        $this->requireRetainedDistribution($conditions);
        $recovery = $conditions['recovery_check'] ?? $conditions['closed']['check'] ?? [];
        if (
            $kind === 'zip' && $conditions['format'] === Aut017Package::SINGLE
            && $leader['status'] === 'ABANDONED' && !isset($conditions['confirmed_at'])
        ) {
            $publication = $conditions['publication'];
            $original = Aut017Package::descriptor($publication['zip_original'] ?? null);
            $base = $publication['zip_base'];
            if (self::transferred($original, $base, $remote)) {
                return;
            }
            Aut017DriveCheck::requireMatch(
                'previous-distribution',
                'aut017-requests',
                $base,
                $remote,
                'aut017_distribution_unconfirmed',
            );

            return;
        }
        $expected = $leader['status'] === 'ABANDONED' && !isset($conditions['confirmed_at'])
            ? (($recovery['state'] ?? null) === 'ABSENT' ? $recovery['remote'][$kind] ?? null : null)
            : ($kind === 'zip' ? $conditions['publication']['zip_file'] ?? null : $conditions['queue_file'] ?? null);
        QueueDocument::check(
            $conditions['environment'] === $this->settings->environment && is_array($expected)
            && array_diff_key($remote, $expected) === [],
            'aut017_distribution_unconfirmed',
        );
        Aut017DriveCheck::requireMatch(
            'previous-distribution',
            $kind === 'zip' ? 'aut017-requests' : 'aut017-queue',
            $expected,
            $remote,
            'aut017_distribution_unconfirmed',
        );
    }

    /** @param array<string,mixed> $leader Fixed distribution record. */
    private function requireRetainedDistribution(array $leader): void
    {
        QueueDocument::check(
            in_array($leader['format'] ?? null, [Aut017Package::DAY, Aut017Package::SINGLE], true),
            'aut017_original',
        );
        $originals = $leader['publication'];
        $zip = Aut017Package::descriptor($originals['zip_original'] ?? null);
        QueueDocument::check($zip['sha256Checksum'] === $leader['day_sha256'], 'aut017_original');
        $this->packages->requireOriginal($zip, 'zip');
        if ($leader['format'] === Aut017Package::SINGLE) {
            QueueDocument::check(!isset($leader['queue_file']) && !isset($originals['queue_base'])
                && !isset($originals['queue_original']), 'aut017_original');
            if (isset($leader['confirmed_at'])) {
                QueueDocument::check(
                    $zip === Aut017Package::descriptor($originals['zip_file'] ?? null),
                    'aut017_original',
                );
            }

            return;
        }
        if (isset($originals['queue_original']) || isset($leader['confirmed_at'])) {
            $queue = Aut017Package::descriptor($originals['queue_original'] ?? null);
            QueueDocument::check(
                !isset($leader['confirmed_at']) || $queue === Aut017Package::descriptor($leader['queue_file'] ?? null),
                'aut017_original',
            );
            $this->packages->requireOriginal($queue, 'json');
        }
    }

    /**
     * Fix every eligible edition and the day archive in one DB commit.
     *
     * @param array<string,mixed> $input Verified support and Drive bases.
     * @return array{fixed:array<int,array<string,mixed>>,rejected:int,blocked_date?:string}
     */
    private function freeze(string $directory, array $input): array
    {
        $this->run->admitQueue();
        $system = $this->jobs->system();
        QueueDocument::check($this->today() === $this->date, 'aut017_date');
        $blockedDate = $this->production->priorIssuingDay($this->date);
        if ($blockedDate !== null) {
            return ['fixed' => [], 'rejected' => 0, 'blocked_date' => $blockedDate];
        }
        $rows = $this->jobs->day($this->date);
        $groups = $this->fixed($rows);
        QueueDocument::check(Aut017Quality::same($groups, $input['groups']), 'busy');
        $this->requireComparisonScope();
        $request = $input['request'];
        $single = $this->settings->singleRequestEnabled();
        if ($single) {
            Aut017Jobs::requireSingleReservation($rows, $request);
        }
        $selection = $this->jobs->candidates($rows, $system, $this->deployedSkill(), $request);
        $groupContract = $this->requiresGroups($selection['eligible']);
        QueueDocument::check($groupContract === $input['group_contract'], 'aut017_settings');
        $rejected = $selection['rejected'];
        $context = $this->context();
        $entries = $fixed = [];
        $archive = null;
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
                $this->jobs->reject($row, $failure->category);
                $rejected++;
                continue;
            }
            $entry = [
                'request_uuid' => $row['request_uuid'],
                'certification' => $row['cert_code'], 'exam' => $row['exam_code'],
                'question_count' => (int)$row['question_count'],
                'profile_revision' => (int)$row['active_revision_no'], 'profile_sha256' => $row['settings_hash'],
                'quality_rule' => $groupContract ? Aut017Groups::RULE : Aut017Media::rule($settings),
                'skill_sha' => $system['skill_version'],
                'submission' => ['folder_id' => $this->settings->id('pending_folder_id')],
            ];
            $plan = Aut017Plan::generate($entry['question_count'], $settings, $counts);
            $comparison = match ($entry['quality_rule']) {
                Aut017Groups::RULE => ['media_comparison' => Aut017Groups::COMPARISON],
                Aut017Media::RULE => ['media_comparison' => Aut017ComparisonMedia::VERSION],
                default => [],
            };
            try {
                if ($single) {
                    $archive = $this->packages->single(
                        $directory,
                        $entry + $context,
                        [
                            'settings' => $settings, 'plan' => $plan,
                            'quality_contract' => Aut017QualityContract::issue(),
                        ] + $comparison,
                    );
                } else {
                    $entry['order'] = count($entries) + 1;
                    $entry['request'] = $this->packages->request(
                        $directory,
                        $entry + $context + $comparison,
                        $settings,
                        $plan,
                        $input['support'],
                    );
                    $entries[] = $entry;
                }
            } catch (DriveFailure $failure) {
                if ($failure->category !== 'capacity') {
                    throw $failure;
                }
                $this->jobs->reject($row, 'aut017_request_capacity');
                $rejected++;
                continue;
            }
            $fixed[(int)$row['id']] = [
                'format' => $single ? Aut017Package::SINGLE : Aut017Package::DAY,
                'entry' => $entry, 'revision_id' => (int)$row['revision_id'],
                'publication_kind' => $request === null ? Aut017Jobs::NIGHTLY : Aut017Jobs::AD_HOC,
                'publication_sequence' => count($groups) + 1,
            ] + $context + array_intersect_key(Aut017Jobs::conditions($row), ['retry_source_uuid' => true]);
            if (Aut017Plan::groupSizes($entry['question_count'], $settings) !== []) {
                $fixed[(int)$row['id']]['has_question_groups'] = true;
            }
        }
        if ($fixed === []) {
            return compact('fixed', 'rejected');
        }

        if (!$single) {
            $archive = $this->packages->day($directory, $context, $input['support'], $entries);
        }
        QueueDocument::check($archive !== null, 'aut017_original');
        $publication = [
            'zip_original' => $archive, 'zip_base' => $input['zip_base'],
            'frozen_at' => Aut017Jobs::utcTimestamp($this->now()),
        ] + array_intersect_key($input, ['queue_base' => true, 'support' => true]);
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
    private function deliver(array $fixed, DriveClient $client, int $rejected = 0, bool $fresh = false): array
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
        $single = $issue['format'] === Aut017Package::SINGLE;
        $queue = null;
        try {
            $this->guard();
            if ($single) {
                QueueDocument::check(count($fixed) === 1, 'aut017_original');
                QueueDocument::check(!isset($publication['queue_base']) && !isset($publication['queue_original'])
                    && !isset($issue['queue_file']), 'aut017_original');
                $base = $publication['zip_base'];
                $publication['zip_file'] = $fresh
                    ? $this->writeOriginal($client, 'aut017-requests', $zip, $base, 'zip', $this->guard(...))
                    : $this->send($client, 'aut017-requests', $zip, $base, 'zip', $this->guard(...));
                $issue['publication'] = $publication;
            } else {
                if (!isset($publication['queue_original'])) {
                    $file = $this->send(
                        $client,
                        'aut017-requests',
                        $zip,
                        $publication['zip_base'],
                        'zip',
                        function () use ($client, $publication): void {
                            $current = $client->inspectFixed('aut017-queue', static function (): void {
                            }, stage: 'zip-queue-check');
                            Aut017DriveCheck::requireMatch(
                                'zip-queue-check',
                                'aut017-queue',
                                $publication['queue_base'],
                                $current,
                                exactVersion: true,
                            );
                            $this->guard();
                        },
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
                    $publication['queue_prepared_at'] = Aut017Jobs::utcTimestamp($this->now());
                    $issue['publication'] = $publication;
                    $this->db->transactional(function () use ($leader, $issue): void {
                        $this->jobs->system();
                        $this->jobs->save($leader, $issue);
                    });
                }
                $file = $publication['zip_file'];
                $checkZip = function () use ($client, &$file, $zip): void {
                    $file = $client->inspectFixed('aut017-requests', function (StreamInterface $body) use ($zip): void {
                        $this->packages->recoverMissing($zip, 'zip', $body);
                    }, $file, stage: 'queue-zip-check');
                    $this->packages->requireOriginal($zip, 'zip');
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
            }
        } catch (DriveFailure $failure) {
            $this->db->transactional(function () use ($leader, $issue, $failure): void {
                $this->jobs->system();
                $issue['delivery_error'] = $failure->category;
                $this->jobs->save($leader, $issue);
            });
            throw $failure;
        }
        $confirmedAt = Aut017Jobs::utcTimestamp($this->now());
        $readyAt = $publication['queue_prepared_at'] ?? $publication['frozen_at'];
        $this->db->transactional(function () use ($fixed, $leader, $issue, $queue, $readyAt, $confirmedAt): void {
            $this->jobs->system();
            foreach ($fixed as $id => $conditions) {
                $conditions = $id === $leader ? $issue : $conditions;
                unset($conditions['job_status'], $conditions['delivery_error'], $conditions['recovery_check']);
                if ($queue !== null) {
                    $conditions['queue_file'] = $queue;
                }
                $conditions['confirmed_at'] = $confirmedAt;
                $conditions['issuance_not_before'] = $readyAt;
                $this->jobs->save($id, $conditions, ['status' => 'ISSUED']);
            }
        });

        return $this->result('ISSUED', count($fixed), $rejected) + $this->identity($fixed);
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
        $current = $client->inspectFixed($role, function (StreamInterface $body) use ($original, $extension): void {
            $this->packages->recoverMissing($original, $extension, $body);
        }, stage: 'delivery-read');
        if ($current['size'] === $original['size'] && $current['sha256Checksum'] === $original['sha256Checksum']) {
            $this->packages->requireOriginal($original, $extension);
            $this->requireTransferred($original, $base, $current, 'delivery-read', $role);

            return $current;
        }
        Aut017DriveCheck::requireMatch('delivery-write-base', $role, $base, $current, exactVersion: true);

        return $this->writeOriginal($client, $role, $original, $base, $extension, $beforeWrite);
    }

    /**
     * @param array{size:int,sha256Checksum:string} $original Durable local payload.
     * @param DriveRecord $base Verified remote base.
     * @param \Closure():void $beforeWrite Last check before PATCH.
     * @return DriveRecord
     */
    private function writeOriginal(
        DriveClient $client,
        string $role,
        array $original,
        array $base,
        string $extension,
        Closure $beforeWrite,
    ): array {
        $updated = $client->update(
            $role,
            localName: $this->packages->requireOriginal($original, $extension),
            expectedBase: $base,
            expectedSource: $original,
            beforeWrite: $beforeWrite,
        )['file'];
        $this->requireTransferred($original, $base, $updated, 'delivery-readback', $role);

        return $updated;
    }

    /** Recheck operational gates with no DB transaction open when Drive is called. */
    private function guard(): void
    {
        $this->run->admitQueue();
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
        return $this->now()->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d');
    }

    /** Read the clock used for the production date and persisted publication events. */
    private function now(): DateTimeImmutable
    {
        return $this->clock === null ? new DateTimeImmutable() : ($this->clock)();
    }

    /** Resolve the current verified deployment independently of system settings. */
    private function deployedSkill(): ?string
    {
        return $this->deployed === null ? Aut017Skill::deployed() : ($this->deployed)();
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
