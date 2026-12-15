<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Poc07\AtomicFile;
use App\Service\Drive\DriveFailure;
use App\Service\Drive\DriveSettings;
use Throwable;
use WorkbooksPrivateJson;

/** Content-addressed private originals, under the existing queue/deployment lock. */
final class ProductionSnapshot
{
    private const LIMIT = 8388608;

    /**
     * @param array<string,mixed> $snapshot
     * @return array{sha256:string,sheet_version:?string}
     */
    public static function preserve(string $private, array $snapshot): array
    {
        $version = $snapshot['original']['version'] ?? null;
        QueueDocument::check($version === null || (is_string($version) && ctype_digit($version)), 'queue_document');
        unset($snapshot['original']['version']);
        $bytes = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
        QueueDocument::check(strlen($bytes) <= self::LIMIT, 'queue_capacity');
        $sha = hash('sha256', $bytes);
        $path = self::path($private, $sha);
        if (DriveSettings::exists($path)) {
            QueueDocument::check(self::read($path, $sha) === $bytes, 'queue_storage');
        } else {
            try {
                AtomicFile::replace($path, $bytes);
            } catch (Throwable) {
                throw new DriveFailure('queue_storage', retryable: true);
            }
        }

        return ['sha256' => $sha, 'sheet_version' => $version];
    }

    /**
     * @param array<string,mixed> $reference
     * @return array<string,mixed>
     */
    public static function restore(string $private, array $reference): array
    {
        $sha = $reference['sha256'] ?? null;
        $version = $reference['sheet_version'] ?? null;
        QueueDocument::check(QueueDocument::digest($sha)
            && array_key_exists('sheet_version', $reference)
            && ($version === null || (is_string($version) && ctype_digit($version))), 'queue_document');
        $snapshot = QueueDocument::decode(self::read(self::path($private, $sha), $sha));
        if ($version !== null) {
            QueueDocument::check(is_array($snapshot['original'] ?? null), 'queue_document');
            $snapshot['original'] = ['version' => $version] + $snapshot['original'];
        }

        return $snapshot;
    }

    /** @param array<string,mixed> $receipt */
    public static function supportPath(string $work, array $receipt): string
    {
        $id = $receipt['manifest']['snapshot_id'] ?? null;
        $size = $receipt['zip_size'] ?? null;
        QueueDocument::check(is_string($id) && preg_match('/\A[0-9a-f]{32}\z/', $id) === 1
            && is_int($size) && $size > 0 && $size <= 104857600
            && QueueDocument::digest($receipt['zip_sha256'] ?? null), 'support_integrity');
        $path = $work . '/support-' . $id . '.zip';
        try {
            $file = WorkbooksPrivateJson::open($path);
            try {
                $hash = hash_init('sha256');
                $read = hash_update_stream($hash, $file, $size + 1);
            } finally {
                fclose($file);
            }
        } catch (Throwable) {
            throw new DriveFailure('support_integrity');
        }
        QueueDocument::check($read === $size && hash_final($hash) === $receipt['zip_sha256'], 'support_integrity');

        return $path;
    }

    /** Only validated SHA names are used inside the existing private directory. */
    private static function path(string $private, string $sha): string
    {
        return $private . '/aut-production-' . $sha . '.json';
    }

    /** Verify the bounded original bytes from a private regular file before use. */
    private static function read(string $path, string $sha): string
    {
        try {
            $handle = WorkbooksPrivateJson::open($path);
            try {
                $bytes = stream_get_contents($handle, self::LIMIT + 1);
            } finally {
                fclose($handle);
            }
        } catch (Throwable) {
            throw new DriveFailure('queue_storage');
        }
        QueueDocument::check(is_string($bytes) && strlen($bytes) <= self::LIMIT, 'queue_capacity');
        QueueDocument::check(hash('sha256', $bytes) === $sha, 'queue_storage');

        return $bytes;
    }
}
