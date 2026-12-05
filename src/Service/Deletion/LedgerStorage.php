<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use Closure;

interface LedgerStorage
{
    /** Read the strongly consistent latest witness. Missing or ambiguous state must throw. */
    public function latest(): LedgerCommit;

    /** Read exact bytes by content address. Missing objects must throw. */
    public function object(string $digest): string;

    /** Durably create an immutable object, or confirm identical bytes already exist. */
    public function put(string $digest, string $bytes): void;

    /**
     * Atomically advance the independently administered witness by one generation.
     * Return false only for a confirmed conflict. Throw on an unknown result.
     *
     * @param (\Closure(): void)|null $beforeCommit Guard before irreversible publication,
     * after local lock waits and immediately before sending a remote CAS.
     */
    public function compareAndSwap(
        LedgerCommit $expected,
        LedgerCommit $replacement,
        ?Closure $beforeCommit = null,
    ): bool;
}
