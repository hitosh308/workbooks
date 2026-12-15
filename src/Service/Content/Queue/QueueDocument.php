<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Poc07\AtomicFile;
use App\Service\Content\AutContentArchive;
use App\Service\Drive\DriveFailure;
use Throwable;
use WorkbooksPrivateJson;

final class QueueDocument
{
    /** @return array<string,mixed> */
    public static function decode(string $bytes): array
    {
        try {
            $value = AutContentArchive::decode($bytes, true);
        } catch (Throwable) {
            throw new DriveFailure('queue_document');
        }
        self::check(is_array($value) && !array_is_list($value), 'queue_document');

        return $value;
    }

    /** @return array<string,mixed> */
    public static function read(string $path, int $limit = 1048576): array
    {
        return self::decode(self::readBytes($path, $limit));
    }

    /** Read a bounded private file before validating its JSON structure. */
    public static function readBytes(string $path, int $limit): string
    {
        try {
            $handle = WorkbooksPrivateJson::open($path);
            try {
                $bytes = stream_get_contents($handle, $limit + 1);
            } finally {
                fclose($handle);
            }
        } catch (Throwable) {
            throw new DriveFailure('queue_storage');
        }
        self::check(is_string($bytes) && strlen($bytes) <= $limit, 'queue_capacity');

        return $bytes;
    }

    /** @param array<string,mixed> $value */
    public static function save(string $path, array $value, int $limit = 1048576): void
    {
        $bytes = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
        self::check(strlen($bytes) <= $limit, 'queue_capacity');
        try {
            AtomicFile::replace($path, $bytes);
        } catch (Throwable) {
            throw new DriveFailure('queue_storage', retryable: true);
        }
    }

    /** @phpstan-assert true $condition */
    public static function check(bool $condition, string $failure = 'queue_scope'): void
    {
        if (!$condition) {
            throw new DriveFailure($failure);
        }
    }

    /** Recognize a queue identifier without interpreting it as a path. */
    public static function code(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z][A-Za-z0-9_-]{0,63}\z/', $value) === 1;
    }

    /** Exam version codes may start with a digit. */
    public static function examCode(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/', $value) === 1;
    }

    /** Recognize a canonical SHA-256 digest. */
    public static function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/', $value) === 1;
    }
}
