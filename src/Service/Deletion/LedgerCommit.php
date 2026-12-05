<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use InvalidArgumentException;

final readonly class LedgerCommit
{
    /** Identify a root in the independent latest-witness store. */
    public function __construct(
        public string $environment,
        public string $ledger,
        public int $generation,
        public string $root,
        public int $keyGeneration,
    ) {
        if (
            $generation < 0 || $keyGeneration < 1 || !preg_match('/\A[0-9a-f]{64}\z/', $root)
            || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $environment)
            || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $ledger)
        ) {
            throw new InvalidArgumentException('Invalid deletion ledger commitment');
        }
    }

    /** @return array{string,string,int,string,int} Canonical witness fields. */
    public function fields(): array
    {
        return [$this->environment, $this->ledger, $this->generation, $this->root, $this->keyGeneration];
    }
}
