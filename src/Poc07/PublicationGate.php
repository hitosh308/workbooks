<?php
declare(strict_types=1);

namespace App\Poc07;

use RuntimeException;

// Convert expected I/O errors to exceptions without exposing storage paths.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class PublicationGate
{
    /**
     * Select the control file for this database instance.
     */
    public function __construct(private string $path)
    {
    }

    /**
     * Hold the gate open for the duration of one ordinary request.
     */
    public function serve(callable $work): mixed
    {
        return $this->locked(LOCK_SH, function () use ($work) {
            if (@file_get_contents($this->path) !== 'ready') {
                throw new RuntimeException('Service quarantined');
            }

            return $work();
        });
    }

    /**
     * Close the gate before importing or changing the restored database.
     */
    public function quarantine(callable $work): mixed
    {
        return $this->locked(LOCK_EX, function () use ($work) {
            $this->set('closed');

            return $work();
        });
    }

    /**
     * Keep the gate closed until reconciliation returns successfully.
     */
    public function reconcile(callable $work): mixed
    {
        return $this->quarantine(function () use ($work) {
            $result = $work();
            $this->set('ready');

            return $result;
        });
    }

    /**
     * Persist the publication decision outside the restored database.
     */
    private function set(string $state): void
    {
        AtomicFile::replace($this->path, $state);
    }

    /**
     * Serialize cutover with ordinary requests using a stable lock file.
     *
     * @param \LOCK_SH|\LOCK_EX $mode
     */
    private function locked(int $mode, callable $work): mixed
    {
        $lock = fopen($this->path . '.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Gate lock unavailable');
        }
        try {
            if (!flock($lock, $mode)) {
                throw new RuntimeException('Cannot acquire gate lock');
            }

            return $work();
        } finally {
            fclose($lock);
        }
    }
}
