<?php
declare(strict_types=1);

namespace App\Poc02;

use RuntimeException;

final class SessionStorageError extends RuntimeException
{
    /** Preserve the caller's error message while logging only a controlled classification. */
    public function __construct(public readonly string $classification, ?string $message = null)
    {
        parent::__construct($message ?? $classification);
    }
}
