<?php
declare(strict_types=1);

namespace App\Service\Account;

use App\Poc\GoogleOidc;
use App\Poc07\AtomicFile;
use App\Service\Deletion\IsolatedRestoreFence;
use App\Service\Deletion\MemberAdmission;
use App\Service\Release\ReleaseMode;
use Cake\Http\Session;
use Closure;
use RuntimeException;
use Throwable;

// Filesystem diagnostics can contain session identifiers.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class LoginSessionFiles
{
    public const COOKIE = 'cw_member_login';
    public const TIMEOUT_MINUTES = 10;

    /** Resolve the dedicated native-file namespace only. */
    public static function directory(): string
    {
        ReleaseMode::requireMember();
        $base = getenv('MEMBER_LOGIN_SESSION_BASE');
        $parent = realpath($base === false ? TMP : $base);
        if ($parent === false) {
            throw self::unavailable();
        }
        $path = $parent . '/member-login';
        if (realpath($path) !== $path || !is_dir($path) || ((int)@fileperms($path) & 0777) !== 0700) {
            throw self::unavailable();
        }

        return $path;
    }

    /**
     * Keep the directory permit across native session close, renew and response rendering.
     *
     * @template T
     * @param \Cake\Http\Session $session Request session.
     * @param \Closure():T $work Login request.
     * @return T
     */
    public static function request(Session $session, Closure $work): mixed
    {
        ReleaseMode::requireMember();
        $base = getenv('MEMBER_LOGIN_SESSION_BASE');
        $parent = realpath($base === false ? TMP : $base);
        if ($parent === false) {
            throw self::unavailable();
        }
        if (!MemberAdmission::required() && !is_dir($parent . '/member-login')) {
            @mkdir($parent . '/member-login', 0700);
        }

        return self::locked(LOCK_SH, static function () use ($session, $work) {
            try {
                return $work();
            } finally {
                $session->close();
            }
        });
    }

    /**
     * Remove proven expired or invalidated login state under an exclusive namespace permit.
     *
     * @param int $now Current Unix time, using the same clock as normal login expiration.
     * @param string|null $generation Authorized registration generation, when operating on a withdrawal.
     * @param int|null $flow Latest authenticated J01 generation.
     * @return string Cleanup result with no identifiers.
     */
    public static function purge(int $now, ?string $generation = null, ?int $flow = null): string
    {
        try {
            self::directory();
        } catch (MemberAuthException) {
            return 'unknown';
        }
        try {
            return self::locked(LOCK_EX, static function () use ($now, $generation, $flow): string {
                $dir = self::directory();
                $entries = @scandir($dir);
                if ($entries === false) {
                    return 'unknown';
                }
                $removed = false;
                $invalid = false;
                $failed = false;
                foreach ($entries as $entry) {
                    if (!preg_match('/\Asess_[a-zA-Z0-9,-]{1,256}\z/', $entry)) {
                        if ($entry !== '.' && $entry !== '..') {
                            $invalid = true;
                        }
                        continue;
                    }
                    $path = $dir . '/' . $entry;
                    try {
                        $eligible = self::eligible($path, $now, $generation, $flow);
                    } catch (Throwable) {
                        $invalid = true;
                        continue;
                    }
                    if (!$eligible) {
                        continue;
                    }
                    if (!@unlink($path)) {
                        $failed = true;
                        continue;
                    }
                    clearstatcache(true, $path);
                    if (@lstat($path) !== false) {
                        $invalid = true;
                    }
                    $removed = true;
                }
                AtomicFile::syncDirectory($dir);

                return $invalid ? 'unknown' : ($failed ? 'failed' : ($removed ? 'erased' : 'absent'));
            });
        } catch (MemberAuthException) {
            return 'pending';
        } catch (Throwable) {
            return 'unknown';
        }
    }

    /** Physically remove every member OAuth, pending-consent and authentication session. */
    public static function purgeAllForRestore(): string
    {
        try {
            self::directory();

            return self::locked(LOCK_EX, static function (): string {
                $directory = self::directory();
                $entries = @scandir($directory);
                if ($entries === false) {
                    return 'unknown';
                }
                $failed = false;
                $invalid = false;
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }
                    if (!preg_match('/\Asess_[a-zA-Z0-9,-]{1,256}\z/', $entry)) {
                        $invalid = true;
                        continue;
                    }
                    $path = $directory . '/' . $entry;
                    $stat = @lstat($path);
                    if ($stat === false || ($stat['mode'] & 0170077) !== 0100000 || $stat['nlink'] !== 1) {
                        $invalid = true;
                        continue;
                    }
                    if (!@unlink($path)) {
                        $failed = true;
                        continue;
                    }
                    clearstatcache(true, $path);
                    if (@lstat($path) !== false) {
                        $invalid = true;
                    }
                }
                AtomicFile::syncDirectory($directory);

                return $invalid ? 'unknown' : ($failed ? 'failed' : 'erased');
            });
        } catch (MemberAuthException) {
            return 'pending';
        } catch (Throwable) {
            return 'unknown';
        }
    }

    /** Confirm that the fenced restore left no OAuth or pending-consent session files. */
    public static function restoreIsEmpty(IsolatedRestoreFence $fence, int $generation): bool
    {
        MemberAdmission::requireClosedRestore($fence, $generation);

        return self::locked(LOCK_EX, static function () use ($fence, $generation): bool {
            MemberAdmission::requireClosedRestore($fence, $generation);
            $entries = @scandir(self::directory());

            return is_array($entries) && array_diff($entries, ['.', '..']) === [];
        });
    }

    /** Read a native session without instantiating any classes or emitting contents. */
    private static function eligible(string $path, int $now, ?string $generation, ?int $flow): bool
    {
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1) {
            throw new RuntimeException('Unverifiable login session');
        }
        $raw = @file_get_contents($path);
        $data = $raw === '' ? [] : (is_string($raw) ? @unserialize($raw, ['allowed_classes' => false]) : false);
        if (
            !is_array($data) || ($raw !== '' && serialize($data) !== $raw)
            || array_diff(array_keys($data), [
                'Config', 'transaction', 'profile', 'attempts', 'notice', 'displayedPolicies',
            ])
        ) {
            throw new RuntimeException('Unverifiable login session');
        }
        $last = $data['Config']['time'] ?? $stat['mtime'];
        $transaction = $data['transaction'] ?? null;
        $profile = $data['profile'] ?? null;
        if (
            !is_int($last) || $last > $now
            || ($transaction !== null && (!is_array($transaction) || !is_int($transaction['startedAt'] ?? null)
                || !array_key_exists('browserGeneration', $transaction)
                || !self::validGeneration($transaction['browserGeneration'])))
            || ($profile !== null && (!is_array($profile) || !is_int($profile['expires'] ?? null)
                || !array_key_exists('generation', $profile) || !array_key_exists('browserGeneration', $profile)
                || !self::validGeneration($profile['generation'])
                || !self::validGeneration($profile['browserGeneration'])
                || !is_int($profile['flow'] ?? null) || $profile['flow'] < 0))
        ) {
            throw new RuntimeException('Unverifiable login session');
        }
        if (
            $generation !== null && in_array($generation, [
            $transaction['browserGeneration'] ?? null, $profile['browserGeneration'] ?? null,
            $profile['generation'] ?? null,
            ], true)
        ) {
            return true;
        }
        if ($profile !== null && $profile['generation'] === null && $flow !== null && $profile['flow'] < $flow) {
            return true;
        }
        if ($now - $last > self::TIMEOUT_MINUTES * 60) {
            return true;
        }

        return ($transaction !== null || $profile !== null)
            && ($transaction === null || $now - $transaction['startedAt'] >= GoogleOidc::LIFETIME)
            && ($profile === null || $now >= $profile['expires']);
    }

    /** A known binding must have the same format as a member registration generation. */
    private static function validGeneration(mixed $generation): bool
    {
        return $generation === null || (is_string($generation)
            && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $generation) === 1);
    }

    /**
     * Use a stable directory inode so the scanner never unlinks a native session held by a worker.
     *
     * @template T
     * @param \LOCK_SH|\LOCK_EX $mode Lock mode.
     * @param \Closure():T $work Protected operation.
     * @return T
     */
    private static function locked(int $mode, Closure $work): mixed
    {
        $handle = @fopen(self::directory(), 'rb');
        if ($handle === false) {
            throw self::unavailable();
        }
        try {
            $deadline = hrtime(true) + 2_000_000_000;
            do {
                if (@flock($handle, $mode | LOCK_NB)) {
                    return $work();
                }
                usleep(10000);
            } while (hrtime(true) < $deadline);

            throw self::unavailable();
        } finally {
            fclose($handle);
        }
    }

    /** Return a content-free storage failure. */
    private static function unavailable(): MemberAuthException
    {
        return new MemberAuthException(MemberAuthStatus::StorageUnavailable);
    }
}
