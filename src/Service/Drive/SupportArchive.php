<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Service\Content\Aut017ComparisonMedia;
use App\Service\Content\QuestionContent;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Content\SupportSnapshot;
use Cake\Database\Connection;
use Closure;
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
    public const BATCH = 'support-2';
    public const COMPARISON = 'comparison-content.json';
    public const FORMAT = 'support-1';
    public const AUTHORING = 'authoring-content.json';
    public const COVERAGE = 'coverage.json';
    private const MANIFEST = 'manifest.json';
    private const MANIFEST_LIMIT = 8192;
    private const PAYLOADS = [self::AUTHORING, self::COVERAGE];

    /**
     * @param array<string,mixed>|null $projection Verified unregistered originals at the cutoff.
     * @param (\Closure(string,array<string,mixed>):void)|null $planning Capture plan inputs in the same read view.
     * @param list<string> $comparisonKnowledge Knowledge items in the planned media requests.
     * @return array<string,mixed>
     */
    public static function create(
        Connection $db,
        string $directory,
        string $environment,
        int $limit,
        ?array $projection = null,
        ?Closure $planning = null,
        array $comparisonKnowledge = [],
        bool $groups = false,
    ): array {
        WorkbooksPrivateJson::directory($directory);
        $mask = umask(0077);
        try {
            $authoring = new Stream($directory . '/' . self::AUTHORING, 'xb');
        } finally {
            umask($mask);
        }
        $images = [];
        $readView = $comparisonKnowledge === [] ? $planning : static function (
            string $coverage,
            array $sources,
        ) use (
            $db,
            $comparisonKnowledge,
            $planning,
            $groups,
            &$images,
): void {
            $planning?->__invoke($coverage, $sources);
            $images = Aut017ComparisonMedia::capture($db, $comparisonKnowledge, $groups);
        };
        try {
            $snapshot = SupportSnapshot::capture($db, $authoring, $limit, $readView, $groups);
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
        $extra = '';
        if ($projection !== null) {
            $projection += ['registered_originals' => [], 'mapped_count' => 0];
            $manifest['format'] = self::BATCH;
            $projection['registered'] = ['count' => $manifest['counts']['questions'], 'sha256' => $hash];
            $manifest['projection'] = array_intersect_key(
                $projection,
                array_flip(['format', 'cutoff', 'counts', 'mapped_count']),
            );
            $extra = json_encode($projection, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            // Keep space for the day manifest and the individual requests, and degrade to unavailable evidence.
            $remaining = max(0, $limit - $size - strlen($coverage) - strlen($extra) - 4 * 1048576);
            $selected = [];
            foreach ($images as $digest => $image) {
                $cost = Aut017ComparisonMedia::snapshotCost($image);
                if ($cost <= $remaining) {
                    $selected[$digest] = $image;
                    $remaining -= $cost;
                }
            }
            if ($selected !== []) {
                $projection['registered_images'] = $selected;
                $extra = json_encode(
                    $projection,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                );
            }
            $manifest['files'][self::COMPARISON] = ['size' => strlen($extra), 'sha256' => hash('sha256', $extra)];
        }
        $manifestBytes = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($extra) + $size + strlen($coverage) + strlen($manifestBytes) > $limit) {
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
                || ($extra !== '' && !$zip->addFromString(self::COMPARISON, $extra))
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
            $batch = $manifest['format'] === self::BATCH;
            QueueDocument::check($batch === isset($stats[self::COMPARISON]), 'support_integrity');
            foreach ($batch ? [...self::PAYLOADS, self::COMPARISON] : self::PAYLOADS as $name) {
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

            if ($batch) {
                $data = QueueDocument::decode((string)$zip->getFromName(self::COMPARISON));
                QueueDocument::check(is_array($data['rows'] ?? null) && array_is_list($data['rows'])
                    && is_array($data['registered_originals'] ?? null)
                    && count($data['registered_originals']) === ($data['mapped_count'] ?? null), 'support_integrity');
                foreach ([$data['rows'], $data['registered_originals']] as $set) {
                    foreach ($set as $row) {
                        QueueDocument::check(($row['environment'] ?? null) === $environment
                            && QueueDocument::code($row['request_id'] ?? null)
                            && QueueDocument::code($row['production_id'] ?? null)
                            && QueueDocument::digest($row['original']['sha256'] ?? null)
                            && QueueDocument::digest($row['original']['object'] ?? null)
                            && QueueDocument::digest($row['sha256'] ?? null), 'support_integrity');
                    }
                }
                if ($data['registered_originals']) {
                    $catalog = QueueDocument::decode((string)$zip->getFromName(self::AUTHORING));
                    $registered = [];
                    foreach ($catalog['questions'] as $row) {
                        $registered[$row['code']][$row['version_no']] = QuestionContent::registrationDigest($row);
                    }
                    foreach ($data['registered_originals'] as $mapping) {
                        QueueDocument::check(
                            ($registered[$mapping['code']][$mapping['version_no']] ?? null) === $mapping['sha256'],
                            'comparison_hash',
                        );
                    }
                }
                $counts = array_count_values(array_column($data['rows'], 'state'));
                QueueDocument::check(($data['format'] ?? null) === 'aut-comparison-2'
                    && self::validTime($data['cutoff'] ?? null) && $data['cutoff'] <= $manifest['generated_at']
                    && ($data['registered']['sha256'] ?? null) === $hashes[self::AUTHORING]
                    && ($data['registered']['count'] ?? null) === $manifest['counts']['questions']
                    && $counts === ($data['counts'] ?? null) && array_sum($counts) === count($data['rows'])
                    && array_intersect_key($data, array_flip(['format', 'cutoff', 'counts', 'mapped_count']))
                        === ($manifest['projection'] ?? null), 'support_integrity');
            }

            return $manifest;
        } finally {
            $zip->close();
        }
    }

    /** @return array<string,int> Uncompressed sizes keyed by exact member name. */
    private static function entries(ZipArchive $zip, int $limit): array
    {
        if (!in_array($zip->numFiles, [3, 4], true)) {
            throw new DriveFailure('support_integrity');
        }
        $stats = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->statIndex($i);
            if (
                $entry === false
                    || !in_array($entry['name'], [...self::PAYLOADS, self::MANIFEST, self::COMPARISON], true)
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
        $manifest = QueueDocument::decode($body);
        if (!in_array($manifest['format'] ?? null, [self::FORMAT, self::BATCH], true)) {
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
            || count($manifest['files']) !== ($manifest['format'] === self::BATCH ? 3 : 2)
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
