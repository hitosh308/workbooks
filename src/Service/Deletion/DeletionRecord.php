<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use InvalidArgumentException;

final readonly class DeletionRecord
{
    /** Create a minimal record with UTC Unix seconds. */
    public function __construct(
        public string $operation,
        public string $incarnation,
        public string $state,
        public ?int $authorizedAt,
        public int $updatedAt,
    ) {
        self::validateUuid($operation);
        self::validateUuid($incarnation);
        if (
            !in_array($state, ['PREPARED', 'AUTHORIZED', 'COMPLETED'], true) || $updatedAt < 1
            || ($state === 'PREPARED' ? $authorizedAt !== null :
                ($authorizedAt === null || $authorizedAt < 1 || $authorizedAt > $updatedAt))
        ) {
            throw new InvalidArgumentException('Invalid deletion ledger record');
        }
    }

    /** Reject noncanonical identifiers before using them as index keys. */
    public static function validateUuid(string $uuid): void
    {
        if (!preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $uuid)) {
            throw new InvalidArgumentException('Invalid deletion ledger identifier');
        }
    }

    /** @return array{string,string,string,?int,int} Canonical record fields. */
    public function fields(): array
    {
        return [$this->operation, $this->incarnation, $this->state, $this->authorizedAt, $this->updatedAt];
    }
}
