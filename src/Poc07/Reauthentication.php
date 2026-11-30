<?php
declare(strict_types=1);

namespace App\Poc07;

interface Reauthentication
{
    /**
     * Return a server-verified proof bound to the session and this withdrawal attempt.
     *
     * @return array{sub: string, started: int, authenticated: int}|null
     */
    public function verified(string $session, string $operation): ?array;
}
