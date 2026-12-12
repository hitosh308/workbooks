<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Poc07\AtomicFile;
use Closure;
use Throwable;
use WorkbooksPrivateJson;

// Classify filesystem errors without printing private filenames.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class SupportRefresh
{
    public const PENDING = 'pending-support.zip';

    /**
     * Run under DriveRun::exclusive. The connection and HTTP budget start only when needed.
     *
     * @param array<string,mixed>|null $projection Comparison cutoff.
     * @param \Closure():\Cake\Database\Connection $database Validated environment database.
     * @param \Closure():\App\Service\Drive\DriveClient $drive Existing Drive client factory.
     * @param \Closure(array<string,mixed>):void $prepared Record snapshot evidence before the transfer.
     * @return array<string,mixed>
     */
    public static function run(
        DriveSettings $settings,
        DriveRun $run,
        string $work,
        Closure $database,
        Closure $drive,
        Closure $prepared,
        ?array $projection = null,
    ): array {
        $settings->requireSupportEnabled();
        WorkbooksPrivateJson::directory($work);
        $pending = $work . '/' . self::PENDING;
        $recovering = DriveSettings::exists($pending);
        $manifest = $recovering
            ? SupportArchive::verify($pending, $settings->environment, $settings->maxBytes())
            : self::prepare($settings, $run, $work, $pending, $database, $projection);
        if (($manifest['format'] === SupportArchive::BATCH) !== ($projection !== null)) {
            throw new DriveFailure('support_integrity');
        }
        $prepared($manifest);

        // An interrupted run can have sent its PATCH. Recover by read-back before any new attempt.
        try {
            $update = $drive()->update('support', verifyOnly: $recovering, localName: self::PENDING);
            SupportReceipts::confirm($work, $manifest);
            $parent = $settings->writable('support')['parent'];
            SupportReceipts::confirmIssuance($work, $manifest, $update['file'], $parent);
            if (!@rename($pending, $work . '/support.zip')) {
                throw new DriveFailure('local_io', updateUnconfirmed: true);
            }
            AtomicFile::syncDirectory($work);
        } catch (DriveFailure $failure) {
            if ($recovering && !$failure->updateUnconfirmed) {
                throw new DriveFailure($failure->category, updateUnconfirmed: true);
            }
            throw $failure;
        } catch (Throwable) {
            throw new DriveFailure('local_io', updateUnconfirmed: true);
        }

        return $update + [
            'snapshot_id' => $manifest['snapshot_id'],
            'acquired_at' => $manifest['acquired_at'],
            'comparison_digest' => $manifest['comparison_digest'],
            'counts' => $manifest['counts'],
        ];
    }

    /**
     * Stage privately and preserve the previously confirmed local archive until Drive confirms the new bytes.
     *
     * @param array<string,mixed>|null $projection Comparison cutoff.
     * @param \Closure():\Cake\Database\Connection $database Validated environment database.
     * @return array<string,mixed>
     */
    private static function prepare(
        DriveSettings $settings,
        DriveRun $run,
        string $work,
        string $pending,
        Closure $database,
        ?array $projection,
    ): array {
        $directory = $work . '/.support-build-' . bin2hex(random_bytes(16));
        if (!@mkdir($directory, 0700)) {
            throw new DriveFailure('local_io');
        }
        $archive = $directory . '/support.zip';
        try {
            $manifest = SupportArchive::create(
                $database(),
                $directory,
                $settings->environment,
                $settings->maxBytes(),
                $projection,
            );
            $file = @fopen($archive, 'r+b');
            if ($file === false) {
                throw new DriveFailure('local_io');
            }
            try {
                if (!@fsync($file)) {
                    throw new DriveFailure('local_io');
                }
            } finally {
                fclose($file);
            }
            $run->admit();
            if (!@rename($archive, $pending)) {
                throw new DriveFailure('local_io');
            }
            AtomicFile::syncDirectory($work);

            return $manifest;
        } finally {
            @unlink($archive);
            @unlink($directory . '/' . SupportArchive::AUTHORING);
            @rmdir($directory);
        }
    }
}
