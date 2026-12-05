<?php
declare(strict_types=1);

namespace App\Poc07;

use RuntimeException;
use function rename as nativeRename;

/** Lose one witness response after the isolated commit is durable. */
function rename(string $from, string $to): bool
{
    static $step = 0;
    $fault = $_SERVER['HTTP_X_WITHDRAWAL_TEST_FAULT'] ?? '';
    $result = nativeRename($from, $to);
    if ($result && $to === getenv('WITHDRAWAL_ADMISSION_WITNESS') . '/latest') {
        $step++;
        if ($fault === (['', 'prepared', 'pending', 'authorized', 'completed'][$step] ?? null)) {
            AtomicFile::syncDirectory(dirname($to));
            throw new RuntimeException('Lost isolated ledger write response');
        }
    }

    return $result;
}
