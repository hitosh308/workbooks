<?php
declare(strict_types=1);

namespace App\Service\Account;

final class MemberAuthentication
{
    /** Hold the resolved identity only for authenticated sessions. */
    public function __construct(
        public readonly MemberAuthStatus $status,
        public readonly ?int $memberId = null,
        public readonly ?string $incarnationUuid = null,
        public readonly ?int $sessionId = null,
    ) {
    }

    /** Require a valid identity for member reads and writes. */
    public function requireMember(): int
    {
        return $this->memberId ?? throw new MemberAuthException($this->status);
    }
}
