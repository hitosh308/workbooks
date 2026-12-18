<?php
declare(strict_types=1);

namespace App\Service\Release;

use App\Poc07\AtomicFile;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Http\Exception\ServiceUnavailableException;
use Closure;
use RuntimeException;
use WorkbooksPrivateJson;

// Keep diagnostics from exposing private paths.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class ProductionGuest
{
    public const PRIVATE_ROOT = '/home/heibon-salaryman/.workbooks-private';
    public const DIRECTORY = self::PRIVATE_ROOT . '/guest-release';
    public const FIRST_SHA = 'd19d51229f3008a365a6ee0d8c61c6749484521a';

    /** Read the pinned lifecycle and the owner-signed operation-independent witness.
     *
     * @return array{array<string,string>,string,array<string,string>}
     */
    public static function lifecycle(): array
    {
        WorkbooksPrivateJson::directory(self::PRIVATE_ROOT);
        WorkbooksPrivateJson::directory(self::DIRECTORY);
        [$record, $digest] = WorkbooksPrivateJson::read(self::DIRECTORY . '/lifecycle.json');
        $profile = GuestDatabase::profile(self::DIRECTORY);
        if (
            ($record['environment'] ?? '') !== 'production' || ($record['state'] ?? '') !== 'guest-only'
            || ($record['first_sha'] ?? '') !== self::FIRST_SHA
            || ($record['database'] ?? '') !== GuestDatabase::digest($profile)
        ) {
            throw new RuntimeException('Production guest lifecycle is unavailable.');
        }
        foreach (['generation', 'bootstrap', 'lineage'] as $key) {
            self::requireDigest($record[$key] ?? '');
        }
        self::signed('witness', ['lifecycle' => $digest, 'generation' => $record['generation']], false);
        [, $initial] = WorkbooksPrivateJson::read(self::DIRECTORY . '/bootstrap-success.json');
        [, $started] = WorkbooksPrivateJson::read(self::PRIVATE_ROOT . '/bootstrap-started.json');
        [, $approved] = WorkbooksPrivateJson::read(self::PRIVATE_ROOT . '/bootstrap-approval.json');
        $lineage = self::lineage();
        if (
            !hash_equals($record['bootstrap'], hash('sha256', $initial . $started . $approved))
            || !hash_equals($record['lineage'], $lineage)
        ) {
            throw new RuntimeException('Production bootstrap provenance changed.');
        }

        return [$record, $digest, $profile];
    }

    /** Require owner evidence for closure, draining, legacy media and the history of the site. */
    public static function lineage(): string
    {
        [$records, $digest] = WorkbooksPrivateJson::read(self::DIRECTORY . '/lineage.json');
        foreach (['continuous_closure', 'drained', 'legacy_media', 'member_history', 'owner_acceptance'] as $field) {
            self::requireDigest($records[$field] ?? '');
        }

        return $digest;
    }

    /** A witness or a short-lived approval signed off-host by the owner.
     *
     * @param array<string,string> $expected Bound fields.
     * @return array<string,string>
     */
    public static function signed(string $operation, array $expected, bool $expires = true): array
    {
        [$fields] = WorkbooksPrivateJson::read(self::DIRECTORY . "/$operation.json");
        $sig = base64_decode($fields['signature'] ?? '', true);
        unset($fields['signature']);
        $keyFile = WorkbooksPrivateJson::open(self::DIRECTORY . '/owner-public.pem');
        try {
            $key = stream_get_contents($keyFile, 8193);
        } finally {
            fclose($keyFile);
        }
        if (
            !is_string($key) || strlen($key) > 8192
            || !hash_equals((string)getenv('APP_GUEST_OWNER_KEY_SHA256'), hash('sha256', $key))
            || $sig === false || ($fields['operation'] ?? '') !== $operation
            || ($fields['environment'] ?? '') !== 'production'
        ) {
            throw new RuntimeException('Production guest approval is unavailable.');
        }
        foreach ($expected as $name => $value) {
            if (($fields[$name] ?? null) !== $value) {
                throw new RuntimeException('Production guest approval does not match.');
            }
        }
        if ($expires) {
            $now = time();
            $limit = $fields['expires'] ?? '';
            if (!preg_match('/\A[0-9]{10}\z/', $limit) || (int)$limit <= $now || (int)$limit > $now + 86400) {
                throw new RuntimeException('Production guest approval expired.');
            }
        }
        ksort($fields, SORT_STRING);
        $data = json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (openssl_verify($data, $sig, $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw new RuntimeException('Production guest signature is invalid.');
        }

        return $fields;
    }

    /** Bind the fence to the exact private configuration, including the Cake local override. */
    public static function settings(): string
    {
        [$environment, $digest] = WorkbooksPrivateJson::read(self::PRIVATE_ROOT . '/environment.json');
        $handle = WorkbooksPrivateJson::open(WORKBOOKS_PRODUCTION_ROOT . '/config/app_local.php');
        try {
            $local = hash_init('sha256');
            hash_update_stream($local, $handle);
        } finally {
            fclose($handle);
        }
        if (
            !defined('WORKBOOKS_PRIVATE_RELEASE_DIGEST') || !ReleaseMode::productionGuest()
            || !hash_equals(WORKBOOKS_PRIVATE_RELEASE_DIGEST, $digest)
            || !preg_match('/\A[0-9a-f]{64}\z/', $environment['APP_GUEST_OWNER_KEY_SHA256'] ?? '')
        ) {
            throw new RuntimeException('Production guest configuration changed.');
        }

        return hash('sha256', $digest . hash_final($local));
    }

    /** Latest completed deployment and the fixed runtime checkout. */
    public static function deployedSha(): string
    {
        return self::deployedCheckoutSha(WORKBOOKS_PRODUCTION_ROOT, self::PRIVATE_ROOT);
    }

    /** Verify a successful deployment against the fixed main checkout. */
    public static function deployedCheckoutSha(string $root, string $private): string
    {
        WorkbooksPrivateJson::directory($private, writable: false);
        clearstatcache(true);
        if (file_exists($private . '/deployment.json') || is_link($private . '/deployment.json')) {
            throw new RuntimeException('Deployment is unfinished.');
        }
        [$record] = WorkbooksPrivateJson::read($private . '/success.json');
        $sha = $record['commit'] ?? '';
        if (!preg_match('/\A[0-9a-f]{40}\z/', $sha) || $sha !== self::checkoutSha($root)) {
            throw new RuntimeException('Deployed SHA is unavailable.');
        }

        return $sha;
    }

    /** Read the fixed main branch without launching Git in a web worker. */
    private static function checkoutSha(string $root): string
    {
        $git = $root . '/.git';
        if (realpath($git) !== $git || @file_get_contents($git . '/HEAD', length: 128) !== "ref: refs/heads/main\n") {
            throw new RuntimeException('Production checkout is unavailable.');
        }
        $main = $git . '/refs/heads/main';
        clearstatcache(true, $main);
        if (file_exists($main) || is_link($main)) {
            return realpath($main) === $main ? trim((string)@file_get_contents($main, length: 82)) : '';
        }
        $packed = @file_get_contents($git . '/packed-refs', length: 1048576);

        return is_string($packed) && preg_match('/^([0-9a-f]{40}) refs\/heads\/main$/m', $packed, $match)
            ? $match[1] : '';
    }

    /** Validate application identity and the current DB before serving or checking a closed window.
     *
     * @return array{array<string,string>,string,list<string>}
     */
    public static function validate(Connection $db, bool $baseline = false): array
    {
        [$life, $digest, $profile] = self::lifecycle();
        GuestAdmission::verifyMedia(WORKBOOKS_PRODUCTION_ROOT . '/tmp/');
        $version = GuestDatabase::verify($db, $profile);
        $writer = $db->getWriteDriver();
        if (!$writer instanceof Mysql) {
            throw new RuntimeException('Production guest database is unavailable.');
        }
        $history = GuestSchema::verify($writer, $version, $baseline);
        GuestDataInventory::check($writer, history: false);

        return [$life, $digest, $history];
    }

    /** Fail closed before routing any asset or PHP application entry.
     *
     * @param array<string,string> $fence Current release fence.
     */
    public static function admit(Connection $db, array $fence): void
    {
        $state = $fence['state'] ?? '';
        if ($state !== 'OPEN' && ($state !== 'CLOSED' || PHP_SAPI === 'cli' || empty($_SERVER['REMOTE_USER']))) {
            throw new ServiceUnavailableException('Release admission unavailable.');
        }
        $sha = self::deployedSha();
        $settings = self::settings();
        [$life, $digest] = self::validate($db);
        $fields = [
            'fence' => $fence['fence'] ?? '', 'generation' => $life['generation'], 'lifecycle' => $digest,
            'sha' => $sha, 'settings' => $settings, 'database' => $life['database'],
        ];
        self::requireDigest($fields['fence']);
        if ($state === 'CLOSED') {
            try {
                self::signed('smoke', $fields + ['owner' => $_SERVER['REMOTE_USER']]);
            } catch (RuntimeException) {
                throw new ServiceUnavailableException('Release admission unavailable.');
            }

            return;
        }
        $expected = $fields + ['state' => 'OPEN', 'environment' => 'production', 'mode' => 'guest'];
        if (count($fence) !== count($expected) || array_diff_assoc($expected, $fence)) {
            throw new RuntimeException('Production guest open fence changed.');
        }
    }

    /** Execute an atomic fence transition, independent of admission draining.
     *
     * @return array<string,string>
     */
    public static function transition(Closure $change): array
    {
        WorkbooksPrivateJson::directory(self::DIRECTORY);
        $lock = WorkbooksPrivateJson::open(self::DIRECTORY . '/fence-transition');
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Production guest fence is unavailable.');
            }
            $path = self::DIRECTORY . '/fence.json';
            try {
                [$current] = WorkbooksPrivateJson::read($path);
            } catch (RuntimeException) {
                $current = [];
            }
            $next = $change($current);
            AtomicFile::replace($path, json_encode($next, JSON_THROW_ON_ERROR));

            return $next;
        } finally {
            fclose($lock);
        }
    }

    /** Close without waiting for requests or deploy.lock, invalidating prior window approvals.
     *
     * @return array<string,string>
     */
    public static function close(string $reason): array
    {
        return self::transition(static fn(): array => [
            'state' => 'CLOSED', 'fence' => bin2hex(random_bytes(32)), 'reason' => $reason,
        ]);
    }

    /**
     * Reject a missing or malformed SHA-256 digest.
     */
    public static function requireDigest(string $value): void
    {
        if (!preg_match('/\A[0-9a-f]{64}\z/', $value)) {
            throw new RuntimeException('Production guest record is unavailable.');
        }
    }
}
