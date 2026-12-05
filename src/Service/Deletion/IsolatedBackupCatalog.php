<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use App\Poc07\AtomicFile;

// Expected filesystem failures stop the operation without disclosing paths.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class IsolatedBackupCatalog
{
    public const RETENTION_SECONDS = 30 * 86400;

    /** Both files must be provisioned independently of the database and its backups. */
    public function __construct(
        private readonly IsolatedRestoreFence $fence,
        private readonly string $catalog,
        private readonly string $witness,
    ) {
    }

    /**
     * Read the catalog only while holding the management fence.
     *
     * @return array<string, mixed>
     */
    public function read(int $generation): array
    {
        $this->fence->requireCurrent($generation);
        $digest = @file_get_contents($this->witness, false, null, 0, 65);
        $bytes = @file_get_contents($this->catalog);
        if ($bytes === false || $digest === false || !hash_equals($digest, hash('sha256', $bytes))) {
            throw self::unavailable();
        }

        $entries = json_decode($bytes, true);
        if (!is_array($entries)) {
            throw self::unavailable();
        }
        foreach ($entries as $id => $entry) {
            if (!is_string($id) || !self::validId($id) || !is_array($entry)) {
                throw self::unavailable();
            }
        }

        return $entries;
    }

    /**
     * Record a potentially restorable asset before an operator starts creating it.
     *
     * @param list<string> $parents Known source assets, including prerequisites of incremental recovery.
     */
    public function begin(
        int $generation,
        string $id,
        string $kind,
        string $location,
        array $parents,
        int $startedAt,
    ): void {
        $entries = $this->read($generation);
        if (
            !self::validId($id) || array_key_exists($id, $entries)
            || !in_array($kind, [
                'dump', 'snapshot', 'incremental', 'binlog', 'replica', 'derived', 'manual', 'temporary', 'restore',
            ], true)
            || $location === '' || $startedAt <= 0 || $startedAt > time()
            || array_diff($parents, array_keys($entries)) !== []
        ) {
            throw self::unavailable();
        }

        $entries[$id] = [
            'kind' => $kind,
            'location' => $location,
            'parents' => $parents,
            'startedAt' => $startedAt,
            'endedAt' => null,
            'retainUntil' => null,
            'boundary' => null,
            'keyGenerations' => null,
            'recoverability' => 'unknown',
        ];
        $this->publish($generation, $entries);
    }

    /**
     * Complete an acquisition. Missing boundary or key information remains explicitly unknown.
     *
     * @param list<int>|null $keyGenerations Verified required keys or null for unknown.
     * @param array<string, mixed>|null $acquisition Independently witnessed acquisition evidence.
     */
    public function finish(
        int $generation,
        string $id,
        int $endedAt,
        ?string $boundary,
        ?array $keyGenerations,
        ?string $digest = null,
        ?array $acquisition = null,
    ): void {
        $entries = $this->read($generation);
        $entry = $entries[$id] ?? null;
        if (
            !is_array($entry) || !is_int($entry['startedAt'] ?? null)
            || !array_key_exists('endedAt', $entry) || $entry['endedAt'] !== null
            || $endedAt < $entry['startedAt'] || $endedAt > time() || $boundary === ''
        ) {
            throw self::unavailable();
        }
        foreach ($keyGenerations ?? [] as $keyGeneration) {
            if ($keyGeneration < 1) {
                throw self::unavailable();
            }
        }
        $entry['endedAt'] = $endedAt;
        $entry['retainUntil'] = $endedAt + self::RETENTION_SECONDS;
        $entry['boundary'] = $boundary;
        $entry['keyGenerations'] = $keyGenerations;
        if ($digest !== null) {
            if (!preg_match('/\A[0-9a-f]{64}\z/', $digest) || $boundary === null || $keyGenerations === null) {
                throw self::unavailable();
            }
            $entry['digest'] = $digest;
            $entry['recoverability'] = 'available';
        }
        if ($acquisition !== null) {
            $entry['acquisition'] = $acquisition;
        }
        $entries[$id] = $entry;
        $this->publish($generation, $entries);
    }

    /** Persist a fence-bound tombstone after erasure and readback of the managed file. */
    public function recordErasure(int $generation, string $id, string $digest, int $erasedAt): void
    {
        $entries = $this->read($generation);
        $entry = $entries[$id] ?? null;
        if (
            !is_array($entry) || ($entry['recoverability'] ?? null) !== 'available'
            || ($entry['digest'] ?? null) !== $digest || !is_int($entry['retainUntil'] ?? null)
            || $erasedAt < $entry['retainUntil'] || $erasedAt > time()
        ) {
            throw self::unavailable();
        }
        $entry['recoverability'] = 'erased';
        $entry['erasure'] = [
            'method' => 'truncate-unlink',
            'fence' => $generation,
            'at' => $erasedAt,
            'digest' => $digest,
        ];
        $entries[$id] = $entry;
        $this->publish($generation, $entries);
    }

    /** Register before the first SQL statement and preserve incomplete attempts on retry. */
    public function beginRestoreDatabase(
        int $generation,
        string $id,
        string $parent,
        string $location,
        string $session,
        LedgerCommit $latest,
        DeletionLedger $ledger,
    ): void {
        $entries = $this->read($generation);
        $previous = $entries[$id] ?? null;
        $identity = [
            'kind' => 'restore-database', 'location' => $location, 'parents' => [$parent], 'session' => $session,
        ];
        if (!self::validId($id) || ($entries[$parent]['kind'] ?? null) !== 'restore') {
            throw self::unavailable();
        }
        $database = dirname($location);
        foreach ($entries as $other => $entry) {
            if (
                $other !== $id && ($entry['kind'] ?? null) === 'restore-database'
                && is_string($entry['location'] ?? null) && dirname($entry['location']) === $database
            ) {
                throw self::unavailable();
            }
        }
        if ($previous !== null) {
            if (array_intersect_key($previous, $identity) !== $identity) {
                throw self::unavailable();
            }
            $root = DeletionLedger::commit($previous['ledger'] ?? null);
            if ($root->fields() !== $latest->fields()) {
                MemberAdmission::requireRestoreLedgerAdvance($ledger, $root, $latest, $this->fence, $generation);
            }
        }
        $entries[$id] = $identity + [
            'ledger' => $latest->fields(),
            'keyGenerations' => $previous['keyGenerations'] ?? $entries[$parent]['keyGenerations'],
            'startedAt' => $previous['startedAt'] ?? time(),
            'retainUntil' => max($previous['retainUntil'] ?? 0, time() + self::RETENTION_SECONDS),
            'attemptFence' => $generation,
            'recoverability' => 'unknown',
            'result' => 'applying',
        ];
        $this->publish($generation, $entries);
    }

    /** Record the verified SQL result separately from withdrawal replay acceptance. */
    public function recordRestoreResult(int $generation, string $id, string $result, ?int $replayKey = null): void
    {
        $entries = $this->read($generation);
        if (
            ($entries[$id]['kind'] ?? null) !== 'restore-database'
            || ($entries[$id]['attemptFence'] ?? null) !== $generation
            || !in_array($result, ['sql-verified', 'evidence-insufficient', 'replayed'], true)
        ) {
            throw self::unavailable();
        }
        $entries[$id]['result'] = $result;
        if ($replayKey !== null) {
            $keys = $entries[$id]['keyGenerations'];
            if (!in_array($replayKey, $keys, true)) {
                $keys[] = $replayKey;
                sort($keys);
                $entries[$id]['keyGenerations'] = $keys;
            }
        }
        if ($result === 'replayed') {
            $parent = $entries[$id]['parents'][0];
            $entries[$id]['keyGenerations'] = $entries[$parent]['keyGenerations'];
        }
        $entries[$id]['checkedAt'] = time();
        $entries[$id]['retainUntil'] = time() + self::RETENTION_SECONDS;
        $this->publish($generation, $entries);
    }

    /**
     * Persist the catalog before advancing its independent digest. A crash between writes blocks reads.
     *
     * @param array<string, mixed> $entries Catalog entries.
     */
    private function publish(int $generation, array $entries): void
    {
        $this->fence->requireCurrent($generation);
        $bytes = json_encode((object)$entries, JSON_THROW_ON_ERROR);
        AtomicFile::replace($this->catalog, $bytes);
        AtomicFile::replace($this->witness, hash('sha256', $bytes));
        $this->read($generation);
    }

    /** Require an opaque identifier with no member data. */
    private static function validId(string $id): bool
    {
        return preg_match('/\A[a-z][a-z0-9_-]{0,79}\z/', $id) === 1;
    }

    /** Return a content-free failure for the isolated operator boundary. */
    private static function unavailable(): WithdrawalTransitionRejected
    {
        return new WithdrawalTransitionRejected('Backup catalog unavailable');
    }
}
