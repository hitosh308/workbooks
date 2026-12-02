<?php
declare(strict_types=1);

namespace App\Poc02;

use Cake\Core\Configure;
use FilesystemIterator;
use JsonException;
use SplFileInfo;
use stdClass;

// File-system warnings can expose storage paths. Check results and return generic errors.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class SessionStore
{
    public const SUBJECTS = ['sample-a', 'sample-b'];

    private string $directory;

    /**
     * Select a private directory for this session kind.
     */
    public function __construct(string $root, private readonly SessionKind $kind)
    {
        $this->directory = $root . DIRECTORY_SEPARATOR . $kind->value;
    }

    /**
     * Resolve the PoC storage directory.
     */
    public static function forKind(SessionKind $kind): self
    {
        return new self(Configure::read('Poc02.storage', TMP . 'poc02-sessions'), $kind);
    }

    /**
     * Serialize changes and expiration checks for one session kind.
     */
    public function locked(callable $work): mixed
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new SessionStorageError('STORAGE_UNAVAILABLE');
        }
        $lock = @fopen($this->directory . '/.lock', 'c');
        if ($lock === false) {
            throw new SessionStorageError('STORAGE_UNAVAILABLE');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new SessionStorageError('STORAGE_UNAVAILABLE');
            }

            return $work();
        } finally {
            fclose($lock);
        }
    }

    /**
     * Load one record while holding the kind lock.
     *
     * @return array<string, mixed>|null
     */
    public function read(string $key): ?array
    {
        $name = $key . '.json';
        $path = $this->directory . '/' . $name;
        clearstatcache(true, $path);
        $entries = @scandir($this->directory);
        if ($entries === false) {
            throw new SessionStorageError('STORAGE_UNAVAILABLE');
        }
        if (!in_array($name, $entries, true)) {
            return null;
        }
        if (!is_file($path) || is_link($path)) {
            throw new SessionStorageError('STORAGE_UNAVAILABLE');
        }
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new SessionStorageError('STORAGE_UNAVAILABLE');
        }
        try {
            $decoded = json_decode($contents, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new SessionStorageError('INVALID_JSON');
        }
        if ($decoded === null) {
            throw new SessionStorageError('JSON_NULL');
        }
        if (!$decoded instanceof stdClass) {
            throw new SessionStorageError('INVALID_RECORD_TYPE');
        }

        $record = get_object_vars($decoded);
        $this->validate($record, str_starts_with($key, 'account-'));

        return $record;
    }

    /** @param array<string,mixed> $record Stored data. */
    private function validate(array $record, bool $account): void
    {
        $types = $account ? ['generation' => 'string', 'disabled' => 'bool']
            : ['created' => 'int', 'seen' => 'int', 'expires' => 'int'];
        if (!$account) {
            $types += $this->kind === SessionKind::Guest
                ? ['payload' => 'string', 'revision' => 'int', 'notice' => 'bool']
                : ['generation' => 'string', 'subject' => 'string'];
        }
        foreach ($types as $key => $type) {
            if (!array_key_exists($key, $record)) {
                throw new SessionStorageError('MISSING_FIELD');
            }
            if (get_debug_type($record[$key]) !== $type) {
                throw new SessionStorageError('INVALID_FIELD_TYPE');
            }
        }
        if (
            !$account && ($record['created'] < 0 || $record['seen'] < $record['created']
            || $record['expires'] <= $record['seen']
            || $record['expires'] - $record['created'] !== $this->kind->maximum())
        ) {
            throw new SessionStorageError('INVALID_TIMES');
        }
        if (isset($record['generation']) && !preg_match('/\A[0-9a-f]{32}\z/', $record['generation'])) {
            throw new SessionStorageError('INVALID_GENERATION');
        }
        if (isset($record['subject']) && !in_array($record['subject'], self::SUBJECTS, true)) {
            throw new SessionStorageError('INVALID_SUBJECT');
        }
        if (
            isset($record['revision']) && ($record['revision'] < 0
            || base64_decode($record['payload'], true) === false)
        ) {
            throw new SessionStorageError('INVALID_GUEST_STATE');
        }
    }

    /** Provision only a fresh, isolated fixture directory before accepting requests. */
    public function provisionAccounts(): void
    {
        $this->locked(function (): void {
            if ($this->kind === SessionKind::Guest || @scandir($this->directory) !== ['.', '..', '.lock']) {
                throw new SessionStorageError('PROVISIONING_REQUIRES_FRESH_STORE');
            }
            foreach (self::SUBJECTS as $subject) {
                $this->write('account-' . $subject, ['generation' => bin2hex(random_bytes(16)), 'disabled' => false]);
            }
        });
    }

    /**
     * Atomically replace one record under the kind lock.
     *
     * @param array<string, mixed> $record
     */
    public function write(string $key, array $record): void
    {
        $data = json_encode($record, JSON_THROW_ON_ERROR);
        $temp = @tempnam($this->directory, '.pending-');
        if ($temp === false) {
            throw new SessionStorageError('STORAGE_UNAVAILABLE', 'Session staging failed');
        }
        try {
            if (
                dirname($temp) !== $this->directory ||
                @file_put_contents($temp, $data) !== strlen($data) ||
                !@rename($temp, $this->directory . '/' . $key . '.json')
            ) {
                throw new SessionStorageError('STORAGE_UNAVAILABLE', 'Session commit failed');
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    /**
     * Remove one record under the kind lock.
     */
    public function remove(string $key): void
    {
        if (!@unlink($this->directory . '/' . $key . '.json')) {
            throw new SessionStorageError('STORAGE_UNAVAILABLE', 'Session removal failed');
        }
    }

    /** @return list<string> */
    public function sessionKeys(): array
    {
        $keys = [];
        $files = new FilesystemIterator($this->directory, FilesystemIterator::SKIP_DOTS);
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo) {
                continue;
            }
            if (preg_match('/\A([a-f0-9]{64})\.json\z/', $file->getFilename(), $match)) {
                $keys[] = $match[1];
            }
        }

        return $keys;
    }
}
