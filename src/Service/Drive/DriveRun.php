<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Service\Content\Queue\ProductionConfigStore;
use App\Service\Deletion\MemberAdmission;
use App\Service\Release\ProductionGuest;
use Closure;
use Throwable;
use WorkbooksPrivateJson;

// Filesystem errors are classified without emitting private paths.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class DriveRun
{
    /** Bind admission to the selected private root and environment. */
    public function __construct(private readonly string $private, private readonly string $environment)
    {
    }

    /**
     * Hold the existing deployment/backup lock through the entire Drive operation.
     *
     * @template T
     * @param \Closure():T $operation Admitted work.
     * @return T
     */
    public function exclusive(Closure $operation): mixed
    {
        if (PHP_SAPI !== 'cli') {
            throw new DriveFailure('cli_only');
        }
        try {
            WorkbooksPrivateJson::directory($this->private);
            $lock = WorkbooksPrivateJson::open($this->private . '/deploy.lock');
        } catch (Throwable) {
            throw new DriveFailure('private_configuration');
        }
        try {
            if (!@flock($lock, LOCK_EX | LOCK_NB)) {
                throw new DriveFailure('busy');
            }
            $this->admit();

            if ($this->environment !== 'production') {
                return $operation();
            }
            try {
                $gate = WorkbooksPrivateJson::open($this->private . '/guest-release/gate');
            } catch (Throwable) {
                throw new DriveFailure('maintenance');
            }
            try {
                if (!@flock($gate, LOCK_SH | LOCK_NB)) {
                    throw new DriveFailure('maintenance');
                }
                $this->admit();

                return $operation();
            } finally {
                fclose($gate);
            }
        } finally {
            fclose($lock);
        }
    }

    /** Recheck the queue-specific owner stop as well as the existing restore and deployment gates. */
    public function admitQueue(): void
    {
        $this->admit();
        if (
            DriveSettings::exists($this->private . '/aut-queue.stop')
            || DriveSettings::exists($this->private . '/' . ProductionConfigStore::PENDING)
        ) {
            throw new DriveFailure('queue_stopped');
        }
    }

    /** Recheck closure and restore state between network transfers. */
    public function admit(): void
    {
        if (
            DriveSettings::exists($this->private . '/write-window')
            || DriveSettings::exists($this->private . '/deployment.json')
            || MemberAdmission::drainRequired()
        ) {
            throw new DriveFailure('maintenance');
        }
        if ($this->environment !== 'production') {
            return;
        }

        try {
            $directory = $this->private . '/guest-release';
            WorkbooksPrivateJson::directory($directory);
            [$fence] = WorkbooksPrivateJson::read($directory . '/fence.json');
            if (
                ($fence['state'] ?? '') !== 'OPEN' || ($fence['environment'] ?? '') !== 'production'
                || ($fence['mode'] ?? '') !== 'guest'
            ) {
                throw new DriveFailure('maintenance');
            }
            [$life, $digest] = ProductionGuest::lifecycle();
            ProductionGuest::requireDigest($fence['fence'] ?? '');
            $expected = [
                'state' => 'OPEN', 'environment' => 'production', 'mode' => 'guest', 'fence' => $fence['fence'],
                'generation' => $life['generation'], 'lifecycle' => $digest, 'database' => $life['database'],
                'sha' => ProductionGuest::deployedSha(), 'settings' => ProductionGuest::settings(),
            ];
            if (count($expected) !== count($fence) || array_diff_assoc($expected, $fence)) {
                throw new DriveFailure('maintenance');
            }
        } catch (Throwable) {
            throw new DriveFailure('maintenance');
        }
    }
}
