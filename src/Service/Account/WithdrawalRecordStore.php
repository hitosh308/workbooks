<?php
declare(strict_types=1);

namespace App\Service\Account;

use App\Poc07\AtomicFile;
use App\Service\Deletion\IsolatedRestoreFence;
use App\Service\Deletion\MemberAdmission;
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

    /** Clear every short-lived proof with an idempotent witness-first recovery marker. */
    public function eraseAllForRestore(
        string $session,
        IsolatedRestoreFence $fence,
        int $generation,
    ): bool {
        if (!preg_match('/\A[0-9a-f]{32}\z/', $session)) {
            throw new RuntimeException('Restore proof erasure unavailable');
        }
        MemberAdmission::requireClosedRestore($fence, $generation);

        return $this->withLock(true, function () use ($session, $fence, $generation): bool {
            $statePath = $this->directory . '/records';
            $witnessPath = $this->witnessDirectory . '/latest';
            $state = @file_get_contents($statePath);
            $latest = @file_get_contents($witnessPath);
            if ($state === false || $latest === false) {
                throw new RuntimeException('Restore proof erasure unavailable');
            }
            $snapshot = self::decode($state);
            if (preg_match('/\A[0-9a-f]{64}\z/', $latest) && hash_equals($latest, hash('sha256', $state))) {
                if ($snapshot['records'] === []) {
                    return true;
                }
                if ($snapshot['version'] === PHP_INT_MAX) {
                    throw new RuntimeException('Restore proof version exhausted');
                }
                $nextVersion = $snapshot['version'] + 1;
            } elseif (
                preg_match('/\Arestore-clear:([0-9a-f]{32}):([1-9][0-9]*):([0-9a-f]{64})\z/', $latest, $marker)
            ) {
                if ($marker[1] !== $session) {
                    throw new RuntimeException('Restore proof erasure session mismatch');
                }
                $nextVersion = (int)$marker[2];
                if (
                    $nextVersion > PHP_INT_MAX || $nextVersion < 1
                    || ($snapshot['records'] !== [] && $nextVersion !== $snapshot['version'] + 1)
                    || ($snapshot['records'] === [] && $nextVersion !== $snapshot['version'])
                ) {
                    throw new RuntimeException('Restore proof erasure state invalid');
                }
                $next = json_encode(['version' => $nextVersion, 'records' => []], JSON_THROW_ON_ERROR);
                if (!hash_equals($marker[3], hash('sha256', $next))) {
                    throw new RuntimeException('Restore proof erasure state invalid');
                }
                if ($state !== $next) {
                    MemberAdmission::requireClosedRestore($fence, $generation);
                    AtomicFile::replace($statePath, $next);
                }
                MemberAdmission::requireClosedRestore($fence, $generation);
                AtomicFile::replace($witnessPath, $marker[3]);
                if ($this->snapshot()['records'] !== []) {
                    throw new RuntimeException('Restore proof erasure unconfirmed');
                }

                return true;
            } elseif (preg_match('/\A[0-9a-f]{64}\z/', $latest) && $snapshot['records'] === []) {
                // A prior attempt may have published the empty state before its matching witness.
                MemberAdmission::requireClosedRestore($fence, $generation);
                AtomicFile::replace($witnessPath, hash('sha256', $state));
                if ($this->snapshot()['records'] !== []) {
                    throw new RuntimeException('Restore proof erasure unconfirmed');
                }

                return true;
            } else {
                throw new RuntimeException('Restore proof erasure state invalid');
            }

            $next = json_encode(['version' => $nextVersion, 'records' => []], JSON_THROW_ON_ERROR);
            $digest = hash('sha256', $next);
            $marker = 'restore-clear:' . $session . ':' . $nextVersion . ':' . $digest;
            MemberAdmission::requireClosedRestore($fence, $generation);
            AtomicFile::replace($witnessPath, $marker);
            MemberAdmission::requireClosedRestore($fence, $generation);
            AtomicFile::replace($statePath, $next);
            MemberAdmission::requireClosedRestore($fence, $generation);
            AtomicFile::replace($witnessPath, $digest);
            if ($this->snapshot()['records'] !== []) {
                throw new RuntimeException('Restore proof erasure unconfirmed');
            }

            return true;
        });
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

    /** @return array{version:int,records:array<string,array<string,mixed>>} */
    private static function decode(string $bytes): array
    {
        $snapshot = json_decode($bytes, true);
        if (
            !is_array($snapshot) || !is_int($snapshot['version'] ?? null) || $snapshot['version'] < 0
            || !is_array($snapshot['records'] ?? null)
        ) {
            throw new RuntimeException('Withdrawal state invalid');
        }

        return $snapshot;
    }
}
