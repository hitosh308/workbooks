<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use App\Poc07\AtomicFile;
use App\Service\Account\MemberAuthException;
use App\Service\Account\MemberAuthStatus;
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
        ?Connection $db = null,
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

    /**
     * Keep the existing witness permit through an OAuth registration decision and its DB commit.
     *
     * @template T
     * @param \Closure():T $operation Registration or consent operation.
     * @return T
     */
    public function registration(Closure $operation): mixed
    {
        return $this->locked(false, $operation, registration: true);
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
     * @param bool $registration Report a closed registration boundary to the HTTP caller.
     * @return T
     */
    private function locked(bool $exclusive, Closure $operation, bool $registration = false): mixed
    {
        $lock = @fopen($this->witness . '/lock', 'rb');
        if ($lock === false) {
            throw $registration ? new MemberAuthException(MemberAuthStatus::StorageUnavailable) : self::unavailable();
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

            throw $registration ? new MemberAuthException(MemberAuthStatus::StorageUnavailable) : self::unavailable();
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

        return DeletionLedger::commit(json_decode($bytes, true, 8, JSON_THROW_ON_ERROR));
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
