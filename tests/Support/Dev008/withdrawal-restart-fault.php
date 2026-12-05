<?php
declare(strict_types=1);

namespace App\Poc07;

use function fsync as nativeFsync;
use function rename as nativeRename;

/** Stop a recovery CLI worker at a specific authenticated file boundary. */
function rename(string $from, string $to): bool
{
    $fault = getenv('GAP011_RESTART_FAULT');
    $ledger = $to === getenv('WITHDRAWAL_ADMISSION_WITNESS') . '/latest';
    if ($ledger && $fault === 'before-completion') {
        pauseWithdrawalWorker();
    }
    $result = nativeRename($from, $to);
    $proof = $to === getenv('WITHDRAWAL_TEST_STATE') . '/records';
    if ($result && (($ledger && $fault === 'after-completion') || ($proof && $fault === 'after-proof'))) {
        AtomicFile::syncDirectory(dirname($to));
        pauseWithdrawalWorker();
    }

    return $result;
}

/** @param resource $file File or directory whose successful sync can be observed. */
function fsync($file): bool
{
    $result = nativeFsync($file);
    if (
        $result && getenv('GAP011_RESTART_FAULT') === 'after-oauth'
        && stream_get_meta_data($file)['uri'] === getenv('MEMBER_LOGIN_SESSION_BASE') . '/member-login'
    ) {
        pauseWithdrawalWorker();
    }

    return $result;
}

/** Expose an explicit boundary before the test sends SIGKILL. */
function pauseWithdrawalWorker(): void
{
    echo "ready\n";
    fgets(STDIN);
}
