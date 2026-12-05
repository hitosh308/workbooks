<?php
declare(strict_types=1);

namespace App\Service\Account;

use function unlink as nativeUnlink;

/** Fail deletion of an actual login file in the isolated request. */
function unlink(string $path): bool
{
    if (($_SERVER['HTTP_X_WITHDRAWAL_TEST_FAULT'] ?? '') === 'session-unlink') {
        return false;
    }

    return nativeUnlink($path);
}
