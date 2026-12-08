<?php
declare(strict_types=1);

namespace App\Service\Practice;

use App\Service\Deletion\IsolatedRestoreEpoch;
use App\Service\Release\GuestAdmission;
use App\Service\Release\ReleaseMode;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\GoneException;
use Cake\Http\Exception\HttpException;
use Cake\Http\Exception\ServiceUnavailableException;
use Cake\Http\ServerRequest;
use Cake\Http\Session;
use Cake\Utility\Security;
use Cake\Utility\Text;
use RuntimeException;
use Throwable;

final class GuestStore implements PracticeStore
{
    public const COOKIE = 'cw_guest';
    private const KEY = 'GuestLearning';
    private const MIGRATION_KEY = 'GuestMigration';
    private const SCHEMA = 1;
    private const COOKIE_SECONDS = 691200;
    private const IDLE_SECONDS = 86400;
    private const ABSOLUTE_SECONDS = 604800;
    private const GC_SECONDS = self::COOKIE_SECONDS + 86400;
    private const DIRECTORY = TMP . 'sessions' . DIRECTORY_SEPARATOR . 'guest-practice';

    private ?Session $session = null;
    private ?GuestSessionFiles $files = null;
    private bool $writing = false;

    /**
     * @var array<string,mixed>
     */
    private array $originalLearning = [];

    /**
     * @var array<string, string>
     */
    private array $originalSettings = [];
    private string $originalId = '';

    /**
     * @var array<string, mixed>|null
     */
    private ?array $originalData = null;

    /**
     * Accept the request carrying the independent guest identity.
     *
     * @param \Cake\Http\ServerRequest $request Current application request.
     */
    public function __construct(private ServerRequest $request, private ?OperationContext $operations = null)
    {
    }

    /** Issue a browser identity for a form without opening a learning session. */
    public static function forForm(ServerRequest $request): string
    {
        $cookie = self::identity($request->getCookie(self::COOKIE));
        if ($cookie !== null) {
            return self::actor($cookie);
        }

        $expires = time() + self::COOKIE_SECONDS;
        $body = bin2hex(random_bytes(32)) . '.' . $expires;
        $cookie = $body . '.' . self::sign('identity', $body);
        self::sendCookie($request, $cookie, $expires);

        return self::actor($cookie);
    }

    /** Return the authenticated browser binding only when a valid guest identity exists. */
    public static function boundActor(mixed $cookie): ?string
    {
        return self::identity($cookie) === null ? null : self::actor($cookie);
    }

    /**
     * Bind the operation context to the authenticated browser identity.
     *
     * @param mixed $cookie Guest identity cookie.
     * @return string
     */
    public static function actor(mixed $cookie): string
    {
        return self::sign('actor', self::identity($cookie) ?? '');
    }

    /**
     * Verify the browser identity and its expiration.
     *
     * @param mixed $cookie Guest identity cookie.
     * @return string|null
     */
    private static function identity(mixed $cookie): ?string
    {
        if (
            !is_string($cookie) || !preg_match('/\A([0-9a-f]{64}\.[0-9]{10})\.([0-9a-f]{64})\z/', $cookie, $matches)
            || !hash_equals(self::sign('identity', $matches[1]), $matches[2])
            || (int)substr($matches[1], 65) <= time()
        ) {
            return null;
        }

        return $cookie;
    }

    /**
     * Scope each signature to its purpose.
     *
     * @param string $purpose Purpose.
     * @param string $input Submitted operation fields.
     * @return string
     */
    private static function sign(string $purpose, string $input): string
    {
        $epoch = getenv('LEARNING_SESSION_EPOCH');
        $epoch = IsolatedRestoreEpoch::effective(is_string($epoch) ? $epoch : '');
        $namespace = $epoch !== '' ? 'restored:' . $epoch . ':' : '';

        return hash_hmac('sha256', $namespace . 'guest-practice:' . $purpose . ':' . $input, Security::getSalt());
    }

    /**
     * Issue or expire the browser identity.
     *
     * @param \Cake\Http\ServerRequest $request Current application request.
     * @param string $value Untrusted parameter.
     * @param int $expires Expires.
     * @return void
     */
    private static function sendCookie(ServerRequest $request, string $value, int $expires): void
    {
        setcookie(self::COOKIE, $value, [
            'expires' => $expires, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => $request->getUri()->getScheme() === 'https',
        ]);
    }

    /**
     * @param bool $create Allow a new guest session.
     * @param bool $expire Persist a tombstone for expired sessions.
     * @param array<string,mixed> $scope Storage scope and guest cookie handling.
     * @return array<string,mixed>|null
     */
    public function open(bool $create = false, bool $expire = true, array $scope = []): ?array
    {
        if (!empty($scope['migration'])) {
            ReleaseMode::requireMember();
        }
        $cookie = self::identity($this->request->getCookie(self::COOKIE));
        if ($cookie === null) {
            if ($create) {
                throw new ForbiddenException('演習画面を開き直してください。');
            }

            return null;
        }

        // The native identifier is derived exclusively from an authenticated, server-issued cookie.
        $id = self::sign('native-session', $cookie);
        $directory = self::DIRECTORY;
        if (!$create && !is_file($directory . DIRECTORY_SEPARATOR . 'sess_' . $id)) {
            return null;
        }
        if (!is_dir($directory)) {
            set_error_handler(static fn(): bool => true, E_WARNING);
            try {
                if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
                    throw new ServiceUnavailableException('ゲスト学習データの保存先を利用できません。');
                }
            } finally {
                restore_error_handler();
            }
        }
        $session = $this->startSession($id, $scope);
        try {
            self::requireGuestPayload($session->read());
        } catch (Throwable $failure) {
            $this->abort();
            throw $failure;
        }
        $cookieExpires = (int)substr($cookie, 65, 10);
        // A waiter may outlive its cookie while maintenance holds the bucket.
        if ($cookieExpires <= time()) {
            $this->abort();
            if ($create) {
                throw new ForbiddenException('演習画面を開き直してください。');
            }

            return null;
        }

        $this->writing = $scope['write'] ?? false;
        if ($this->writing) {
            try {
                ($this->operations ?? throw new ForbiddenException())->checkWrite($scope['operation'] ?? null);
            } catch (Throwable $failure) {
                $this->abort();
                throw $failure;
            }
        }
        $now = time();
        $data = $session->read(self::KEY);
        if ($data === null && $create) {
            return [
                'source_id' => bin2hex(random_bytes(32)),
                'schema_version' => self::SCHEMA, 'created_at' => $now, 'activity_at' => $now,
                'sessions' => [], 'operations' => [], 'bookmarks' => [], 'preferences' => [],
            ];
        }
        if ($data === null) {
            $this->abort();

            return null;
        }
        $deadline = self::deadline($data);
        if ($deadline === null || $now >= $deadline) {
            if (!$expire) {
                $this->abort();
                if ($scope['clearExpiredCookie'] ?? false) {
                    self::sendCookie($this->request, '', 1);
                }
                throw new GoneException('ゲスト学習データの期限が切れたか、保存形式が更新されました。');
            }
            // Keep a tombstone until the browser identity expires. An in-flight request may still have the old cookie.
            try {
                if ($session->read() !== [self::KEY => ['expired' => true, 'purge_at' => $cookieExpires]]) {
                    $this->replaceWithTombstone($cookieExpires);
                }
                self::sendCookie($this->request, '', 1);
            } finally {
                $this->abort();
            }
            throw new GoneException('ゲスト学習データの期限が切れたか、保存形式が更新されました。');
        }

        return $this->originalLearning = $data;
    }

    /**
     * Inspect guest records under the same bucket locks used for learning and migration.
     *
     * @return array{records:int, pending:int, failed:int}
     */
    public static function purgeExpired(bool $apply): array
    {
        $result = ['records' => 0, 'pending' => 0, 'failed' => 0];
        if (!file_exists(self::DIRECTORY) && !is_link(self::DIRECTORY)) {
            return $result;
        }

        $store = new self(new ServerRequest());
        foreach (GuestSessionFiles::sessionIds(self::DIRECTORY) as $id) {
            try {
                if ($store->purgeRecord($id, $apply)) {
                    $result['records']++;
                }
            } catch (Throwable) {
                $result['failed']++;
            } finally {
                $store->abort();
            }
        }
        if ($apply) {
            $result['pending'] = (new GuestSessionFiles(self::DIRECTORY, ''))->gc(self::GC_SECONDS);
        }

        return $result;
    }

    /** Check the record and, if requested, retire it before releasing its lock. */
    private function purgeRecord(string $id, bool $apply): bool
    {
        $session = $this->startSession($id, maintenance: true);
        $payload = $session->read();
        self::requireGuestPayload($payload);
        $data = $session->read(self::KEY);
        $now = time();
        if (!$payload) {
            return false;
        }
        if (is_array($data) && ($data['expired'] ?? null) === true && !isset($data['schema_version'])) {
            // Legacy tombstones have no identity deadline. Bound it from this sweep.
            $purgeAt = $data['purge_at'] ?? $now + self::COOKIE_SECONDS;
            if (!is_int($purgeAt) || $purgeAt <= 0) {
                throw new RuntimeException('Invalid guest tombstone deadline.');
            }
            if ($now < $purgeAt && $payload === [self::KEY => ['expired' => true, 'purge_at' => $purgeAt]]) {
                return false;
            }
        } else {
            $deadline = self::deadline($data);
            if ($deadline === null) {
                throw new RuntimeException('Unknown guest session record.');
            }
            if ($now < $deadline) {
                return false;
            }
            // The cookie was issued no later than the creation of the learning record.
            $purgeAt = $data['created_at'] + self::COOKIE_SECONDS;
        }
        if ($apply) {
            if ($now < $purgeAt) {
                $this->replaceWithTombstone($purgeAt, maintenance: true);
            } elseif (!$this->files?->remove($id)) {
                throw new RuntimeException('Guest session removal failed.');
            }
        }

        return true;
    }

    /**
     * Preserve legacy migration and unknown session payloads for investigation.
     *
     * @param array<string,mixed> $payload Current native session data.
     */
    private static function requireGuestPayload(array $payload): void
    {
        if (!ReleaseMode::guest()) {
            return;
        }
        // Cake's native session adds Config.time even with its own timeout disabled.
        $config = $payload['Config'] ?? null;
        if (
            array_diff_key($payload, [self::KEY => true, 'Config' => true])
            || ($config !== null && (!is_array($config) || array_keys($config) !== ['time']
                || !is_int($config['time'])))
        ) {
            GuestAdmission::closeForData();
        }
    }

    /** Return the first deadline from a recognized learning record. */
    private static function deadline(mixed $data): ?int
    {
        if (
            !is_array($data) || ($data['schema_version'] ?? null) !== self::SCHEMA
            || !is_int($data['created_at'] ?? null) || !is_int($data['activity_at'] ?? null)
            || $data['created_at'] <= 0 || $data['created_at'] > PHP_INT_MAX - self::COOKIE_SECONDS
            || $data['activity_at'] <= 0 || $data['activity_at'] > PHP_INT_MAX - self::IDLE_SECONDS
        ) {
            return null;
        }

        return min($data['created_at'] + self::ABSOLUTE_SECONDS, $data['activity_at'] + self::IDLE_SECONDS);
    }

    /** Atomically replace the entire native payload, including migration metadata. */
    private function replaceWithTombstone(int $purgeAt, bool $maintenance = false): void
    {
        $this->session?->clear();
        $this->session?->write(self::KEY, ['expired' => true, 'purge_at' => $purgeAt]);
        $this->commit($maintenance);
    }

    /** @param array<string,mixed> $scope Storage scope and guest cookie handling. */
    private function startSession(string $id, array $scope = [], bool $maintenance = false): Session
    {
        if (session_status() !== PHP_SESSION_NONE || ini_get('session.save_handler') === 'user') {
            throw new ServiceUnavailableException('ゲスト学習データを開けませんでした。');
        }

        $ini = [
            'session.name' => self::COOKIE,
            'session.save_handler' => 'files',
            'session.save_path' => self::DIRECTORY,
            'session.serialize_handler' => 'php',
            'session.cache_limiter' => '',
            'session.gc_maxlifetime' => self::GC_SECONDS,
            'session.gc_probability' => $maintenance ? 0 : 1,
            'session.gc_divisor' => 1000,
            'session.lazy_write' => 0,
            'session.use_cookies' => 0,
            'session.use_only_cookies' => 1,
            'session.use_trans_sid' => 0,
            'session.use_strict_mode' => 0,
        ];
        foreach (array_keys($ini) as $key) {
            $this->originalSettings[$key] = (string)ini_get($key);
        }
        $this->originalId = (string)session_id();
        $this->originalData = $_SESSION ?? null;
        set_error_handler(static function (): never {
            throw new RuntimeException('PHP Session open failed.');
        }, E_WARNING);
        try {
            $beforePublish = ($scope['write'] ?? false) && $this->operations !== null
                ? $this->operations->checkDeadline(...) : null;
            $this->files = new GuestSessionFiles(
                self::DIRECTORY,
                $id,
                $beforePublish,
                $scope['migration'] ?? false,
                $maintenance,
            );
            $this->session = new Session(['timeout' => 0, 'ini' => $ini, 'handler' => ['engine' => $this->files]]);
            $this->session->id($id);
            // CakePHP otherwise replaces the native session with an in-memory CLI session.
            if ($maintenance ? !session_start() : !$this->session->start()) {
                throw new RuntimeException();
            }
        } catch (Throwable) {
            $this->abort();
            throw new ServiceUnavailableException('ゲスト学習データを開けませんでした。');
        } finally {
            restore_error_handler();
        }

        return $this->session;
    }

    /** Detect migration candidates without writing or refreshing the guest session. */
    public function hasHistory(): bool
    {
        try {
            $data = $this->open(expire: false);

            return !empty($data['sessions']) || !empty($data['bookmarks']) || !empty($data['preferences']);
        } catch (GoneException) {
            return false;
        } finally {
            $this->abort();
        }
    }

    /** @param array<string, mixed> $data Learning data and receipts. */
    public function save(array $data, bool $touch = true): void
    {
        if (!$this->writing || $this->session === null) {
            throw new RuntimeException('Guest write session was not opened.');
        }
        if ($touch) {
            $data['activity_at'] = time();
        }
        $source = ReleaseMode::guest() ? null : ($this->migrationMetadata()['source_id'] ?? null);
        $data['source_id'] ??= $source ?? bin2hex(random_bytes(32));
        foreach (['bookmarks', 'preferences'] as $kind) {
            $versions = [];
            foreach ($data[$kind] as $id => $value) {
                $versions[$id] = ($this->originalLearning[$kind][$id] ?? null) === $value
                    ? ($data['item_revisions'][$kind][$id] ?? 'legacy') : Text::uuid();
            }
            $data['item_revisions'][$kind] = $versions;
        }
        $data['snapshot_id'] = Text::uuid();
        $this->session->write(self::KEY, $data);
        $this->close();
    }

    /** @return array<string,mixed> Preview metadata held under the native guest lock. */
    public function migrationMetadata(): array
    {
        ReleaseMode::requireMember();

        return $this->session?->read(self::MIGRATION_KEY) ?? [];
    }

    /**
     * @param array<string,mixed> $metadata Migration references, separate from learning data.
     * @param array<string,mixed>|null $remaining Learning data after confirmed migration.
     */
    public function saveMigration(array $metadata, ?array $remaining = null): void
    {
        ReleaseMode::requireMember();

        if ($this->session === null) {
            throw new RuntimeException('Guest migration session was not opened.');
        }
        $this->session->write(self::MIGRATION_KEY, $metadata);
        if ($remaining !== null) {
            $remaining['snapshot_id'] = Text::uuid();
            $this->session->write(self::KEY, $remaining);
        }
        $this->close();
    }

    /** Confirm the native write before emitting a success response. */
    public function close(): void
    {
        $this->commit(false);
    }

    /** Close the session through the entry point used to open it. */
    private function commit(bool $maintenance): void
    {
        set_error_handler(static function (): never {
            throw new RuntimeException('PHP Session write failed.');
        }, E_WARNING);
        try {
            $closed = $maintenance ? session_write_close() : $this->session?->close();
            if (!$closed || !$this->files?->written()) {
                throw new RuntimeException('The guest session payload was not committed.');
            }
        } catch (HttpException $exception) {
            $this->abort();
            throw $exception;
        } catch (Throwable) {
            $this->abort();
            throw new ServiceUnavailableException('学習データを保存できませんでした。同じ操作を再送してください。');
        } finally {
            restore_error_handler();
        }
    }

    /** Release the lock and restore the request's ordinary CakePHP session context. */
    public function abort(): void
    {
        if (!$this->originalSettings) {
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }
        $this->files?->release();
        foreach ($this->originalSettings as $key => $value) {
            ini_set($key, $value);
        }
        session_id($this->originalId);
        unset($_SESSION);
        if ($this->originalData !== null) {
            $_SESSION = $this->originalData;
        }
        $this->originalSettings = [];
        $this->session = null;
        $this->files = null;
        $this->writing = false;
    }
}
