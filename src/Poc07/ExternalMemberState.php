<?php
declare(strict_types=1);

namespace App\Poc07;

interface ExternalMemberState
{
    /**
     * Read a cache entry only after the caller has locked and authorized the member.
     */
    public function readCache(string $member): string|false;

    /**
     * Idempotently remove all external credentials and cached data for the member.
     * Throw if invalidation cannot be confirmed.
     */
    public function revokeMember(string $member): void;

    /**
     * Invalidate all old credentials and caches for the quarantined restore namespace.
     * Throw if invalidation cannot be confirmed.
     */
    public function invalidateRestore(): void;
}
