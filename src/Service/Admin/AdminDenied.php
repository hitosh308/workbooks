<?php
declare(strict_types=1);

namespace App\Service\Admin;

use RuntimeException;
use Throwable;

final class AdminDenied extends RuntimeException
{
    /** Carry an optional log-safe validation identifier alongside the UI message. */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly ?string $validationCondition = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
