<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Poc07\AtomicFile;
use App\Service\Content\Aut017Groups;
use App\Service\Content\ImportPackage;
use App\Service\Content\Queue\QueueDocument;
use Psr\Http\Message\StreamInterface;
use Throwable;
use WorkbooksPrivateJson;
use ZipArchive;

// Classify private filesystem errors without printing paths.
// phpcs:disable Generic.PHP.NoSilencedErrors
final readonly class Aut017Package
{
    public const QUEUE = 'aut017-queue-1';
    public const DAY = 'aut017-day-1';
    public const REQUEST = 'aut017-request-1';
    public const SINGLE = 'aut018-request-1';
    public const SINGLE_LIMIT = 32 * 1048576;
    public const SUPPORT = 'support.zip';

    /** Use the existing private work directory and Drive capacity. */
    public function __construct(private string $work, private int $limit)
    {
        WorkbooksPrivateJson::directory($work);
    }

    /**
     * @param array<string,mixed> $data Queue document.
     * @return array{size:int,sha256Checksum:string}
     */
    public function retainQueue(array $data): array
    {
        $bytes = self::json($data);
        $record = ['size' => strlen($bytes), 'sha256Checksum' => hash('sha256', $bytes)];
        QueueDocument::check($record['size'] <= $this->limit, 'capacity');
        AtomicFile::replace($this->work . '/' . self::name($record, 'json'), $bytes);

        return $record;
    }

    /** @return array{size:int,sha256Checksum:string} */
    public static function descriptor(mixed $record): array
    {
        QueueDocument::check(
            is_array($record) && is_int($record['size'] ?? null) && $record['size'] > 0
                && is_string($record['sha256Checksum'] ?? null) && QueueDocument::digest($record['sha256Checksum']),
            'aut017_original',
        );

        return ['size' => $record['size'], 'sha256Checksum' => $record['sha256Checksum']];
    }

    /** @param array<string,mixed> $record Belongs to the current environment's issue. */
    public static function name(array $record, string $extension): string
    {
        QueueDocument::check(QueueDocument::digest($record['sha256Checksum'] ?? null), 'aut017_original');

        return 'aut017-' . $record['sha256Checksum'] . '.' . $extension;
    }

    /** @return array{size:int,sha256Checksum:string} */
    public function record(string $path): array
    {
        try {
            $file = WorkbooksPrivateJson::open($path);
        } catch (Throwable) {
            throw new DriveFailure('aut017_original');
        }
        try {
            $size = fstat($file)['size'] ?? 0;
            QueueDocument::check($size > 0 && $size <= $this->limit, 'capacity');
            $hash = hash_init('sha256');
            QueueDocument::check(hash_update_stream($hash, $file, $size + 1) === $size, 'aut017_original');

            return ['size' => $size, 'sha256Checksum' => hash_final($hash)];
        } finally {
            fclose($file);
        }
    }

    /**
     * @param array<string,mixed> $record Local original record.
     */
    public function requireOriginal(array $record, string $extension): string
    {
        $name = self::name($record, $extension);
        $actual = $this->record($this->work . '/' . $name);
        QueueDocument::check(
            $actual['size'] === $record['size'] && $actual['sha256Checksum'] === $record['sha256Checksum'],
            'aut017_original',
        );

        return $name;
    }

    /**
     * Restore a missing local original from a verified read of its fixed Drive role.
     *
     * @param array{size:int,sha256Checksum:string} $record Immutable reference from the issuance record.
     */
    public function recoverMissing(array $record, string $extension, StreamInterface $body): void
    {
        $path = $this->work . '/' . self::name($record, $extension);
        if (DriveSettings::exists($path)) {
            return;
        }
        QueueDocument::check(
            $body->getSize() === $record['size'] && $record['size'] <= $this->limit,
            'aut017_original',
        );
        $bytes = $body->read($record['size']);
        QueueDocument::check(
            strlen($bytes) === $record['size'] && hash_equals($record['sha256Checksum'], hash('sha256', $bytes)),
            'aut017_original',
        );
        try {
            AtomicFile::replace($path, $bytes);
        } catch (Throwable) {
            throw new DriveFailure('local_io', retryable: true);
        }
    }

    /**
     * @param array<string,mixed> $entry Fixed request identity.
     * @param array<string,mixed> $settings The exact settings bound by the revision hash.
     * @param list<array<string,mixed>> $plan Production slots.
     * @param array<string,mixed> $support Shared archive descriptor.
     * @return array{path:string,size:int,sha256:string}
     */
    public function request(string $directory, array $entry, array $settings, array $plan, array $support): array
    {
        $uuid = $entry['request_uuid'];
        QueueDocument::check(
            is_string($uuid) && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $uuid) === 1,
            'aut017_request',
        );
        $path = $directory . '/' . $uuid . '.zip';
        $this->zip($path, 'request.json', [
            'format' => $entry['quality_rule'] === Aut017Groups::RULE ? Aut017Groups::REQUEST : self::REQUEST,
            'support' => $support, 'settings' => $settings, 'plan' => $plan,
        ] + $entry, []);
        $record = $this->record($path);

        return [
            'path' => 'requests/' . $uuid . '.zip',
            'size' => $record['size'],
            'sha256' => $record['sha256Checksum'],
        ];
    }

    /**
     * @param array<string,mixed> $context Environment and JST production date.
     * @param array<string,mixed> $support Shared archive descriptor.
     * @param list<array<string,mixed>> $entries Ordered queue entries.
     * @return array{size:int,sha256Checksum:string}
     */
    public function day(string $directory, array $context, array $support, array $entries): array
    {
        $files = [self::SUPPORT => $directory . '/' . self::SUPPORT];
        foreach ($entries as $entry) {
            $files[$entry['request']['path']] = $directory . '/' . $entry['request_uuid'] . '.zip';
        }
        $metadata = ['format' => self::DAY, 'support' => $support, 'requests' => $entries] + $context;
        $expanded = strlen(self::json($metadata));
        foreach ($files as $source) {
            $expanded += $this->expandedSize($source);
            QueueDocument::check($expanded <= $this->limit, 'capacity');
        }
        $archive = $directory . '/day.zip';
        $this->zip($archive, 'manifest.json', $metadata, $files);

        return $this->retainZip($archive);
    }

    /**
     * @param array<string,mixed> $identity Fixed request identity and production date.
     * @param array<string,mixed> $payload Approved settings, production plan and optional media contract.
     * @return array{size:int,sha256Checksum:string}
     */
    public function single(string $directory, array $identity, array $payload): array
    {
        $limit = min($this->limit, self::SINGLE_LIMIT);
        $request = self::json($payload);
        $requestPath = $directory . '/request.json';
        $supportPath = $directory . '/' . self::SUPPORT;
        QueueDocument::check(strlen($request) <= 8 * 1048576, 'capacity');
        AtomicFile::replace($requestPath, $request);
        $support = $this->record($supportPath);
        $manifest = ['format' => self::SINGLE, 'files' => [
            'request.json' => ['size' => strlen($request), 'sha256' => hash('sha256', $request)],
            self::SUPPORT => ['size' => $support['size'], 'sha256' => $support['sha256Checksum']],
        ]] + $identity;
        QueueDocument::check(
            strlen(self::json($manifest)) + strlen($request) + $this->expandedSize($supportPath) <= $limit,
            'capacity',
        );
        $archive = $directory . '/request.zip';
        $this->zip($archive, 'manifest.json', $manifest, [
            'request.json' => $requestPath, self::SUPPORT => $supportPath,
        ]);
        QueueDocument::check(filesize($archive) <= $limit, 'capacity');

        return $this->retainZip($archive);
    }

    /** @return array{size:int,sha256Checksum:string} */
    private function retainZip(string $archive): array
    {
        $record = $this->record($archive);
        $destination = $this->work . '/' . self::name($record, 'zip');
        $handle = @fopen($archive, 'r+b');
        QueueDocument::check(is_resource($handle), 'local_io');
        try {
            QueueDocument::check(@fsync($handle) && @rename($archive, $destination), 'local_io');
        } finally {
            fclose($handle);
        }
        AtomicFile::syncDirectory($this->work);

        return $record;
    }

    /** Bound the total expansion across nested archives as well as the transfer size. */
    private function expandedSize(string $path): int
    {
        $size = 0;
        $zip = new ZipArchive();
        QueueDocument::check($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'aut017_original');
        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $member = $zip->statIndex($index);
                QueueDocument::check($member !== false, 'aut017_original');
                $size += $member['size'];
            }
        } finally {
            $zip->close();
        }

        return $size;
    }

    /**
     * @param array<string,mixed> $data Manifest or request payload.
     * @param array<string,string> $files Exact members and local sources.
     */
    private function zip(string $path, string $document, array $data, array $files): void
    {
        $bytes = self::json($data);
        $total = strlen($bytes);
        $zip = new ZipArchive();
        QueueDocument::check($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) === true, 'local_io');
        try {
            QueueDocument::check($zip->addFromString($document, $bytes), 'local_io');
            foreach ($files as $name => $source) {
                $total += $this->record($source)['size'];
                QueueDocument::check($zip->addFile($source, $name), 'local_io');
            }
            QueueDocument::check($total <= $this->limit, 'capacity');
        } finally {
            QueueDocument::check($zip->close(), 'local_io');
        }
        QueueDocument::check(@chmod($path, 0600), 'local_io');
        QueueDocument::check($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'aut017_original');
        try {
            QueueDocument::check($zip->numFiles === count($files) + 1
                && $zip->getFromName($document) === $bytes, 'aut017_original');
            foreach ($files as $name => $source) {
                $record = $this->record($source);
                $stream = $zip->getStream($name);
                QueueDocument::check(is_resource($stream), 'aut017_original');
                try {
                    $hash = hash_init('sha256');
                    QueueDocument::check(hash_update_stream($hash, $stream, $record['size'] + 1) === $record['size']
                        && hash_final($hash) === $record['sha256Checksum'], 'aut017_original');
                } finally {
                    fclose($stream);
                }
            }
        } finally {
            $zip->close();
        }
    }

    /** @param array<string,mixed> $value Exchange JSON. */
    private static function json(array $value): string
    {
        return json_encode(
            ImportPackage::ordered($value),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ) . "\n";
    }
}
