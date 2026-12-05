<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use App\Poc07\AtomicFile;
use RuntimeException;

// Restore epochs are stored outside MySQL and fail closed when their state is invalid.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class IsolatedRestoreEpoch
{
    private const FILE = 'restore-auth-epoch';

    /** Start or resume the epoch bound to the durable restore session. */
    public static function begin(string $witness, string $session): string
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/', $session) || realpath($witness) !== $witness) {
            throw self::unavailable();
        }
        $path = $witness . '/' . self::FILE;
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat !== false) {
            $bytes = @file_get_contents($path, false, null, 0, 66);
            if (
                ($stat['mode'] & 0170077) !== 0100000 || $stat['nlink'] !== 1 || !is_string($bytes)
                || !preg_match('/\A([0-9a-f]{32}):([0-9a-f]{32})\z/', $bytes, $matches)
            ) {
                throw self::unavailable();
            }
            if ($matches[1] === $session) {
                return $matches[2];
            }
        }
        $epoch = bin2hex(random_bytes(16));
        AtomicFile::replace($path, $session . ':' . $epoch);

        return $epoch;
    }

    /** Apply the external restore boundary to the existing session and operation epochs. */
    public static function effective(string $configured): string
    {
        if (getenv('APP_ENV') !== 'dev004-isolated' || getenv('WITHDRAWAL_ADMISSION') !== 'isolated') {
            return $configured;
        }
        $witness = getenv('WITHDRAWAL_ADMISSION_WITNESS');
        $root = getenv('WITHDRAWAL_ADMISSION_ROOT');
        if (!is_string($witness) || $witness === '' || !is_string($root) || $root === '') {
            throw self::unavailable();
        }
        $closedPath = $witness . '/' . MemberAdmission::RESTORE_CLOSED;
        clearstatcache(true, $closedPath);
        $closedStat = @lstat($closedPath);
        $publication = @file_get_contents($root . '/publication');
        if (!is_string($publication)) {
            throw self::unavailable();
        }
        $path = $witness . '/' . self::FILE;
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($closedStat === false && $publication === 'CLOSED') {
            throw self::unavailable();
        }
        if ($closedStat === false && !in_array($publication, ['ready', IsolatedReceiptKeys::PUBLICATION], true)) {
            throw self::unavailable();
        }
        if ($stat === false) {
            if ($closedStat !== false) {
                throw self::unavailable();
            }

            return $configured;
        }
        $bytes = @file_get_contents($path, false, null, 0, 66);
        if (
            ($stat['mode'] & 0170077) !== 0100000 || $stat['nlink'] !== 1 || !is_string($bytes)
            || !preg_match('/\A([0-9a-f]{32}):([0-9a-f]{32})\z/', $bytes, $matches)
        ) {
            throw self::unavailable();
        }
        if ($closedStat === false) {
            // Keep the external epoch active after a later STEP5-C publication opens the gate.
            return hash('sha256', 'restore:' . $configured . ':' . $matches[1] . ':' . $matches[2]);
        }
        if ($publication !== 'CLOSED') {
            throw self::unavailable();
        }
        $closed = @file_get_contents($closedPath, false, null, 0, 98);
        if (
            ($closedStat['mode'] & 0170077) !== 0100000 || $closedStat['nlink'] !== 1 || !is_string($closed)
            || !preg_match('/\A([0-9a-f]{32}):[0-9a-f]{64}\z/', $closed, $closedMatches)
            || !hash_equals($closedMatches[1], $matches[1])
        ) {
            throw self::unavailable();
        }

        return hash('sha256', 'restore:' . $configured . ':' . $matches[1] . ':' . $matches[2]);
    }

    /** Fail closed when external restore epoch state cannot be authenticated. */
    private static function unavailable(): RuntimeException
    {
        return new RuntimeException('Restore authentication epoch unavailable');
    }
}
