<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use App\Poc07\AtomicFile;
use Cake\Database\Connection;
use Closure;

// Expected filesystem failures stop the operation without disclosing paths.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class IsolatedRestoreFence
{
    private ?int $active = null;
    private int|false $owner = false;

    /** Require a separately provisioned private directory outside the restored database. */
    public function __construct(private readonly string $directory, ?Connection $db = null)
    {
        $mode = @fileperms($directory);
        $isolated = getenv('APP_ENV') === 'gap011-isolated' || ($db !== null && MemberAdmission::isolatedDatabase($db));
        if (
            PHP_SAPI !== 'cli' || !$isolated
            || !is_dir($directory) || is_link($directory) || $mode === false || ($mode & 0077) !== 0
        ) {
            throw self::unavailable();
        }
    }

    /** Keep the active lease on the instance holding the lock. */
    private function __clone()
    {
    }

    /**
     * Hold the management lock through the operation, including any external side effects.
     *
     * @template T
     * @param \Closure(int): T $operation Work requiring the current fence.
     * @return T
     */
    public function run(Closure $operation): mixed
    {
        return $this->acquire(null, $operation);
    }

    /**
     * Acquire a new generation only when no management work followed the inspected generation.
     * The approval must bind the next generation, which is consumed even if the worker dies.
     *
     * @template T
     * @param int $previous Inspected generation.
     * @param \Closure(int): T $operation Work requiring the newly advanced fence.
     * @return T
     */
    public function runIfUnchanged(int $previous, Closure $operation): mixed
    {
        if ($previous < 0) {
            throw self::unavailable();
        }

        return $this->acquire($previous, $operation);
    }

    /**
     * @template T
     * @param int|null $previous Required preceding generation, or null for normal management.
     * @param \Closure(int): T $operation Work under the newly advanced fence.
     * @return T
     */
    private function acquire(?int $previous, Closure $operation): mixed
    {
        $lock = @fopen($this->directory . '/lock', 'rbe');
        if ($lock === false) {
            throw self::unavailable();
        }
        try {
            if (!@flock($lock, LOCK_EX | LOCK_NB)) {
                throw self::unavailable();
            }
            $generation = $this->read();
            if ($generation === PHP_INT_MAX || ($previous !== null && $generation !== $previous)) {
                throw self::unavailable();
            }
            $generation++;
            AtomicFile::replace($this->directory . '/generation', (string)$generation);
            $this->active = $generation;
            $this->owner = getmypid();
            try {
                $this->requireCurrent($generation);

                return $operation($generation);
            } finally {
                $this->active = null;
                $this->owner = false;
            }
        } finally {
            fclose($lock);
        }
    }

    /** Reject detached work and callers holding a generation from an earlier operation. */
    public function requireCurrent(int $generation): void
    {
        if (
            $this->active !== $generation || $this->owner === false || $this->owner !== getmypid()
            || $this->read() !== $generation
        ) {
            throw self::unavailable();
        }
    }

    /** Read the provisioned generation without defaulting on missing or invalid state. */
    private function read(): int
    {
        $bytes = @file_get_contents($this->directory . '/generation', false, null, 0, 32);
        if ($bytes === false || !ctype_digit($bytes) || (string)(int)$bytes !== $bytes) {
            throw self::unavailable();
        }

        return (int)$bytes;
    }

    /** Return a content-free failure for the isolated operator boundary. */
    private static function unavailable(): WithdrawalTransitionRejected
    {
        return new WithdrawalTransitionRejected('Restore management fence unavailable');
    }
}
