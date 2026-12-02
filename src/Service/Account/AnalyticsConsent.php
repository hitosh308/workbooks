<?php
declare(strict_types=1);

namespace App\Service\Account;

use Cake\Http\Cookie\Cookie;
use Cake\Http\ServerRequest;

final class AnalyticsConsent
{
    private const COOKIE = 'cw_analytics_consent';

    /** Read the browser's explicit preference. A missing or invalid value gives no consent. */
    public static function read(ServerRequest $request): ?bool
    {
        return match ($request->getCookie(self::COOKIE)) {
            '1' => true,
            '0' => false,
            default => null,
        };
    }

    /** Store a browser preference without an account identifier or a persistent retention period. */
    public static function cookie(bool $enabled, bool $secure): Cookie
    {
        return new Cookie(self::COOKIE, $enabled ? '1' : '0', null, '/', null, $secure, true, 'Lax');
    }
}
