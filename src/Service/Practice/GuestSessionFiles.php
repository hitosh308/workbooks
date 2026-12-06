<?php
declare(strict_types=1);

namespace App\Service\Practice;

use App\Poc07\AtomicFile;
use App\Service\Deletion\IsolatedRestoreFence;
use App\Service\Deletion\MemberAdmission;
use Closure;
use RuntimeException;
use SessionHandlerInterface;

final class GuestSessionFiles implements SessionHandlerInterface
{
    /**
     * @var resource|null
     */
    private $lock = null;

    private bool $written = false;

    /**
     * Bind one native CakePHP Session to an authenticated storage key.
     *
     * @param string $directory Private session directory.
     * @param string $key Server-derived session identifier.
     * @param (\Closure():void)|null $beforePublish Final operation deadline check.
     */
    public function __construct(
        private string $directory,
        private string $key,
        private ?Closure $beforePublish = null,
        private bool $retainLock = false,
        private bool $maintenance = false,
    ) {
    }

    /**
     * Open the native handler. The lock is acquired before the first read.
     *
     * @param string $path Native session path.
     * @param string $name Native session name.
     * @return bool
     */
    public function open(string $path, string $name): bool
    {
        return true;
    }

    /**
     * Release the bucket lock after commit or abort.
     *
     * @return bool
     */
    public function close(): bool
    {
        if (!$this->retainLock && $this->lock !== null) {
            fclose($this->lock);
            $this->lock = null;
        }

        return true;
    }

    /** Release a lock retained across the native Session commit. */
    public function release(): void
    {
        $this->retainLock = false;
        $this->close();
    }

    /**
     * Read the latest complete payload under the lock.
     *
     * @param string $id Native session identifier.
     * @return string|false
     */
    public function read(string $id): string|false
    {
        if ($id !== $this->key) {
            return false;
        }
        $lock = fopen($this->lockPath($id), 'c+b');
        if ($lock === false) {
            return false;
        }
        $this->lock = $lock;
        if (!flock($lock, LOCK_EX)) {
            return false;
        }
        $path = $this->recordPath($id);
        clearstatcache(true, $path);
        if ($this->maintenance && (is_link($path) || (file_exists($path) && !is_file($path)))) {
            return false;
        }

        return is_file($path) ? file_get_contents($path) : '';
    }

    /**
     * Publish only a complete CakePHP Session payload under the same lock.
     *
     * @param string $id Native session identifier.
     * @param string $data Serialized native session.
     * @return bool
     */
    public function write(string $id, string $data): bool
    {
        if ($id !== $this->key || $this->lock === null) {
            return false;
        }

        $temp = $this->directory . '/pending-' . bin2hex(random_bytes(16));
        $stream = fopen($temp, 'xb');
        if ($stream === false) {
            return false;
        }
        try {
            try {
                if (fwrite($stream, $data) !== strlen($data) || !fflush($stream) || !fsync($stream)) {
                    return false;
                }
            } finally {
                fclose($stream);
            }
            if ($this->beforePublish !== null) {
                ($this->beforePublish)();
            }
            if (!rename($temp, $this->recordPath($id))) {
                return false;
            }
            $this->written = true;

            return true;
        } finally {
            if (!$this->written && is_file($temp)) {
                unlink($temp);
            }
        }
    }

    /**
     * Report whether the native Session write published a complete record.
     *
     * @return bool
     */
    public function written(): bool
    {
        return $this->written;
    }

    /**
     * Remove only the current record, under its lock.
     *
     * @param string $id Native session identifier.
     * @return bool
     */
    public function destroy(string $id): bool
    {
        // PHP may call destroy when native decoding fails. Maintenance must preserve such a record.
        return !$this->maintenance && $this->remove($id);
    }

    /** Remove an explicitly retired record while still holding its lock. */
    public function remove(string $id): bool
    {
        if ($id !== $this->key || $this->lock === null) {
            return false;
        }
        $path = $this->recordPath($id);

        return !is_file($path) || unlink($path);
    }

    // The namespace is private and expected I/O failures fail closed.
    // phpcs:disable Generic.PHP.NoSilencedErrors

    /**
     * Clean abandoned staging files. Published records require a payload deadline check.
     *
     * @param int $max_lifetime Native GC retention in seconds.
     * @return int
     */
    public function gc(int $max_lifetime): int
    {
        $removed = 0;
        $cutoff = time() - $max_lifetime;
        foreach (glob($this->directory . '/pending-*') ?: [] as $pending) {
            clearstatcache(true, $pending);
            $modified = @filemtime($pending);
            if ($modified === false || $modified >= $cutoff) {
                continue;
            }
            if (@unlink($pending)) {
                $removed++;
                continue;
            }
            clearstatcache(true, $pending);
            if (file_exists($pending)) {
                throw new RuntimeException('Guest session staging cleanup failed.');
            }
        }

        return $removed;
    }

    /** @return list<string> */
    public static function sessionIds(string $directory): array
    {
        $entries = @scandir($directory);
        if ($entries === false || realpath($directory) !== $directory) {
            throw new RuntimeException('Guest session inventory unavailable.');
        }
        $ids = [];
        foreach ($entries as $entry) {
            if (preg_match('/\Asess_([0-9a-f]{64})\z/', $entry, $match)) {
                $ids[] = $match[1];
            }
        }

        return $ids;
    }

    /** Erase the dedicated guest namespace after all admitted requests have drained. */
    public static function purgeRestoreDirectory(
        string $directory,
        IsolatedRestoreFence $fence,
        int $generation,
    ): string {
        MemberAdmission::requireClosedRestore($fence, $generation);
        clearstatcache(true, $directory);
        if (@lstat($directory) === false) {
            return 'absent';
        }
        $mode = @fileperms($directory);
        if (realpath($directory) !== $directory || !is_dir($directory) || $mode === false || ($mode & 0077) !== 0) {
            throw new RuntimeException('Guest restore session directory unavailable');
        }
        $entries = @scandir($directory);
        if ($entries === false) {
            throw new RuntimeException('Guest restore session inventory unavailable');
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            $stat = @lstat($path);
            if (preg_match('/\Alock_[0-9a-f]{2}\z/', $entry)) {
                if ($stat === false || ($stat['mode'] & 0170077) !== 0100000 || $stat['nlink'] !== 1) {
                    throw new RuntimeException('Guest restore session lock invalid');
                }
                continue;
            }
            if (!preg_match('/\A(?:sess_[0-9a-f]{64}|pending-[0-9a-f]{32})\z/', $entry)) {
                throw new RuntimeException('Guest restore session inventory invalid');
            }
            if ($stat === false || ($stat['mode'] & 0170077) !== 0100000 || $stat['nlink'] !== 1) {
                throw new RuntimeException('Guest restore session file invalid');
            }
            if (!@unlink($path)) {
                throw new RuntimeException('Guest restore session erasure failed');
            }
            clearstatcache(true, $path);
            if (@lstat($path) !== false) {
                throw new RuntimeException('Guest restore session erasure unconfirmed');
            }
            MemberAdmission::requireClosedRestore($fence, $generation);
        }
        AtomicFile::syncDirectory($directory);

        return 'erased';
    }

    /** Inspect the dedicated Guest namespace after admitted requests have drained. */
    public static function restoreIsEmpty(string $directory, IsolatedRestoreFence $fence, int $generation): bool
    {
        MemberAdmission::requireClosedRestore($fence, $generation);
        clearstatcache(true, $directory);
        if (@lstat($directory) === false) {
            $parent = dirname($directory);
            $entries = @scandir($parent);
            if ($entries !== false) {
                return realpath($parent) === $parent && !in_array(basename($directory), $entries, true);
            }
            $ancestors = @scandir(dirname($parent));

            return $ancestors !== false && realpath(dirname($parent)) === dirname($parent)
                && !in_array(basename($parent), $ancestors, true);
        }
        $mode = @fileperms($directory);
        if (realpath($directory) !== $directory || !is_dir($directory) || $mode === false || ($mode & 0077) !== 0) {
            return false;
        }
        $entries = @scandir($directory);
        if ($entries === false) {
            return false;
        }
        foreach (array_diff($entries, ['.', '..']) as $entry) {
            $stat = @lstat($directory . '/' . $entry);
            if (
                !preg_match('/\Alock_[0-9a-f]{2}\z/', $entry) || $stat === false
                || ($stat['mode'] & 0170077) !== 0100000 || $stat['nlink'] !== 1
            ) {
                return false;
            }
        }
        MemberAdmission::requireClosedRestore($fence, $generation);

        return true;
    }

    // phpcs:enable Generic.PHP.NoSilencedErrors

    /**
     * Use at most 256 stable lock files and never replace their inodes.
     *
     * @param string $id Native session identifier.
     * @return string
     */
    private function lockPath(string $id): string
    {
        return $this->directory . '/lock_' . substr($id, 0, 2);
    }

    /**
     * Locate the atomically replaced native session payload.
     *
     * @param string $id Native session identifier.
     * @return string
     */
    private function recordPath(string $id): string
    {
        if ($id !== $this->key) {
            throw new RuntimeException('Unexpected guest session key.');
        }

        return $this->directory . '/sess_' . $id;
    }
}
