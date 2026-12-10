<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Service\Content\SupportSnapshot;
use Cake\Database\Connection;
use DateTimeImmutable;
use DateTimeZone;
use Laminas\Diactoros\Stream;
use LengthException;
use Throwable;
use WorkbooksPrivateJson;
use ZipArchive;

// Classify filesystem errors without printing private filenames.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class SupportArchive
{
    public const FORMAT = 'support-1';
    public const AUTHORING = 'authoring-content.json';
    public const COVERAGE = 'coverage.json';
    private const MANIFEST = 'manifest.json';
    private const MANIFEST_LIMIT = 8192;
    private const PAYLOADS = [self::AUTHORING, self::COVERAGE];

    /**
     * Create and verify a new archive in the caller's private staging directory.
     *
     * @return array<string,mixed>
     */
    public static function create(Connection $db, string $directory, string $environment, int $limit): array
    {
        WorkbooksPrivateJson::directory($directory);
        $mask = umask(0077);
        try {
            $authoring = new Stream($directory . '/' . self::AUTHORING, 'xb');
        } finally {
            umask($mask);
        }
        try {
            $snapshot = SupportSnapshot::capture($db, $authoring, $limit);
            $size = $authoring->getSize();
        } catch (LengthException) {
            throw new DriveFailure('capacity');
        } catch (Throwable) {
            throw new DriveFailure('support_snapshot');
        } finally {
            $authoring->close();
        }
        $hash = @hash_file('sha256', $directory . '/' . self::AUTHORING);
        if ($size === null || $hash === false) {
            throw new DriveFailure('local_io');
        }
        $coverage = $snapshot['coverage'];
        $manifest = [
            'format' => self::FORMAT,
            'snapshot_id' => bin2hex(random_bytes(16)),
            'environment' => $environment,
            'acquired_at' => $snapshot['acquired_at'],
            'generated_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'),
            'counts' => $snapshot['counts'],
            'files' => [
                self::AUTHORING => ['size' => $size, 'sha256' => $hash],
                self::COVERAGE => ['size' => strlen($coverage), 'sha256' => hash('sha256', $coverage)],
            ],
            'comparison_digest' => self::comparisonDigest($hash, hash('sha256', $coverage)),
        ];
        $manifestBytes = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if ($size + strlen($coverage) + strlen($manifestBytes) > $limit) {
            throw new DriveFailure('capacity');
        }

        $path = $directory . '/support.zip';
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new DriveFailure('local_io');
        }
        try {
            if (
                !$zip->addFromString(self::MANIFEST, $manifestBytes)
                || !$zip->addFile($directory . '/' . self::AUTHORING, self::AUTHORING)
                || !$zip->addFromString(self::COVERAGE, $coverage)
            ) {
                throw new DriveFailure('local_io');
            }
        } finally {
            if (!$zip->close()) {
                throw new DriveFailure('local_io');
            }
        }

        if (!@chmod($path, 0600)) {
            throw new DriveFailure('local_io');
        }

        if (self::verify($path, $environment, $limit) !== $manifest) {
            throw new DriveFailure('support_integrity');
        }

        return $manifest;
    }

    /** Compose the same digest during AUT-005's recheck using the two current payload SHA-256 hex strings. */
    public static function comparisonDigest(string $authoringSha256, string $coverageSha256): string
    {
        return hash(
            'sha256',
            self::FORMAT . "\n" . self::AUTHORING . ':' . $authoringSha256 . "\n"
                . self::COVERAGE . ':' . $coverageSha256 . "\n",
        );
    }

    /**
     * Check bounded ZIP contents, manifest identity and exact payload bytes without extracting entries.
     *
     * @return array<string,mixed>
     */
    public static function verify(string $path, string $environment, int $limit): array
    {
        try {
            $file = WorkbooksPrivateJson::open($path);
        } catch (Throwable) {
            throw new DriveFailure('local_io');
        }
        try {
            $size = fstat($file)['size'] ?? 0;
        } finally {
            fclose($file);
        }
        if ($size > $limit) {
            throw new DriveFailure('capacity');
        }
        $zip = new ZipArchive();
        if (@$zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new DriveFailure('support_integrity');
        }
        try {
            $stats = self::entries($zip, $limit);
            $body = $zip->getFromName(self::MANIFEST, self::MANIFEST_LIMIT + 1);
            if ($body === false || strlen($body) !== $stats[self::MANIFEST]) {
                throw new DriveFailure('support_integrity');
            }
            $manifest = self::manifest($body, $environment);
            $hashes = [];
            foreach (self::PAYLOADS as $name) {
                $record = $manifest['files'][$name] ?? null;
                if (!is_array($record) || ($record['size'] ?? null) !== $stats[$name]) {
                    throw new DriveFailure('support_integrity');
                }
                $stream = @$zip->getStream($name);
                if ($stream === false) {
                    throw new DriveFailure('support_integrity');
                }
                try {
                    $hash = hash_init('sha256');
                    $read = @hash_update_stream($hash, $stream, $stats[$name] + 1);
                    $hashes[$name] = hash_final($hash);
                } finally {
                    fclose($stream);
                }
                if ($read !== $stats[$name] || $hashes[$name] !== ($record['sha256'] ?? null)) {
                    throw new DriveFailure('support_integrity');
                }
            }
            if (
                self::comparisonDigest($hashes[self::AUTHORING], $hashes[self::COVERAGE])
                !== ($manifest['comparison_digest'] ?? null)
            ) {
                throw new DriveFailure('support_integrity');
            }

            return $manifest;
        } finally {
            $zip->close();
        }
    }

    /** @return array<string,int> Uncompressed sizes keyed by exact member name. */
    private static function entries(ZipArchive $zip, int $limit): array
    {
        if ($zip->numFiles !== 3) {
            throw new DriveFailure('support_integrity');
        }
        $stats = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->statIndex($i);
            if (
                $entry === false || !in_array($entry['name'], [...self::PAYLOADS, self::MANIFEST], true)
                || isset($stats[$entry['name']]) || $entry['size'] < 1
                || $entry['encryption_method'] !== ZipArchive::EM_NONE
            ) {
                throw new DriveFailure('support_integrity');
            }
            $stats[$entry['name']] = $entry['size'];
        }
        if (!isset($stats[self::MANIFEST], $stats[self::AUTHORING], $stats[self::COVERAGE])) {
            throw new DriveFailure('support_integrity');
        }
        if (array_sum($stats) > $limit || $stats[self::MANIFEST] > self::MANIFEST_LIMIT) {
            throw new DriveFailure('capacity');
        }

        return $stats;
    }

    /** @return array<string,mixed> */
    private static function manifest(string $body, string $environment): array
    {
        $manifest = json_decode($body, true);
        if (!is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT) {
            throw new DriveFailure('support_integrity');
        }
        if (
            !in_array($environment, ['staging', 'production'], true)
            || ($manifest['environment'] ?? null) !== $environment
        ) {
            throw new DriveFailure('environment');
        }
        if (
            !is_string($manifest['snapshot_id'] ?? null) || !preg_match('/\A[0-9a-f]{32}\z/', $manifest['snapshot_id'])
            || !self::validTime($manifest['acquired_at'] ?? null) || !self::validTime($manifest['generated_at'] ?? null)
            || $manifest['acquired_at'] > $manifest['generated_at']
            || !is_array($manifest['counts'] ?? null) || !is_array($manifest['files'] ?? null)
            || count($manifest['files']) !== count(self::PAYLOADS)
        ) {
            throw new DriveFailure('support_integrity');
        }
        foreach (['questions', 'logical_questions', 'inclusions', 'published_active_inclusions'] as $key) {
            if (!isset($manifest['counts'][$key])) {
                throw new DriveFailure('support_integrity');
            }
        }
        foreach ($manifest['counts'] as $count) {
            if (!is_int($count) || $count < 0) {
                throw new DriveFailure('support_integrity');
            }
        }

        return $manifest;
    }

    /** Accept only actual UTC times with the output's exact format and precision. */
    private static function validTime(mixed $value): bool
    {
        $format = 'Y-m-d\TH:i:s.u\Z';

        if (!is_string($value)) {
            return false;
        }
        $time = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));

        return $time !== false && $time->format($format) === $value;
    }
}
