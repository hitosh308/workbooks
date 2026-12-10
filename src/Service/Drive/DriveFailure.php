<?php
declare(strict_types=1);

namespace App\Service\Drive;

use RuntimeException;

final class DriveFailure extends RuntimeException
{
    /** Create a failure containing only a stable, log-safe category. */
    public function __construct(
        public readonly string $category,
        public readonly bool $retryable = false,
        public readonly bool $updateUnconfirmed = false,
    ) {
        parent::__construct($category);
    }
}
