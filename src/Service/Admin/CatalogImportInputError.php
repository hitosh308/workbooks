<?php
declare(strict_types=1);

namespace App\Service\Admin;

use RuntimeException;

final class CatalogImportInputError extends RuntimeException
{
    /**
     * @param list<array{path: string, rule: string, reason: string, byte_offset?: int}> $issues Input diagnostics.
     */
    public function __construct(public readonly array $issues, int $status = 422)
    {
        parent::__construct($issues[0]['reason'], $status);
    }
}
