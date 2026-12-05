<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use App\Poc07\AtomicFile;
use Cake\Database\Connection;
use Closure;
use RuntimeException;

// Isolated fault tests require content-free filesystem errors.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class IsolatedLedgerStorage implements LedgerStorage
{
    /** Require a CLI sandbox with separate object and witness mounts. */
    public function __construct(
        private readonly string $objects,
        private readonly string $witness,
        private readonly ?Connection $db = null,
    ) {
        $objectStat = @stat($objects);
        $witnessStat = @stat($witness);
        if (
            !((PHP_SAPI === 'cli' && getenv('APP_ENV') === 'gap011-isolated')
                || ($db !== null && getenv('WITHDRAWAL_ADMISSION') === 'isolated'
                    && MemberAdmission::isolatedDatabase($db)))
            || $objectStat === false || $witnessStat === false || !is_dir($objects) || !is_dir($witness)
            || $objectStat['dev'] === $witnessStat['dev']
            || ($objectStat['mode'] & 0077) !== 0 || ($witnessStat['mode'] & 0077) !== 0
        ) {
            throw self::unavailable();
        }
    }

    /** @inheritDoc */
    public function latest(): LedgerCommit
    {
        return $this->locked(false, fn(): LedgerCommit => $this->readWitness());
    }

    /** @inheritDoc */
    public function object(string $digest): string
    {
        $bytes = @file_get_contents($this->objectPath($digest));
        if ($bytes === false) {
            throw self::unavailable();
        }

        return $bytes;
    }

    /** @inheritDoc */
    public function put(string $digest, string $bytes): void
    {
        $path = $this->objectPath($digest);
        if (!hash_equals($digest, hash('sha256', $bytes))) {
            throw self::unavailable();
        }
        $staged = $this->objects . '/stage-' . bin2hex(random_bytes(16));
        try {
            AtomicFile::replace($staged, $bytes);
            if (!@link($staged, $path) && $this->object($digest) !== $bytes) {
                throw self::unavailable();
            }
            AtomicFile::syncDirectory($this->objects);
        } finally {
            if (is_file($staged)) {
                @unlink($staged);
            }
        }
    }

    /** @inheritDoc */
    public function compareAndSwap(
        LedgerCommit $expected,
        LedgerCommit $replacement,
        ?Closure $beforeCommit = null,
    ): bool {
        if ($this->db !== null) {
            $scope = MemberAdmission::current()
                ?? throw new WithdrawalTransitionRejected('Withdrawal publication permit required');
            $scope->requireLedgerPublication($this);
        }

        return $this->swap($expected, $replacement, $beforeCommit);
    }

    /**
     * Publish only while the isolated, drained restore fence is held.
     *
     * @param (\Closure():void)|null $verify Recheck external inputs under the witness lock.
     */
    public function compareAndSwapForRestore(
        LedgerCommit $expected,
        LedgerCommit $replacement,
        IsolatedRestoreFence $fence,
        int $generation,
        ?Closure $verify = null,
    ): bool {
        if ($this->db === null || !MemberAdmission::isolatedDatabase($this->db)) {
            throw self::unavailable();
        }
        MemberAdmission::requireClosedRestore($fence, $generation);

        return $this->swap(
            $expected,
            $replacement,
            static function () use ($fence, $generation, $verify): void {
                MemberAdmission::requireClosedRestore($fence, $generation);
                if ($verify !== null) {
                    $verify();
                }
            },
        );
    }

    /** Publish a checkpoint only from the drained isolated media management scope. */
    public function compareAndSwapForMaintenance(
        LedgerCommit $expected,
        LedgerCommit $replacement,
        IsolatedRestoreFence $fence,
        int $generation,
    ): bool {
        MemberAdmission::requireMediaMaintenance($fence, $generation);

        return $this->swap(
            $expected,
            $replacement,
            static fn() => MemberAdmission::requireMediaMaintenance($fence, $generation),
        );
    }

    /**
     * Pin the minimum live generation before unlinking unreachable files.
     *
     * @param list<string> $retain Verified current and acquisition snapshot object addresses.
     */
    public function reclaim(
        LedgerCommit $checkpoint,
        array $retain,
        IsolatedRestoreFence $fence,
        int $generation,
    ): int {
        MemberAdmission::requireMediaMaintenance($fence, $generation);

        return $this->locked(true, function () use ($checkpoint, $retain, $fence, $generation): int {
            if ($this->readWitness()->fields() !== $checkpoint->fields()) {
                throw self::unavailable();
            }
            foreach ($retain as $digest) {
                if (!hash_equals($digest, hash('sha256', $this->object($digest)))) {
                    throw self::unavailable();
                }
            }
            $files = @scandir($this->objects);
            if ($files === false) {
                throw self::unavailable();
            }
            $erase = array_diff($files, ['.', '..'], $retain);
            foreach ($erase as $file) {
                if (
                    !preg_match('/\A(?:[0-9a-f]{64}|stage-[0-9a-f]{32}|\.pending-[a-zA-Z0-9]+)\z/', $file)
                    || @filetype($this->objects . '/' . $file) !== 'file'
                ) {
                    throw self::unavailable();
                }
            }
            MemberAdmission::requireMediaMaintenance($fence, $generation);
            AtomicFile::replace(
                $this->witness . '/minimum',
                json_encode($checkpoint->fields(), JSON_THROW_ON_ERROR),
            );
            $this->readWitness();
            foreach ($erase as $file) {
                MemberAdmission::requireMediaMaintenance($fence, $generation);
                if (!@unlink($this->objects . '/' . $file)) {
                    throw self::unavailable();
                }
            }
            AtomicFile::syncDirectory($this->objects);

            return count($erase);
        });
    }

    /** Hold the witness lock and repeat the caller's permit check just before publication. */
    private function swap(LedgerCommit $expected, LedgerCommit $replacement, ?Closure $beforeCommit): bool
    {
        return $this->locked(true, function () use ($expected, $replacement, $beforeCommit): bool {
            if ($this->readWitness()->fields() !== $expected->fields()) {
                return false;
            }
            if (
                $replacement->environment !== $expected->environment || $replacement->ledger !== $expected->ledger
                || $replacement->generation !== $expected->generation + 1
                || $replacement->keyGeneration < $expected->keyGeneration
                || !hash_equals($replacement->root, hash('sha256', $this->object($replacement->root)))
            ) {
                throw self::unavailable();
            }
            if ($beforeCommit !== null) {
                $beforeCommit();
            }
            AtomicFile::replace($this->witness . '/latest', json_encode($replacement->fields(), JSON_THROW_ON_ERROR));
            if ($this->readWitness()->fields() !== $replacement->fields()) {
                throw self::unavailable();
            }

            return true;
        });
    }

    /**
     * @template T
     * @param bool $exclusive Whether to lock for update.
     * @param \Closure(): T $operation Witness operation.
     * @return T
     */
    private function locked(bool $exclusive, Closure $operation): mixed
    {
        $lock = @fopen($this->witness . '/lock', 'rb');
        if ($lock === false) {
            throw self::unavailable();
        }
        try {
            $deadline = hrtime(true) + 2_000_000_000;
            $mode = ($exclusive ? LOCK_EX : LOCK_SH) | LOCK_NB;
            do {
                if (@flock($lock, $mode)) {
                    return $operation();
                }
                usleep(10000);
            } while (hrtime(true) < $deadline);

            throw self::unavailable();
        } finally {
            fclose($lock);
        }
    }

    /** Confirm directory durability before using a witness following an unknown outcome. */
    private function readWitness(): LedgerCommit
    {
        AtomicFile::syncDirectory($this->witness);
        $bytes = @file_get_contents($this->witness . '/latest');
        if ($bytes === false) {
            throw self::unavailable();
        }

        $current = DeletionLedger::commit(json_decode($bytes, true, 8, JSON_THROW_ON_ERROR));
        $floor = $this->witness . '/minimum';
        clearstatcache(true, $floor);
        if (@lstat($floor) !== false) {
            $minimum = @file_get_contents($floor);
            if ($minimum === false) {
                throw self::unavailable();
            }
            $checkpoint = DeletionLedger::commit(json_decode($minimum, true, 8, JSON_THROW_ON_ERROR));
            if (
                $checkpoint->generation > $current->generation || $checkpoint->environment !== $current->environment
                || $checkpoint->ledger !== $current->ledger || $checkpoint->keyGeneration > $current->keyGeneration
                || ($checkpoint->generation === $current->generation && $checkpoint->fields() !== $current->fields())
            ) {
                throw self::unavailable();
            }
        }

        return $current;
    }

    /** Constrain object addresses to a fixed directory. */
    private function objectPath(string $digest): string
    {
        if (!preg_match('/\A[0-9a-f]{64}\z/', $digest)) {
            throw self::unavailable();
        }

        return $this->objects . '/' . $digest;
    }

    /** Return a content-free storage failure. */
    private static function unavailable(): RuntimeException
    {
        return new RuntimeException('Isolated deletion ledger unavailable');
    }
}
