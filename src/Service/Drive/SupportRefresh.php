<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Poc07\AtomicFile;
use App\Service\Content\AutContentPackage;
use App\Service\Content\Queue\QueueDocument;
use Closure;
use DateTimeImmutable;
use Throwable;
use WorkbooksPrivateJson;

// Classify filesystem errors without printing private filenames.
// phpcs:disable Generic.PHP.NoSilencedErrors
/** @phpstan-import-type DriveRecord from \App\Service\Drive\DriveClient */
final class SupportRefresh
{
    public const PENDING = 'pending-support.zip';
    private const PUBLICATION = 'support-publication.json';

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
        $journal = $work . '/' . self::PUBLICATION;
        $target = ['environment' => $settings->environment] + $settings->writable('support');
        $state = DriveSettings::exists($journal) ? QueueDocument::read($journal, 16384) : null;
        if ($state !== null) {
            self::checkState($state, $target);
        }
        $inspect = static function (): void {
        };

        try {
            $client = $drive();
            if ($recovering) {
                $manifest = SupportArchive::verify($pending, $settings->environment, $settings->maxBytes());
                $candidate = self::candidate($pending, $manifest['snapshot_id']);
                QueueDocument::check(
                    ($manifest['format'] === SupportArchive::BATCH) === ($projection !== null)
                        && ($state === null || ($state['candidate'] ?? null) === $candidate),
                    'support_integrity',
                );
                $prepared($manifest);
                $observed = $client->inspectFixed('support', $inspect);
                if ($state === null) {
                    // Supersede an unpinned legacy candidate only after verifying a previous issuance.
                    $sent = self::matchesCandidate($observed, $candidate);
                    $base = $sent ? $observed : self::legacyBase($work, $settings, $observed);
                    $state = ['target' => $target, 'base' => $base, 'candidate' => $candidate, 'supersede' => !$sent];
                    QueueDocument::save($journal, $state, 16384);
                }
                $update = self::deliver($work, $client, $manifest, $state, $observed);
                if (!$update['retired']) {
                    return self::result($update, $manifest);
                }
                $observed = $update['file'];
            } else {
                // Without pending bytes, a previous decision or the base recorded before
                // staging must still match Drive. A missing candidate cannot authorize a write.
                $expected = $state === null ? null : $state['settled'] ?? $state['base'];
                $observed = $client->inspectFixed('support', $inspect, $expected);
            }

            [$manifest, $state] = self::prepare($settings, $run, $work, $database, $projection, $target, $observed);
            $prepared($manifest);
            $update = self::deliver($work, $client, $manifest, $state, $observed);
            QueueDocument::check(!$update['retired'], 'support_stale');

            return self::result($update, $manifest);
        } catch (DriveFailure $failure) {
            if ($recovering && !$failure->updateUnconfirmed) {
                throw new DriveFailure($failure->category, $failure->retryable, updateUnconfirmed: true);
            }
            throw $failure;
        } catch (Throwable) {
            throw new DriveFailure('local_io', updateUnconfirmed: true);
        }
    }

    /**
     * Decide only from the byte-verified Drive record. Preserve retired candidates before replacing them.
     *
     * @param array<string,mixed> $manifest
     * @param array<string,mixed> $state
     * @param DriveRecord $observed
     * @return array{file:DriveRecord,result:string,retired:bool}
     */
    private static function deliver(
        string $work,
        DriveClient $client,
        array $manifest,
        array $state,
        array $observed,
    ): array {
        $candidate = $state['candidate'];
        $base = $state['base'];
        $atCandidate = self::matchesCandidate($observed, $candidate)
            && DriveClient::matches(['id' => $base['id'], 'version' => $base['version']], $observed)
            && ($base['sha256Checksum'] === $candidate['sha256Checksum']
                || QueuePublication::newer($observed['version'], $base['version']));
        QueueDocument::check($atCandidate || DriveClient::matches($base, $observed), 'support_integrity');
        QueueDocument::check(
            !isset($state['settled']) || DriveClient::matches($state['settled'], $observed),
            'support_integrity',
        );
        $now = new DateTimeImmutable();
        QueueDocument::check(AutContentPackage::instant($manifest['generated_at']) <= $now, 'support_integrity');
        $retired = ($state['supersede'] ?? false) || ($state['retired'] ?? false)
            || AutContentPackage::instant($manifest['acquired_at'])->modify('+36 hours') < $now;
        $update = ['file' => $observed, 'result' => 'verified'];
        if (!$atCandidate && !$retired) {
            $update = $client->update(
                'support',
                localName: self::PENDING,
                expectedBase: $observed,
                expectedSource: $candidate,
            );
            QueueDocument::check(
                QueuePublication::newer($update['file']['version'], $base['version']),
                'support_integrity',
            );
        }
        if ($atCandidate || !$retired) {
            SupportReceipts::confirm($work, $manifest);
            SupportReceipts::confirmIssuance($work, $manifest, $update['file'], $state['target']['parent']);
        }
        $destination = $retired ? $work . '/support-' . $manifest['snapshot_id'] . '.zip' : $work . '/support.zip';
        $pending = $work . '/' . self::PENDING;
        QueueDocument::check(
            self::candidate($pending, $manifest['snapshot_id']) === $candidate
                && (!$retired || !DriveSettings::exists($destination)),
            'support_integrity',
        );
        $state['settled'] = $update['file'];
        $state['retired'] = $retired;
        QueueDocument::save($work . '/' . self::PUBLICATION, $state, 16384);
        if (!@rename($pending, $destination)) {
            throw new DriveFailure('local_io', updateUnconfirmed: true);
        }
        AtomicFile::syncDirectory($work);

        return $update + ['retired' => $retired];
    }

    /**
     * @param array{file:DriveRecord,result:string,retired:bool} $update
     * @param array<string,mixed> $manifest
     * @return array<string,mixed>
     */
    private static function result(array $update, array $manifest): array
    {
        unset($update['retired']);

        return $update + [
            'snapshot_id' => $manifest['snapshot_id'],
            'acquired_at' => $manifest['acquired_at'],
            'comparison_digest' => $manifest['comparison_digest'],
            'counts' => $manifest['counts'],
        ];
    }

    /** @return array{snapshot_id:string,size:int,sha256Checksum:string} */
    private static function candidate(string $path, string $id): array
    {
        $sha = @hash_file('sha256', $path);
        $size = @filesize($path);
        QueueDocument::check(is_string($sha) && is_int($size) && $size > 0, 'support_integrity');

        return ['snapshot_id' => $id, 'size' => $size, 'sha256Checksum' => $sha];
    }

    /**
     * @param DriveRecord $record
     * @param array{size:int,sha256Checksum:string} $candidate
     */
    private static function matchesCandidate(array $record, array $candidate): bool
    {
        return $record['size'] === $candidate['size'] && $record['sha256Checksum'] === $candidate['sha256Checksum'];
    }

    /**
     * @param array<string,mixed> $state
     * @param array<string,mixed> $target
     */
    private static function checkState(array $state, array $target): void
    {
        $candidate = $state['candidate'] ?? null;
        $size = $candidate['size'] ?? null;
        $sha = $candidate['sha256Checksum'] ?? null;
        QueueDocument::check(($state['target'] ?? null) === $target && is_array($candidate)
            && is_bool($state['supersede'] ?? false) && is_string($candidate['snapshot_id'] ?? null)
            && preg_match('/\A[0-9a-f]{32}\z/', $candidate['snapshot_id']) === 1
            && is_string($sha) && QueueDocument::digest($sha) && is_int($size) && $size > 0, 'support_integrity');
        foreach (isset($state['settled']) ? ['base', 'settled'] : ['base'] as $key) {
            $record = $state[$key] ?? null;
            QueueDocument::check(is_array($record) && ($record['id'] ?? null) === $target['id']
                && ($record['mimeType'] ?? null) === $target['mime'] && is_int($record['size'] ?? null)
                && $record['size'] >= 0 && QueueDocument::digest($record['sha256Checksum'] ?? null)
                && is_string($record['version'] ?? null)
                && preg_match('/\A[1-9][0-9]*\z/', $record['version']) === 1, 'support_integrity');
        }
        if (isset($state['settled'])) {
            QueueDocument::check(
                is_bool($state['retired'] ?? null)
                    && (self::matchesCandidate($state['settled'], ['size' => $size, 'sha256Checksum' => $sha])
                        || ($state['retired'] && DriveClient::matches($state['base'], $state['settled']))),
                'support_integrity',
            );
        }
    }

    /**
     * @param DriveRecord $observed
     * @return DriveRecord
     */
    private static function legacyBase(string $work, DriveSettings $settings, array $observed): array
    {
        $path = $work . '/support.zip';
        try {
            $manifest = SupportArchive::verify($path, $settings->environment, $settings->maxBytes());
            $receipt = SupportReceipts::readIssuance($work, $manifest['snapshot_id']);
        } catch (DriveFailure) {
            throw new DriveFailure('integrity');
        }
        QueueDocument::check($receipt['manifest'] === $manifest
            && $receipt['drive_parent_id'] === $settings->id('support_folder_id')
            && self::matchesCandidate($observed, self::candidate($path, $manifest['snapshot_id']))
            && DriveClient::matches([
                'id' => $receipt['drive_file_id'], 'mimeType' => $receipt['mime_type'],
                'version' => $receipt['drive_version'], 'size' => $receipt['zip_size'],
                'sha256Checksum' => $receipt['zip_sha256'],
            ], $observed), 'support_integrity');

        return $observed;
    }

    /**
     * Stage privately and preserve the previously confirmed local archive until Drive confirms the new bytes.
     *
     * @param array<string,mixed>|null $projection Comparison cutoff.
     * @param \Closure():\Cake\Database\Connection $database Validated environment database.
     * @param array<string,mixed> $target
     * @param DriveRecord $base
     * @return array{array<string,mixed>,array<string,mixed>}
     */
    private static function prepare(
        DriveSettings $settings,
        DriveRun $run,
        string $work,
        Closure $database,
        ?array $projection,
        array $target,
        array $base,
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
            $state = [
                'target' => $target, 'base' => $base,
                'candidate' => self::candidate($archive, $manifest['snapshot_id']),
            ];
            QueueDocument::save($work . '/' . self::PUBLICATION, $state, 16384);
            if (!@rename($archive, $work . '/' . self::PENDING)) {
                throw new DriveFailure('local_io');
            }
            AtomicFile::syncDirectory($work);

            return [$manifest, $state];
        } finally {
            @unlink($archive);
            @unlink($directory . '/' . SupportArchive::AUTHORING);
            @rmdir($directory);
        }
    }
}
