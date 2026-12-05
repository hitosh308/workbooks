<?php
declare(strict_types=1);

namespace App\Test\Support\Dev008;

use RuntimeException;

/**
 * Pause after the real operation so the parent can terminate this test process.
 */
function withdrawalCrashPoint(string $point): void
{
    if (getenv('WITHDRAWAL_CRASH_POINT') === $point) {
        echo "at:$point\n";
        if (trim((string)fgets(STDIN)) === 'continue') {
            return;
        }
        throw new RuntimeException('Crash fixture resumed without termination.');
    }
}

namespace App\Poc07;

use function App\Test\Support\Dev008\withdrawalCrashPoint;
use function fsync as nativeFsync;

/** Observe actual directory fsync completion in the CLI crash fixture. */
function fsync($stream): bool
{
    $synced = nativeFsync($stream);
    if ($synced) {
        $path = stream_get_meta_data($stream)['uri'];
        if ($path === getenv('WITHDRAWAL_TEST_WITNESS')) {
            withdrawalCrashPoint('B');
        } elseif ($path === getenv('WITHDRAWAL_TEST_STATE')) {
            withdrawalCrashPoint('C');
        }
    }

    return $synced;
}

namespace App\Service\Account;

use function App\Test\Support\Dev008\withdrawalCrashPoint;
use function fclose as nativeClose;
use function file_get_contents as nativeRead;
use function flock as nativeLock;

/** Count completed state reads to detect the confirmed CAS. */
function file_get_contents(string $path): string|false
{
    $data = nativeRead($path);
    if ($data !== false && $path === getenv('WITHDRAWAL_TEST_STATE') . '/records') {
        $GLOBALS['withdrawalCrashReads'] = ($GLOBALS['withdrawalCrashReads'] ?? 0) + 1;
    }

    return $data;
}

/** Pause after releasing the CAS lock and before returning to the service. */
function fclose($stream): bool
{
    $path = stream_get_meta_data($stream)['uri'];
    $closed = nativeClose($stream);
    if ($closed && $path === getenv('WITHDRAWAL_TEST_WITNESS') . '/lock' && ($GLOBALS['withdrawalCrashReads'] ?? 0) === 3) {
        withdrawalCrashPoint('D');
    }

    return $closed;
}

/** Advance the isolated DB clock after a contended CAS lock is granted. */
function flock($stream, int $operation): bool
{
    $deadline = $operation === LOCK_EX && getenv('WITHDRAWAL_CRASH_POINT') === 'L';
    if ($deadline) {
        withdrawalCrashPoint('L');
    }
    $locked = nativeLock($stream, $operation);
    if ($locked && $deadline) {
        ($GLOBALS['withdrawalDeadlineClock'])();
    }

    return $locked;
}
