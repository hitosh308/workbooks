<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use App\Service\Account\WithdrawalFreshness;
use App\Service\Practice\OperationContext;
use Cake\Database\Connection;
use Closure;
use Generator;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

final class DeletionLedger
{
    private const FORMAT = 1;

    /**
     * @param \App\Service\Deletion\LedgerStorage $storage Independent witness and immutable storage.
     * @param string $environment Expected environment.
     * @param string $ledger Expected ledger identity.
     * @param int $activeKey Active signing key generation.
     * @param array<int,string> $keys Dedicated binary HMAC keys indexed by generation.
     */
    public function __construct(
        private readonly LedgerStorage $storage,
        private readonly string $environment,
        private readonly string $ledger,
        private readonly int $activeKey,
        #[SensitiveParameter] private readonly array $keys,
    ) {
        foreach ($keys as $generation => $key) {
            if ($generation < 1 || strlen($key) !== 32) {
                throw new InvalidArgumentException('Invalid deletion ledger keys');
            }
        }
        if (!isset($keys[$activeKey])) {
            throw new InvalidArgumentException('Missing deletion ledger signing key');
        }
    }

    /**
     * Prepare a signed empty root for explicit provisioning by the witness administrator.
     * Reads and writes never provision a witness.
     */
    public function genesis(): LedgerCommit
    {
        return $this->saveRoot(0, null, []);
    }

    /** Read and verify the committed generation and the entire index. */
    public function latest(): LedgerCommit
    {
        $commit = $this->storage->latest();
        $this->scanFrom($commit, $commit);

        return $commit;
    }

    /** Return an authenticated presence or absence from the latest complete index. */
    public function lookup(string $incarnation): ?DeletionRecord
    {
        DeletionRecord::validateUuid($incarnation);

        return $this->scan()[$incarnation] ?? null;
    }

    /** Resolve an operation from the latest committed state. */
    public function resolve(string $operation): ?DeletionRecord
    {
        DeletionRecord::validateUuid($operation);
        $result = null;
        foreach ($this->history($this->storage->latest()) as [, $records]) {
            foreach ($records as $record) {
                if ($record->operation === $operation) {
                    $result ??= $record;
                }
            }
        }

        return $result;
    }

    /**
     * Scan a fixed committed root. A supplied root must be reachable from the latest witness.
     *
     * @return array<string, \App\Service\Deletion\DeletionRecord>
     */
    public function scan(?LedgerCommit $fixed = null): array
    {
        $current = $this->storage->latest();

        return $this->scanFrom($current, $fixed ?? $current);
    }

    /** @return array<string, \App\Service\Deletion\DeletionRecord> Verified fixed snapshot. */
    private function scanFrom(LedgerCommit $current, LedgerCommit $fixed): array
    {
        $result = null;
        foreach ($this->history($current) as [$commit, $records, , $checkpoint]) {
            if ($commit->fields() === $fixed->fields()) {
                $result = $records;
            }
            if (in_array($fixed->fields(), $checkpoint[1] ?? [], true)) {
                $result = $this->readRoot($fixed)[1];
            }
        }

        return $result ?? throw self::invalid();
    }

    /** Reject unresolved authorizations at the fixed latest restore head. */
    public function requireSettled(LedgerCommit $fixed): void
    {
        if ($this->latest()->fields() !== $fixed->fields()) {
            throw self::invalid();
        }
        [, , , $intents] = $this->readRoot($fixed);
        foreach ($intents as $intent) {
            if (($intent[3] ?? 0) > 0) {
                throw self::invalid();
            }
        }
    }

    /** Read the signed publication record from the authenticated, current witness. */
    public function restorePublication(): ?RestorePublication
    {
        return $this->readRoot($this->latest())[4];
    }

    /** Commit the operator's publication decision without editing any withdrawal record. */
    public function openForRestore(
        LedgerCommit $expected,
        RestorePublication $publication,
        IsolatedRestoreFence $fence,
        int $generation,
        Closure $verify,
    ): bool {
        if (
            !$this->storage instanceof IsolatedLedgerStorage || $expected->generation === PHP_INT_MAX
            || $publication->fence !== $generation || $publication->ledger !== $expected->fields()
        ) {
            throw self::rejected();
        }
        MemberAdmission::requireClosedRestore($fence, $generation);
        $this->requireSettled($expected);
        [, , $index, $intents, $previous] = $this->readRoot($expected);
        if ($previous?->session === $publication->session) {
            throw self::rejected();
        }
        $next = $this->saveRoot($expected->generation + 1, $expected, $index, $intents, $publication);

        return $this->storage->compareAndSwapForRestore($expected, $next, $fence, $generation, $verify);
    }

    /**
     * @return \Generator<int,array{\App\Service\Deletion\LedgerCommit,array<string,\App\Service\Deletion\DeletionRecord>,array<string,string>,?array{int,list<list<mixed>>}}>
     */
    private function history(LedgerCommit $commit): Generator
    {
        do {
            [$parent, $records, $index, , , $checkpoint] = $this->readRoot($commit);
            yield [$commit, $records, $index, $checkpoint];
            $commit = $parent;
        } while ($commit !== null);
    }

    /** Insert an initial record without a consumed intent, for isolated storage fixtures. */
    public function publish(LedgerCommit $expected, DeletionRecord $record): bool
    {
        if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'gap011-isolated' || $record->state !== 'PREPARED') {
            throw self::rejected();
        }

        return $this->insert($expected, $record, null);
    }

    /** Write PREPARED for an intent delivered by the same durable-consumption callback. */
    public function prepare(
        LedgerCommit $expected,
        string $incarnation,
        string $operation,
        int $authenticated,
        int $expires,
        Connection $db,
    ): bool {
        $now = OperationContext::now($db);
        if (!WithdrawalFreshness::confirmation($authenticated, $expires, $now) || $expires - $authenticated > 300) {
            throw self::rejected();
        }
        $record = new DeletionRecord($operation, $incarnation, 'PREPARED', null, $now);

        return $this->insert($expected, $record, [$operation, $authenticated, $expires, null, null], $this->freshness(
            $db,
            $authenticated,
            $expires,
            $now,
        ));
    }

    /**
     * @param array{string,int,int,?int,?int}|null $intent Consumed intent and pending version.
     * @param (\Closure():void)|null $guard Pre-publication freshness check.
     */
    private function insert(
        LedgerCommit $expected,
        DeletionRecord $record,
        ?array $intent,
        ?Closure $guard = null,
    ): bool {
        $current = $this->storage->latest();
        [, $records, $index, $intents] = $this->readRoot($current);
        $this->scanFrom($current, $current);
        if ($current->fields() !== $expected->fields()) {
            return false;
        }
        $existing = $records[$record->incarnation] ?? null;
        if ($existing !== null) {
            if ($existing->operation !== $record->operation) {
                throw self::rejected();
            }

            return true;
        }
        if ($this->resolve($record->operation) !== null) {
            throw self::rejected();
        }
        $index[$record->incarnation] = $this->save('record', $record->fields());
        if ($intent !== null) {
            $intents[$record->incarnation] = $intent;
        }

        return $this->commitUpdate($current, $index, $intents, $guard);
    }

    /**
     * Read the record and pending version from one authenticated latest snapshot.
     *
     * @return array{commit:\App\Service\Deletion\LedgerCommit,record:?\App\Service\Deletion\DeletionRecord,pending:?int}
     */
    public function inspect(string $incarnation): array
    {
        DeletionRecord::validateUuid($incarnation);
        $current = $this->storage->latest();
        [, , , $intents] = $this->readRoot($current);
        $records = $this->scanFrom($current, $current);

        $version = $intents[$incarnation][3] ?? 0;

        return [
            'commit' => $current, 'record' => $records[$incarnation] ?? null,
            'pending' => $version > 0 ? $version : null,
        ];
    }

    /**
     * Count unique irreversible authorizations in the verified witness lineage.
     *
     * @return array{generation:int,deletionInProgress:bool}
     */
    public function authenticationFlow(): array
    {
        $authorized = [];
        $deletionInProgress = false;
        $latest = $this->storage->latest();
        $discarded = 0;
        foreach ($this->history($latest) as [$commit, $records, , $checkpoint]) {
            $atCheckpoint = 0;
            foreach ($records as $record) {
                if ($record->state !== 'PREPARED') {
                    $authorized[$record->operation] = true;
                    $atCheckpoint++;
                    $deletionInProgress = $deletionInProgress
                        || ($commit === $latest && $record->state === 'AUTHORIZED');
                }
            }
            if ($checkpoint !== null) {
                $discarded = $checkpoint[0] - $atCheckpoint;
                if ($discarded < 0 || $discarded > PHP_INT_MAX - count($authorized)) {
                    throw self::invalid();
                }
            }
        }

        return ['generation' => $discarded + count($authorized), 'deletionInProgress' => $deletionInProgress];
    }

    /**
     * Cut the live lineage while retaining only provisioned acquisition snapshots.
     *
     * @param list<\App\Service\Deletion\LedgerCommit> $acquisitions Roots still referenced by recoverable media.
     * @param \Closure(\App\Service\Deletion\DeletionRecord):bool $canDiscard Completed operation proof.
     * @return array{completed:int,prepared:int,heldCompleted:int,heldPrepared:int,files:int}
     */
    public function compactForMaintenance(
        Connection $db,
        IsolatedRestoreFence $fence,
        int $generation,
        array $acquisitions,
        Closure $canDiscard,
    ): array {
        MemberAdmission::requireMediaMaintenance($fence, $generation);
        if (!$this->storage instanceof IsolatedLedgerStorage) {
            throw self::rejected();
        }
        $current = $this->latest();
        [, $records, $index, $intents, $publication, $checkpoint] = $this->readRoot($current);
        $pinned = [];
        $keep = [];
        foreach ($acquisitions as $snapshot) {
            $this->scanFrom($current, $snapshot);
            $pinned[$snapshot->root] = $snapshot->fields();
            $keep[] = $snapshot->root;
            array_push($keep, ...array_values($this->readRoot($snapshot)[2]));
        }
        ksort($pinned, SORT_STRING);
        $pinned = array_values($pinned);
        $now = OperationContext::now($db);
        $completed = $prepared = $heldCompleted = $heldPrepared = 0;
        foreach ($records as $uuid => $record) {
            // Expiry invalidates the consumed proof and its context. The CAS below
            // invalidates delayed delivery against the previous root and pending version.
            if ($record->state === 'PREPARED' && isset($intents[$uuid]) && $now >= $intents[$uuid][2]) {
                unset($index[$uuid], $intents[$uuid]);
                $prepared++;
            } elseif ($record->state === 'COMPLETED' && $canDiscard($record)) {
                unset($index[$uuid]);
                $completed++;
            } elseif ($record->state === 'PREPARED') {
                $heldPrepared++;
            } elseif ($record->state === 'COMPLETED') {
                $heldCompleted++;
            }
        }
        if ($checkpoint === null || $checkpoint[1] !== $pinned || $completed + $prepared > 0) {
            if ($current->generation === PHP_INT_MAX || $this->activeKey < $current->keyGeneration) {
                throw self::invalid();
            }
            $next = $this->saveRoot(
                $current->generation + 1,
                null,
                $index,
                $intents,
                $publication,
                [$this->authenticationFlow()['generation'], $pinned],
            );
            $this->readRoot($next);
            if (!$this->storage->compareAndSwapForMaintenance($current, $next, $fence, $generation)) {
                throw self::rejected();
            }
            $current = $next;
        }
        array_push($keep, $current->root, ...array_values($index));
        $files = $this->storage->reclaim($current, $keep, $fence, $generation);

        return [
            'completed' => $completed,
            'prepared' => $prepared,
            'heldCompleted' => $heldCompleted,
            'heldPrepared' => $heldPrepared,
            'files' => $files,
        ];
    }

    /** Apply a guarded transition to the original witness and pending version. */
    public function advance(
        LedgerCommit $expected,
        string $incarnation,
        string $operation,
        string $action,
        ?int $version,
        Connection $db,
    ): bool {
        $current = $this->storage->latest();
        [, , $index, $intents] = $this->readRoot($current);
        $record = $this->scanFrom($current, $current)[$incarnation] ?? null;
        if ($current->fields() !== $expected->fields()) {
            return false;
        }
        $intent = $intents[$incarnation] ?? null;
        if ($record === null || $record->operation !== $operation) {
            throw self::rejected();
        }
        if ($record->state === 'AUTHORIZED' && $action === 'authorize') {
            return true;
        }
        if (
            $record->state !== 'PREPARED' || $intent === null
            || ($intent[3] !== null && $intent[3] > 0 ? $intent[3] : null) !== $version
        ) {
            throw self::rejected();
        }

        [, $authenticated, $expires] = $intent;
        $now = OperationContext::now($db);
        if ($now < ($intent[4] ?? $record->updatedAt)) {
            throw self::rejected();
        }
        $guard = null;
        switch ($action) {
            case 'pending':
                if ($intent[3] !== null || $current->generation === PHP_INT_MAX) {
                    throw self::rejected();
                }
                $intents[$incarnation][3] = $current->generation + 1;
                $intents[$incarnation][4] = $now;
                $guard = $this->freshness($db, $authenticated, $expires, $now);
                break;
            case 'authorize':
                if (
                    $version !== $current->generation || !WithdrawalFreshness::confirmation(
                        $authenticated,
                        $expires,
                        $now,
                    )
                ) {
                    throw self::rejected();
                }
                $authorized = new DeletionRecord($operation, $incarnation, 'AUTHORIZED', $now, $now);
                $index[$incarnation] = $this->save('record', $authorized->fields());
                unset($intents[$incarnation]);
                $guard = $this->freshness($db, $authenticated, $expires, $now);
                break;
            case 'clear':
                if ($version === null) {
                    throw self::rejected();
                }
                $intents[$incarnation][3] = -$version;
                break;
            case 'retire':
                // Consumed evidence cannot be reused. Expiry also invalidates its signed context.
                // This CAS fences every delayed write against the old root, including pending.
                if ($now < $expires) {
                    throw self::rejected();
                }
                unset($intents[$incarnation], $index[$incarnation]);
                break;
            default:
                throw self::rejected();
        }

        return $this->commitUpdate($current, $index, $intents, $guard);
    }

    /** Publish completion for the deletion execution guarded by the admission permit. */
    public function complete(string $generation, string $operation, Connection $db): bool
    {
        if (!$this->storage instanceof IsolatedLedgerStorage || !MemberAdmission::isolatedDatabase($db)) {
            throw self::rejected();
        }
        $scope = MemberAdmission::current() ?? throw self::rejected();
        $scope->requireLedgerPublication($this->storage);
        $current = $this->storage->latest();
        [, , $index, $intents] = $this->readRoot($current);
        $record = $this->scanFrom($current, $current)[$generation] ?? null;
        if ($record === null || $record->operation !== $operation || $record->authorizedAt === null) {
            throw self::rejected();
        }
        if ($record->state === 'COMPLETED') {
            return true;
        }
        $now = OperationContext::now($db);
        if ($record->state !== 'AUTHORIZED' || $now < $record->updatedAt) {
            throw self::rejected();
        }
        $completed = new DeletionRecord($operation, $generation, 'COMPLETED', $record->authorizedAt, $now);
        $index[$generation] = $this->save('record', $completed->fields());

        return $this->commitUpdate($current, $index, $intents, null);
    }

    /** Complete an AUTHORIZED operation only while the durable isolated restore gate is closed. */
    public function completeForRestore(
        string $generation,
        string $operation,
        Connection $db,
        IsolatedRestoreFence $fence,
        int $fenceGeneration,
        LedgerCommit $expected,
    ): bool {
        if (!$this->storage instanceof IsolatedLedgerStorage || !MemberAdmission::isolatedDatabase($db)) {
            throw self::rejected();
        }
        MemberAdmission::requireClosedRestore($fence, $fenceGeneration);
        $current = $this->storage->latest();
        if ($current->fields() !== $expected->fields()) {
            return false;
        }
        [, , $index, $intents] = $this->readRoot($current);
        $record = $this->scanFrom($current, $current)[$generation] ?? null;
        if ($record === null || $record->operation !== $operation || $record->authorizedAt === null) {
            throw self::rejected();
        }
        if ($record->state === 'COMPLETED') {
            return true;
        }
        $now = OperationContext::now($db);
        if ($record->state !== 'AUTHORIZED' || $now < $record->updatedAt) {
            throw self::rejected();
        }
        $completed = new DeletionRecord($operation, $generation, 'COMPLETED', $record->authorizedAt, $now);
        $index[$generation] = $this->save('record', $completed->fields());

        return $this->commitUpdate($current, $index, $intents, null, $fence, $fenceGeneration);
    }

    /** Create the freshness guard that runs after the candidate is durable and local lock waits finish. */
    private function freshness(Connection $db, int $authenticated, int $expires, int $checked): Closure
    {
        return static function () use ($db, $authenticated, $expires, $checked): void {
            $now = OperationContext::now($db);
            if ($now < $checked || !WithdrawalFreshness::confirmation($authenticated, $expires, $now)) {
                throw self::rejected();
            }
        };
    }

    /**
     * @param array<string,string> $index Record references.
     * @param array<string,array{string,int,int,?int,?int}> $intents Pending and intent metadata.
     * @param (\Closure():void)|null $guard Pre-publication check.
     */
    private function commitUpdate(
        LedgerCommit $current,
        array $index,
        array $intents,
        ?Closure $guard,
        ?IsolatedRestoreFence $restoreFence = null,
        ?int $restoreGeneration = null,
    ): bool {
        if ($current->generation === PHP_INT_MAX || $this->activeKey < $current->keyGeneration) {
            throw self::invalid();
        }
        ksort($index, SORT_STRING);
        ksort($intents, SORT_STRING);
        $next = $this->saveRoot($current->generation + 1, $current, $index, $intents, $this->readRoot($current)[4]);
        $this->readRoot($next);
        $check = $guard === null ? null : static function () use ($guard): void {
            try {
                $guard();
            } catch (Throwable) {
                throw self::rejected();
            }
        };
        try {
            if ($restoreFence !== null) {
                if (
                    !$this->storage instanceof IsolatedLedgerStorage || $restoreGeneration === null || $check !== null
                ) {
                    throw self::rejected();
                }

                return $this->storage->compareAndSwapForRestore($current, $next, $restoreFence, $restoreGeneration);
            }

            return $this->storage->compareAndSwap($current, $next, $check);
        } catch (WithdrawalTransitionRejected $error) {
            throw $error;
        } catch (Throwable) {
            throw new LedgerWriteUnknown('Deletion ledger write outcome requires reconciliation');
        }
    }

    /**
     * @param array<string,string> $index Verified record references.
     * @param array<string,array{string,int,int,?int,?int}> $intents Signed intent metadata.
     * @param array{int,list<list<mixed>>}|null $checkpoint Authorization count and pinned acquisitions.
     */
    private function saveRoot(
        int $generation,
        ?LedgerCommit $parent,
        array $index,
        array $intents = [],
        ?RestorePublication $publication = null,
        ?array $checkpoint = null,
    ): LedgerCommit {
        $fields = [$generation, $parent?->fields(), $index, $intents];
        if ($publication !== null || $checkpoint !== null) {
            $fields[] = $publication?->fields();
        }
        if ($checkpoint !== null) {
            $fields[] = $checkpoint;
        }
        $root = $this->save('root', $fields);

        return new LedgerCommit($this->environment, $this->ledger, $generation, $root, $this->activeKey);
    }

    /** @return array{?\App\Service\Deletion\LedgerCommit,array<string,\App\Service\Deletion\DeletionRecord>,array<string,string>,array<string,array{string,int,int,?int,?int}>,?\App\Service\Deletion\RestorePublication,?array{int,list<list<mixed>>}} */
    private function readRoot(LedgerCommit $commit): array
    {
        if ($commit->environment !== $this->environment || $commit->ledger !== $this->ledger) {
            throw self::invalid();
        }
        [$key, $root] = $this->read('root', $commit->root);
        if (
            $key !== $commit->keyGeneration || !in_array(count($root), [3, 4, 5, 6], true)
            || $root[0] !== $commit->generation || !is_array($root[2])
            || (count($root) >= 4 && !is_array($root[3]))
        ) {
            throw self::invalid();
        }
        $parent = $root[1] === null ? null : self::commit($root[1]);
        $checkpoint = count($root) === 6 ? $this->readCheckpoint($commit, $root[5]) : null;
        if (
            $checkpoint !== null ? ($parent !== null || $commit->generation === 0) : (
                $commit->generation === 0 ? ($parent !== null || $root[2] !== []) :
                ($parent === null || $parent->generation !== $commit->generation - 1
                 || $parent->environment !== $commit->environment || $parent->ledger !== $commit->ledger
                 || $parent->keyGeneration > $commit->keyGeneration)
            )
        ) {
            throw self::invalid();
        }
        $records = [];
        $index = [];
        $operations = [];
        foreach ($root[2] as $incarnation => $digest) {
            if (!is_string($incarnation) || !is_string($digest)) {
                throw self::invalid();
            }
            [$recordKey, $data] = $this->read('record', $digest);
            if (
                count($data) !== 5 || !is_string($data[0]) || $data[1] !== $incarnation
                || !is_string($data[2]) || ($data[3] !== null && !is_int($data[3]))
                || !is_int($data[4]) || isset($operations[$data[0]]) || $recordKey > $commit->keyGeneration
            ) {
                throw self::invalid();
            }
            $records[$incarnation] = new DeletionRecord($data[0], $incarnation, $data[2], $data[3], $data[4]);
            $operations[$data[0]] = true;
            $index[$incarnation] = $digest;
        }
        $intents = [];
        foreach ($root[3] ?? [] as $incarnation => $intent) {
            $record = $records[$incarnation] ?? null;
            if (
                $record === null || $record->state !== 'PREPARED' || !is_array($intent) || !array_is_list($intent)
                || count($intent) !== 5 || $intent[0] !== $record->operation
                || !is_int($intent[1]) || !is_int($intent[2])
                || !WithdrawalFreshness::confirmation($intent[1], $intent[2], $record->updatedAt)
                || ($intent[3] !== null && (
                    !is_int($intent[3]) || $intent[3] === 0 || abs($intent[3]) > $commit->generation
                ))
                || ($intent[3] === null ? $intent[4] !== null :
                    (!is_int($intent[4]) || $intent[4] < $record->updatedAt || $intent[4] >= $intent[2]))
            ) {
                throw self::invalid();
            }
            $intents[$incarnation] = $intent;
        }

        $publication = isset($root[4]) ? RestorePublication::read($root[4]) : null;
        if (count($root) === 5 && $publication === null) {
            throw self::invalid();
        }
        if (
            $publication !== null
            && ($publication->ledger[2] >= $commit->generation || $publication->ledger[0] !== $this->environment
                || $publication->ledger[1] !== $this->ledger)
        ) {
            throw self::invalid();
        }

        return [$parent, $records, $index, $intents, $publication, $checkpoint];
    }

    /** @return array{int,list<list<mixed>>} */
    private function readCheckpoint(LedgerCommit $commit, mixed $fields): array
    {
        if (
            !is_array($fields) || array_keys($fields) !== [0, 1] || !is_int($fields[0])
            || $fields[0] < 0 || $fields[0] >= $commit->generation
            || !is_array($fields[1]) || !array_is_list($fields[1])
        ) {
            throw self::invalid();
        }
        $pins = [];
        $previous = '';
        foreach ($fields[1] as $pin) {
            $snapshot = self::commit($pin);
            if (
                $snapshot->generation >= $commit->generation || $snapshot->environment !== $commit->environment
                || $snapshot->ledger !== $commit->ledger || $snapshot->keyGeneration > $commit->keyGeneration
                || strcmp($snapshot->root, $previous) <= 0
            ) {
                throw self::invalid();
            }
            $previous = $snapshot->root;
            $pins[] = $snapshot->fields();
        }

        return [$fields[0], $pins];
    }

    /** Signal a proven precondition failure. */
    private static function rejected(): WithdrawalTransitionRejected
    {
        return new WithdrawalTransitionRejected('Deletion ledger transition rejected');
    }

    /** Parse a typed witness. */
    public static function commit(mixed $fields): LedgerCommit
    {
        if (
            !is_array($fields) || !array_is_list($fields) || count($fields) !== 5
            || !is_string($fields[0]) || !is_string($fields[1]) || !is_int($fields[2])
            || !is_string($fields[3]) || !is_int($fields[4])
        ) {
            throw self::invalid();
        }

        return new LedgerCommit($fields[0], $fields[1], $fields[2], $fields[3], $fields[4]);
    }

    /** @param list<mixed> $fields Canonical record or root data. */
    private function save(string $type, array $fields): string
    {
        $body = json_encode([
            self::FORMAT, $this->environment, $this->ledger, $type, $this->activeKey, $fields,
        ], JSON_THROW_ON_ERROR);
        $bytes = json_encode([$body, hash_hmac('sha256', $body, $this->keys[$this->activeKey])], JSON_THROW_ON_ERROR);
        $digest = hash('sha256', $bytes);
        $this->storage->put($digest, $bytes);

        return $digest;
    }

    /** @return array{int,list<mixed>} Authenticated object. */
    private function read(string $type, string $digest): array
    {
        $bytes = $this->storage->object($digest);
        if (!hash_equals($digest, hash('sha256', $bytes))) {
            throw self::invalid();
        }
        $envelope = json_decode($bytes, true, 12, JSON_THROW_ON_ERROR);
        if (
            !is_array($envelope) || !array_is_list($envelope) || count($envelope) !== 2
            || !is_string($envelope[0]) || !is_string($envelope[1])
        ) {
            throw self::invalid();
        }
        $body = json_decode($envelope[0], true, 12, JSON_THROW_ON_ERROR);
        if (
            !is_array($body) || !array_is_list($body) || count($body) !== 6
            || $body[0] !== self::FORMAT || $body[1] !== $this->environment || $body[2] !== $this->ledger
            || $body[3] !== $type || !is_int($body[4]) || !isset($this->keys[$body[4]])
            || !is_array($body[5]) || !array_is_list($body[5])
            || !hash_equals(hash_hmac('sha256', $envelope[0], $this->keys[$body[4]]), $envelope[1])
        ) {
            throw self::invalid();
        }

        return [$body[4], $body[5]];
    }

    /** Return a content-free failure. */
    private static function invalid(): RuntimeException
    {
        return new RuntimeException('Deletion ledger integrity unavailable');
    }
}
