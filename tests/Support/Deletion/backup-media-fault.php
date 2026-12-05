<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use function stream_copy_to_stream as nativeCopy;
use function time as nativeTime;
use function unlink as nativeUnlink;

/** Freeze the test clock without changing the stored catalog or the production clock. */
function time(): int
{
    return nativeTime() + (int)getenv('STEP5_TEST_CLOCK_OFFSET');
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
    if ($success && getenv('STEP5_TEST_FAULT') === 'kill-erasure') {
        posix_kill(getmypid(), 9);
    }

    return $success;
}

namespace App\Poc07;

use function rename as nativeRename;

/** Pause rotation after its safety checks and before publication. */
function rename(string $source, string $target): bool
{
    if (basename($target) === 'receipt-keys' && getenv('STEP5_TEST_FAULT') === 'pause-rotation') {
        fwrite(STDOUT, "rotation\n");
        fgets(STDIN);
    }

    return nativeRename($source, $target);
}
