<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Poc07\AtomicFile;
use Throwable;
use WorkbooksPrivateJson;

// Classify filesystem errors without printing private paths.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class SupportReceipts
{
    /**
     * Retain only the verified manifest, after Drive has confirmed the exact archive bytes.
     *
     * @param array<string,mixed> $manifest Verified original support manifest.
     */
    public static function confirm(string $work, array $manifest): void
    {
        $path = self::path($work, $manifest['snapshot_id']);
        try {
            if (DriveSettings::exists($path)) {
                if (self::read($work, $manifest['snapshot_id']) !== $manifest) {
                    throw new DriveFailure('support_integrity', updateUnconfirmed: true);
                }

                return;
            }
            AtomicFile::replace($path, json_encode($manifest, JSON_THROW_ON_ERROR) . "\n");
        } catch (DriveFailure $failure) {
            throw $failure;
        } catch (Throwable) {
            throw new DriveFailure('local_io', updateUnconfirmed: true);
        }
    }

    /** @return array<string,mixed> Manifest from the environment's original read-back. */
    public static function read(string $work, string $snapshotId): array
    {
        $path = self::path($work, $snapshotId);
        try {
            $file = WorkbooksPrivateJson::open($path);
            try {
                $body = stream_get_contents($file, 8193);
            } finally {
                fclose($file);
            }
            $manifest = is_string($body) && strlen($body) <= 8192 ? json_decode($body, true) : null;
            if (!is_array($manifest) || ($manifest['snapshot_id'] ?? null) !== $snapshotId) {
                throw new DriveFailure('support_receipt', retryable: true);
            }

            return $manifest;
        } catch (Throwable) {
            throw new DriveFailure('support_receipt', retryable: true);
        }
    }

    /** Use only the generated AUT-003 identifier in the private filename. */
    private static function path(string $work, string $snapshotId): string
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/', $snapshotId)) {
            throw new DriveFailure('support_receipt', retryable: true);
        }

        return $work . '/support-receipt-' . $snapshotId . '.json';
    }
}
