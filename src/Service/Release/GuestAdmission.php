<?php
declare(strict_types=1);

namespace App\Service\Release;

use App\Poc07\AtomicFile;
use App\Service\Deletion\MemberAdmission;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Http\Exception\ServiceUnavailableException;
use Closure;
use RuntimeException;
use Throwable;
use WorkbooksPrivateJson;

// Filesystem diagnostics can contain private paths.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class GuestAdmission
{
    private static ?Connection $active = null;
    private static ?string $activeDirectory = null;

    /**
     * Hold the permit through the entire operation, including response emission or command exit.
     *
     * @template T
     * @param \Cake\Database\Connection $db Configured application writer.
     * @param \Closure():T $work Admitted operation.
     * @return T
     */
    public static function run(Connection $db, Closure $work): mixed
    {
        if (self::$active === $db) {
            return $work();
        }
        ReleaseMode::requireGuestFixture();
        if (self::$active !== null || !MemberAdmission::isolatedDatabase($db)) {
            throw self::unavailable();
        }
        $socket = (string)getenv('DEV004_MYSQL_SOCKET');
        $directory = dirname($socket) . '/guest-release';
        $gate = self::lock($directory, exclusive: false);
        try {
            $fencePath = $directory . '/fence.json';
            try {
                [$fence] = WorkbooksPrivateJson::read($fencePath);
                if (
                    $fence === ['state' => 'CLOSED', 'reason' => 'closed']
                    || $fence === ['state' => 'CLOSED', 'reason' => 'admission-check']
                ) {
                    throw self::unavailable();
                }
                self::validate($directory, $fence, $db);
            } catch (Throwable $failure) {
                if (!$failure instanceof ServiceUnavailableException) {
                    self::writeClosed($directory, 'admission-check');
                }
                throw self::unavailable();
            }

            self::$active = $db;
            self::$activeDirectory = $directory;
            try {
                return $work();
            } finally {
                self::$activeDirectory = null;
                self::$active = null;
            }
        } finally {
            fclose($gate);
        }
    }

    /** Close immediately upon finding legacy data while processing a permitted request. */
    public static function closeForData(): never
    {
        if (self::$activeDirectory !== null) {
            self::writeClosed(self::$activeDirectory, 'admission-check');
        }
        throw self::unavailable();
    }

    /** Confirm the caller already holds the permit on the same writer. */
    public static function requirePermit(Connection $db): void
    {
        if (self::$active !== $db) {
            throw self::unavailable();
        }
    }

    /**
     * Close before waiting for extant users. GUEST03 supplies authorization and the outer deploy lock.
     *
     * @template T
     * @param string $directory Provisioned, private state directory.
     * @param \Closure():T $work Authorized closed maintenance operation.
     * @return T
     */
    public static function closeAndDrain(string $directory, Closure $work): mixed
    {
        if (self::$active !== null) {
            throw self::unavailable();
        }
        WorkbooksPrivateJson::directory($directory);
        self::writeClosed($directory, 'closed');
        $gate = self::lock($directory, exclusive: true);
        try {
            [$fence] = WorkbooksPrivateJson::read($directory . '/fence.json');
            if (($fence['state'] ?? null) !== 'CLOSED') {
                throw self::unavailable();
            }

            return $work();
        } finally {
            fclose($gate);
        }
    }

    /**
     * Bind the release record to the independently identified database and the current configuration.
     *
     * @param array<string,string> $fence Open fence record.
     */
    private static function validate(string $directory, array $fence, Connection $db): void
    {
        [$lifecycle, $digest] = WorkbooksPrivateJson::read($directory . '/lifecycle.json');
        [$witness] = WorkbooksPrivateJson::read($directory . '/lifecycle-witness.json');
        $generation = $lifecycle['generation'] ?? '';
        $settings = self::fixtureSettings();
        $writer = $db->getWriteDriver();
        $reader = $db->getReadDriver();
        if (!$writer instanceof Mysql || !$reader instanceof Mysql) {
            throw new RuntimeException('Guest database unavailable.');
        }
        $identity = self::fixtureIdentity($writer);
        if ($reader !== $writer && $identity !== self::fixtureIdentity($reader)) {
            throw new RuntimeException('Guest database identity mismatch.');
        }
        self::matchFields($lifecycle, [
            'environment' => 'dev004-isolated', 'state' => 'guest-only', 'generation' => $generation,
            'bootstrap' => $lifecycle['bootstrap'] ?? '', 'lineage' => $lifecycle['lineage'] ?? '',
            'database' => $identity, 'schema' => GuestDataInventory::schema($writer),
        ]);
        foreach (['generation', 'bootstrap', 'lineage'] as $key) {
            if (!preg_match('/\A[0-9a-f]{64}\z/', $lifecycle[$key])) {
                throw new RuntimeException('Guest lifecycle unavailable.');
            }
        }
        self::matchFields($witness, [
            'environment' => 'dev004-isolated', 'generation' => $generation, 'lifecycle' => $digest,
        ]);
        self::matchFields($fence, [
            'state' => 'OPEN', 'environment' => 'dev004-isolated', 'mode' => 'guest', 'generation' => $generation,
            'sha' => $settings['sha'], 'settings' => $settings['digest'], 'database' => $identity,
            'lifecycle' => $digest,
        ]);

        self::verifyMedia();
        GuestDataInventory::check($writer);
        // CLOSED can be recorded without waiting for shared permits already in flight.
        [$latest] = WorkbooksPrivateJson::read($directory . '/fence.json');
        if ($latest !== $fence) {
            throw new RuntimeException('Guest fence changed.');
        }
    }

    /**
     * Match every field, independent of JSON key order.
     *
     * @param array<string,string> $actual Stored fields.
     * @param array<string,string> $expected Expected values.
     */
    private static function matchFields(array $actual, array $expected): void
    {
        ksort($actual, SORT_STRING);
        ksort($expected, SORT_STRING);
        if ($actual !== $expected) {
            throw new RuntimeException('Guest admission record mismatch.');
        }
    }

    /** @return array{sha:string,digest:string} Runtime fixture identity. */
    public static function fixtureSettings(): array
    {
        $sha = (string)getenv('APP_RELEASE_FIXTURE_SHA');
        if (
            !preg_match('/\A[0-9a-f]{40}\z/', $sha) || Configure::read('Contact.inboxWriter') !== null
            || MemberAdmission::drainRequired() || Configure::read('Analytics.measurementId')
            || Configure::read('Materials.campaigns')
        ) {
            throw new RuntimeException('Guest application configuration mismatch.');
        }
        $bindings = [];
        foreach (
            [
            'MEMBER_GOOGLE_CLIENT_ID', 'MEMBER_GOOGLE_CLIENT_SECRET', 'MEMBER_GOOGLE_CALLBACK_URL',
            'OPERATIONS_NOTIFICATION_TO', 'OPERATIONS_NOTIFICATION_FROM', 'EMAIL_TRANSPORT_DEFAULT_URL',
            'WITHDRAWAL_FINALIZATION', 'MEMBER_LOGIN_SESSION_BASE', 'POC_GOOGLE_CLIENT_ID',
            'POC_GOOGLE_CLIENT_SECRET', 'POC_GOOGLE_CALLBACK_URL', 'POC_GOOGLE_OIDC_ENABLED',
            ] as $key
        ) {
            $allowed = $key === 'POC_GOOGLE_OIDC_ENABLED' ? [false, '', '0'] : [false, ''];
            foreach ([getenv($key), $_SERVER[$key] ?? false, $_ENV[$key] ?? false] as $value) {
                if (!in_array($value, $allowed, true)) {
                    throw new RuntimeException('Guest application configuration mismatch.');
                }
            }
        }
        foreach (
            ['DEV004_MYSQL_SOCKET', 'SECURITY_SALT', 'LEARNING_SESSION_EPOCH', 'OPERATION_CONTEXT_EPOCH',
            'OPERATION_CONTEXT_KEYS', 'OPERATION_CONTEXT_ACTIVE_KEY', 'APP_GUEST_TERMS_SHA256',
            'APP_GUEST_PRIVACY_SHA256', 'APP_FULL_BASE_URL', 'QUESTION_MEDIA_ROOT', 'QUALITY_APPROVED_RULES'] as $key
        ) {
            $bindings[$key] = getenv($key);
        }

        return ['sha' => $sha, 'digest' => hash('sha256', serialize($bindings))];
    }

    /** Identify the socket-only fixture without selecting any business row. */
    public static function fixtureIdentity(Mysql $driver): string
    {
        $row = $driver->execute('SELECT /*+ MAX_EXECUTION_TIME(2000) */ DATABASE(), @@server_uuid,
            CURRENT_USER(), @@skip_networking, @@session.time_zone')->fetch('num');
        if (
            !$row || $row[0] !== 'dev004_sandbox'
            || !in_array($row[2], ['dev004_sandbox@localhost', 'dev004_sandbox@%'], true)
            || (int)$row[3] !== 1 || !in_array($row[4], ['UTC', '+00:00'], true)
        ) {
            throw new RuntimeException('Guest database identity mismatch.');
        }

        return hash('sha256', serialize([$row[0], $row[1], $row[2]]));
    }

    /** Known legacy namespaces must be empty. Full medium and provenance checks belong to GUEST03. */
    private static function verifyMedia(): void
    {
        $sessions = rtrim(TMP, '/') . '/sessions';
        clearstatcache(true, $sessions);
        $names = @scandir($sessions);
        if (
            realpath($sessions) !== $sessions || $names === false
            || array_diff($names, ['.', '..', 'guest-practice', 'guest-operation-issuance', 'operation-issuance'])
        ) {
            throw new RuntimeException('Guest session storage unavailable.');
        }
        foreach (array_intersect($names, ['guest-practice', 'guest-operation-issuance']) as $name) {
            WorkbooksPrivateJson::directory("$sessions/$name", writable: false);
        }
        $temporary = @scandir(TMP);
        if ($temporary === false) {
            throw new RuntimeException('Guest session storage unavailable.');
        }
        foreach (
            [
            TMP . 'member-login' => in_array('member-login', $temporary, true),
            "$sessions/operation-issuance" => in_array('operation-issuance', $names, true),
            ] as $path => $exists
        ) {
            if ($exists) {
                WorkbooksPrivateJson::directory($path);
                if (@scandir($path) !== ['.', '..']) {
                    throw new RuntimeException('Legacy guest session storage is not empty.');
                }
            }
        }
    }

    /**
     * @param bool $exclusive Lock for maintenance when true.
     * @return resource
     */
    private static function lock(string $directory, bool $exclusive)
    {
        WorkbooksPrivateJson::directory($directory);
        $gate = WorkbooksPrivateJson::open($directory . '/gate');
        $deadline = hrtime(true) + 5_000_000_000;
        do {
            if (@flock($gate, ($exclusive ? LOCK_EX : LOCK_SH) | LOCK_NB)) {
                return $gate;
            }
            usleep(10000);
        } while (hrtime(true) < $deadline);
        fclose($gate);
        throw self::unavailable();
    }

    /** Publish a non-identifying CLOSED record without waiting for active readers. */
    private static function writeClosed(string $directory, string $reason): void
    {
        AtomicFile::replace($directory . '/fence.json', json_encode([
            'state' => 'CLOSED', 'reason' => $reason,
        ], JSON_THROW_ON_ERROR));
    }

    /** Return the same response reason for all unavailable publication states. */
    private static function unavailable(): ServiceUnavailableException
    {
        return new ServiceUnavailableException('Release admission unavailable.');
    }
}
