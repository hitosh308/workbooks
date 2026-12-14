<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Poc07\AtomicFile;
use App\Service\Content\Queue\ProductionQueue;
use App\Service\Content\Queue\QueueDocument;
use Closure;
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
        self::save(self::path($work, $manifest['snapshot_id']), $manifest);
    }

    /**
     * Retain the authenticated Drive read-back alongside the AUT-005 manifest.
     *
     * @param array<string,mixed> $manifest
     * @param array{id:string,mimeType:string,size:int,sha256Checksum:string,version:string} $file
     */
    public static function confirmIssuance(string $work, array $manifest, array $file, string $parent): void
    {
        $path = self::path($work, $manifest['snapshot_id'], issuance: true);
        $record = [
            'manifest' => $manifest, 'drive_file_id' => $file['id'], 'drive_version' => $file['version'],
            'drive_parent_id' => $parent, 'mime_type' => $file['mimeType'],
            'zip_size' => $file['size'], 'zip_sha256' => $file['sha256Checksum'],
        ];
        if (DriveSettings::exists($path)) {
            $previous = self::record($path);
            $version = $previous['drive_version'] ?? null;
            QueueDocument::check(is_string($version) && DriveClient::matches([
                'id' => $file['id'], 'version' => $version,
            ], $file) && array_replace($record, ['drive_version' => $version]) === $previous, 'support_integrity');

            return;
        }
        self::save($path, $record);
    }

    /** @return array<string,mixed> Drive read-back tied to the original verified manifest. */
    public static function readIssuance(string $work, string $snapshotId): array
    {
        $receipt = self::record(self::path($work, $snapshotId, issuance: true));
        if (($receipt['manifest'] ?? null) !== self::read($work, $snapshotId)) {
            throw new DriveFailure('support_integrity');
        }

        return $receipt;
    }

    /**
     * Verify the current support bytes and append server observations without modifying issuance.
     *
     * @param array<string,mixed> $receipt
     * @param \Closure(\Psr\Http\Message\StreamInterface):void $inspect
     */
    public static function observe(
        string $work,
        DriveSettings $settings,
        DriveClient $client,
        array $receipt,
        Closure $inspect,
        ?string $workVersion = null,
    ): void {
        QueueDocument::check(
            self::readIssuance($work, $receipt['manifest']['snapshot_id']) === $receipt,
            'support_integrity',
        );
        $file = $client->metadata($settings->id('support_file_id'));
        ProductionQueue::matchFile([
            'id' => $receipt['drive_file_id'], 'sha256Checksum' => $receipt['zip_sha256'],
            'size' => $receipt['zip_size'], 'version' => $receipt['drive_version'],
        ], $file);
        QueueDocument::check(
            $receipt['drive_parent_id'] === $settings->id('support_folder_id'),
            'support_integrity',
        );

        if ($workVersion !== null) {
            ProductionQueue::matchFile(['id' => $receipt['drive_file_id'], 'version' => $workVersion], $file);
        }
        $prefix = $work . '/support-observation-' . $receipt['manifest']['snapshot_id'] . '-';
        foreach (glob($prefix . '*.json') ?: [] as $path) {
            $prior = QueueDocument::read($path);
            ProductionQueue::matchFile($prior['after'], $file);
        }
        $observed = $client->inspectFixed('support', $inspect, $file);
        // Preserve issuance values; record this later, byte-verified observation separately.
        $audit = $prefix . $observed['version'] . '.json';
        if (!DriveSettings::exists($audit)) {
            QueueDocument::save($audit, ['issuance' => $receipt, 'before' => $file, 'after' => $observed]);
        }
    }

    /** @param array<string,mixed> $record */
    private static function save(string $path, array $record): void
    {
        try {
            if (DriveSettings::exists($path)) {
                if (self::record($path) !== $record) {
                    throw new DriveFailure('support_integrity', updateUnconfirmed: true);
                }

                return;
            }
            AtomicFile::replace($path, json_encode($record, JSON_THROW_ON_ERROR) . "\n");
        } catch (DriveFailure $failure) {
            throw $failure;
        } catch (Throwable) {
            throw new DriveFailure('local_io', updateUnconfirmed: true);
        }
    }

    /** @return array<string,mixed> Manifest from the environment's original read-back. */
    public static function read(string $work, string $snapshotId): array
    {
        $manifest = self::record(self::path($work, $snapshotId));
        if (($manifest['snapshot_id'] ?? null) !== $snapshotId) {
            throw new DriveFailure('support_receipt', retryable: true);
        }

        return $manifest;
    }

    /** @return array<string,mixed> Private receipt with a bounded read. */
    private static function record(string $path): array
    {
        try {
            $file = WorkbooksPrivateJson::open($path);
            try {
                $body = stream_get_contents($file, 16385);
            } finally {
                fclose($file);
            }
            $manifest = is_string($body) && strlen($body) <= 16384 ? json_decode($body, true) : null;
            if (!is_array($manifest)) {
                throw new DriveFailure('support_receipt', retryable: true);
            }

            return $manifest;
        } catch (Throwable) {
            throw new DriveFailure('support_receipt', retryable: true);
        }
    }

    /** Use only the generated AUT-003 identifier in the private filename. */
    private static function path(string $work, string $snapshotId, bool $issuance = false): string
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/', $snapshotId)) {
            throw new DriveFailure('support_receipt', retryable: true);
        }

        return $work . ($issuance ? '/support-issuance-' : '/support-receipt-') . $snapshotId . '.json';
    }
}
