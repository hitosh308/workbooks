<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use HashContext;
use function hash_update as nativeHashUpdate;
use function str_ends_with as nativeEndsWith;
use function str_repeat as nativeRepeat;
use function stream_copy_to_stream as nativeCopy;
use function time as nativeTime;
use function unlink as nativeUnlink;

/** Freeze the test clock without changing the stored catalog or the production clock. */
function time(): int
{
    return nativeTime() + (int)getenv('STEP5_TEST_CLOCK_OFFSET');
}

/** Kill inspection while it holds the target's READ locks. */
function hash_update(HashContext $context, string $bytes): bool
{
    if (str_starts_with($bytes, 'restore-inspection:') && getenv('STEP5_TEST_FAULT') === 'kill-inspection') {
        posix_kill(getmypid(), 9);
    }

    return nativeHashUpdate($context, $bytes);
}

/** Stop the PHP writer after the real dump has started writing to the managed file. */
function stream_copy_to_stream($source, $target): int|false
{
    if (getenv('STEP5_TEST_FAULT') === 'kill-acquisition') {
        nativeCopy($source, $target, 1024);
        fflush($target);
        posix_kill(getmypid(), 9);
    }
    if (getenv('STEP5_TEST_FAULT') === 'pause-acquisition') {
        nativeCopy($source, $target, 1024);
        fflush($target);
        fwrite(STDOUT, "acquisition\n");
        fgets(STDIN);
    }

    return nativeCopy($source, $target);
}

/** Kill the worker after actual unlink and before a durable tombstone. */
function unlink(string $path): bool
{
    $success = nativeUnlink($path);
    $fault = getenv('STEP5_TEST_FAULT');
    $reclaim = $fault === 'kill-ledger-reclaim' && preg_match('/\A[0-9a-f]{64}\z/', basename($path));
    if ($success && ($fault === 'kill-erasure' || $reclaim)) {
        posix_kill(getmypid(), 9);
    }

    return $success;
}

/** Kill after real CREATE TABLE statements have reached the restore server. */
function str_ends_with(string $haystack, string $needle): bool
{
    if (getenv('STEP5_TEST_FAULT') === 'kill-apply' && str_starts_with($haystack, 'DROP TABLE IF EXISTS `cake_migrations`')) {
        posix_kill(getmypid(), 9);
    }

    return nativeEndsWith($haystack, $needle);
}

/** Pause after deletion reaches the TB26 readback inside the replay transaction. */
function str_repeat(string $string, int $times): string
{
    if ($string === '0' && $times === 64 && getenv('STEP5_TEST_FAULT') === 'pause-replay') {
        fwrite(STDOUT, "replay\n");
        fgets(STDIN);
    }

    return nativeRepeat($string, $times);
}

namespace App\Service\Account;

use function fopen as nativeOpen;
use function scandir as nativeScan;

/** Stop after replay commits, before the first OAuth/consent purge. */
function fopen(string $path, string $mode): mixed
{
    if (
        $mode === 'rb' && basename($path) === 'member-login'
        && getenv('STEP5_TEST_FAULT') === 'kill-after-replay'
    ) {
        posix_kill(getmypid(), 9);
    }

    return nativeOpen($path, $mode);
}

/** Pause the completion readback after the purge has already run. */
function scandir(string $path): array|false
{
    static $loginScans = 0;
    if (
        basename($path) === 'member-login' && getenv('STEP5_TEST_FAULT') === 'pause-receipt-check'
        && ++$loginScans === 2
    ) {
        fwrite(STDOUT, "receipt-check\n");
        fgets(STDIN);
    }

    return nativeScan($path);
}

namespace App\Poc07;

use function rename as nativeRename;

/** Pause rotation after its safety checks and before publication. */
function rename(string $source, string $target): bool
{
    if (
        $target === getenv('WITHDRAWAL_ADMISSION_WITNESS') . '/latest'
        && getenv('STEP5_TEST_FAULT') === 'kill-before-completion'
    ) {
        posix_kill(getmypid(), 9);
    }
    if (
        $target === getenv('WITHDRAWAL_ADMISSION_WITNESS') . '/latest'
        && getenv('STEP5_TEST_FAULT') === 'kill-completion'
    ) {
        $renamed = nativeRename($source, $target);
        if ($renamed) {
            posix_kill(getmypid(), 9);
        }

        return $renamed;
    }
    if (
        $target === getenv('WITHDRAWAL_TEST_WITNESS') . '/latest'
        && getenv('STEP5_TEST_FAULT') === 'kill-proof-clear'
    ) {
        $renamed = nativeRename($source, $target);
        if ($renamed) {
            posix_kill(getmypid(), 9);
        }

        return $renamed;
    }
    if (basename($target) === 'receipt-keys' && getenv('STEP5_TEST_FAULT') === 'pause-rotation') {
        fwrite(STDOUT, "rotation\n");
        fgets(STDIN);
    }

    return nativeRename($source, $target);
}
