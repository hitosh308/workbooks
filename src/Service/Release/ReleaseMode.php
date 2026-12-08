<?php
declare(strict_types=1);

namespace App\Service\Release;

use Cake\Http\Exception\NotFoundException;
use Cake\Http\Exception\ServiceUnavailableException;

final class ReleaseMode
{
    /** Production mode is resolved by the fixed private loader, independently of the request. */
    public static function guest(): bool
    {
        return defined('WORKBOOKS_PRIVATE_RELEASE_MODE')
            ? constant('WORKBOOKS_PRIVATE_RELEASE_MODE') === 'guest'
            : getenv('APP_ENV') === 'dev004-isolated' && getenv('APP_RELEASE_MODE') === 'guest';
    }

    /** Include invalid or unprepared configurations in the admission boundary. */
    public static function guarded(): bool
    {
        return defined('WORKBOOKS_PRIVATE_RELEASE_MODE') || getenv('APP_ENV') === 'production'
            || getenv('APP_RELEASE_MODE') !== false
            || array_key_exists('APP_RELEASE_MODE', $_SERVER) || array_key_exists('APP_RELEASE_MODE', $_ENV);
    }

    /**
     * Recognize production guest mode only after the fixed private loader resolves it.
     */
    public static function productionGuest(): bool
    {
        return defined('WORKBOOKS_PRIVATE_RELEASE_MODE') && WORKBOOKS_PRIVATE_RELEASE_MODE === 'guest'
            && getenv('APP_ENV') === 'production' && !self::conflicts('APP_ENV', 'production')
            && !self::conflicts('APP_RELEASE_MODE', 'guest');
    }

    /** Fail before entry-point side effects when a mode was injected or is unprepared. */
    public static function requireGuestFixture(): void
    {
        if (
            defined('WORKBOOKS_PRIVATE_RELEASE_MODE') || getenv('APP_ENV') !== 'dev004-isolated'
            || !self::guest() || self::conflicts('APP_ENV', 'dev004-isolated')
            || self::conflicts('APP_RELEASE_MODE', 'guest')
        ) {
            throw new ServiceUnavailableException('Release admission unavailable.');
        }
    }

    /** Member-only services can never acquire a guest permit. */
    public static function requireMember(): void
    {
        if (self::guest()) {
            throw new NotFoundException();
        }
    }

    /** Check all environment representations available to the runtime. */
    private static function conflicts(string $key, string $expected): bool
    {
        foreach ([$_SERVER, $_ENV] as $values) {
            if (array_key_exists($key, $values) && $values[$key] !== $expected) {
                return true;
            }
        }

        $local = getenv($key, true);

        return $local !== false && $local !== $expected;
    }
}
