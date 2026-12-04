<?php
declare(strict_types=1);

namespace App\Service\Account;

final class WithdrawalFreshness
{
    private const LIFETIME = 300;

    /**
     * @param int $started Request start in DB UTC seconds.
     * @param int $authenticated Signed Google authentication time.
     * @param int $issued Signed token issuance time.
     * @param int $now Current DB UTC seconds.
     * @return bool Whether the request and authentication are both fresh.
     */
    public static function callback(int $started, int $authenticated, int $issued, int $now): bool
    {
        return $started > 0
            && $started < $authenticated
            && $authenticated <= $issued
            && $authenticated <= $now
            && $now - $started < self::LIFETIME
            && $now - $authenticated < self::LIFETIME;
    }

    /**
     * @param int $authenticated Signed Google authentication time.
     * @param int $expires Signed operation context's absolute deadline.
     * @param int $now Current DB UTC seconds.
     * @return bool Whether proof and context are valid at the decision point.
     */
    public static function confirmation(int $authenticated, int $expires, int $now): bool
    {
        return $authenticated > 0
            && $authenticated <= $now
            && $now < $expires
            && $now - $authenticated < self::LIFETIME;
    }
}
