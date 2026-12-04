<?php
declare(strict_types=1);

namespace App\Service\Account;

use App\Poc07\AtomicFile;
use Closure;
use RuntimeException;

// Storage failures are surfaced without paths or record contents.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class WithdrawalRecordStore
{
    /**
     * @param string $directory Private short-lived state directory with provisioned state and lock files.
     * @param string $witnessDirectory Private witness directory excluded from state restore.
     */
    public function __construct(
        private readonly string $directory,
        private readonly string $witnessDirectory,
    ) {
    }

    /** @return array{version: int, records: array<string, array<string, mixed>>} Verified snapshot. */
    public function read(): array
    {
        return $this->withLock(false, fn(): array => $this->snapshot());
    }

    /**
     * @param int $expectedVersion Version of the verified snapshot.
     * @param array<string, array<string, mixed>> $records Replacement records.
     * @param (\Closure(): void)|null $beforePublish Guard under the fixed write lock.
     * @return bool Whether the new version durably committed.
     */
    public function compareAndSwap(int $expectedVersion, array $records, ?Closure $beforePublish = null): bool
    {
        return $this->withLock(true, function () use ($expectedVersion, $records, $beforePublish): bool {
            $snapshot = $this->snapshot();
            if ($snapshot['version'] !== $expectedVersion) {
                return false;
            }
            if ($expectedVersion === PHP_INT_MAX) {
                throw new RuntimeException('Withdrawal state exhausted');
            }
            $state = json_encode(['version' => $expectedVersion + 1, 'records' => $records], JSON_THROW_ON_ERROR);
            if ($beforePublish !== null) {
                $beforePublish();
            }
            // Publish the witness first. Interrupted writes leave a mismatch and require recovery.
            AtomicFile::replace($this->witnessDirectory . '/latest', hash('sha256', $state));
            AtomicFile::replace($this->directory . '/records', $state);
            if ($this->snapshot()['version'] !== $expectedVersion + 1) {
                throw new RuntimeException('Withdrawal update could not be confirmed');
            }

            return true;
        });
    }

    /** Clear only the withdrawn generation and confirm that no matching record remains. */
    public function eraseGeneration(string $generation): bool
    {
        $snapshot = $this->read();
        $matches = static fn(string $key, array $record): bool => $key === 'rate:' . $generation
            || ($record['binding']['generation'] ?? null) === $generation;
        $records = array_filter(
            $snapshot['records'],
            static fn(array $record, string $key): bool => !$matches($key, $record),
            ARRAY_FILTER_USE_BOTH,
        );
        if ($records === $snapshot['records']) {
            return true;
        }
        if (!$this->compareAndSwap($snapshot['version'], $records)) {
            return false;
        }
        foreach ($this->read()['records'] as $key => $record) {
            if ($matches($key, $record)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @template T
     * @param bool $exclusive Whether to take the exclusive write lock.
     * @param callable(): T $operation Operation under the fixed lock.
     * @return T
     */
    private function withLock(bool $exclusive, callable $operation): mixed
    {
        $file = @fopen($this->witnessDirectory . '/lock', 'rb');
        if ($file === false) {
            throw new RuntimeException('Withdrawal lock unavailable');
        }
        try {
            if (!@flock($file, $exclusive ? LOCK_EX : LOCK_SH)) {
                throw new RuntimeException('Withdrawal lock unavailable');
            }

            return $operation();
        } finally {
            fclose($file);
        }
    }

    /** @return array{version: int, records: array<string, array<string, mixed>>} Verified snapshot. */
    private function snapshot(): array
    {
        $state = @file_get_contents($this->directory . '/records');
        $latest = @file_get_contents($this->witnessDirectory . '/latest');
        if ($state === false || $latest === false || !hash_equals($latest, hash('sha256', $state))) {
            throw new RuntimeException('Withdrawal state unavailable');
        }
        $snapshot = json_decode($state, true);
        if (
            !is_array($snapshot) || !is_int($snapshot['version'] ?? null)
            || $snapshot['version'] < 0 || !is_array($snapshot['records'] ?? null)
        ) {
            throw new RuntimeException('Withdrawal state invalid');
        }

        return $snapshot;
    }
}
