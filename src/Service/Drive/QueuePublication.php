<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Poc07\AtomicFile;
use App\Service\Content\ImportPackage;
use App\Service\Content\Queue\QueueDocument;
use DateTimeImmutable;
use Psr\Http\Message\StreamInterface;

/**
 * Reconcile the fixed queue media with the private outbox under the existing Drive lock.
 *
 * @phpstan-import-type DriveRecord from \App\Service\Drive\DriveClient
 */
final readonly class QueuePublication
{
    private const LIMIT = 8388608;

    /** Store the journal in the same environment's private work area. */
    public function __construct(private string $work, private DriveClient $drive)
    {
    }

    /**
     * @param array<string,mixed> $projection
     * @return array{number:int,sha256:string}
     */
    public function sync(array $projection): array
    {
        $format = $projection['format'] ?? 'aut-drive-queue-1';
        $batch = in_array($format, ['aut-drive-queue-2', 'aut-drive-queue-3'], true);
        $path = $this->work . ($batch ? '/batch-publication.json' : '/queue-publication.json');
        $saved = DriveSettings::exists($path) ? QueueDocument::read($path, self::LIMIT) : null;
        $bytes = '';
        $observed = $this->drive->inspectFixed('queue', static function (StreamInterface $stream) use (&$bytes): void {
            $bytes = $stream->read(self::LIMIT + 1);
            QueueDocument::check(strlen($bytes) <= self::LIMIT, 'queue_capacity');
        });
        if ($saved === null) {
            if ($batch) {
                $old = QueueDocument::read($this->work . '/queue-publication.json', self::LIMIT);
                QueueDocument::check(!isset($old['pending'])
                    && $old['generation'] === $projection['previous_generation']
                    && $old['environment'] === $projection['environment']
                    && DriveClient::matches($old['last_observed'] ?? $old['confirmed'], $observed), 'queue_generation');
            } else {
                QueueDocument::check(trim($bytes) === '{}', 'queue_publication');
            }
            $saved = [
                'generation' => $projection['generation'], 'environment' => $projection['environment'],
                'number' => 0, 'confirmed' => $observed, 'projection_sha256' => null,
            ];
            QueueDocument::save($path, $saved, self::LIMIT);
        }
        QueueDocument::check(
            $saved['generation'] === $projection['generation'] && $saved['environment'] === $projection['environment'],
            'queue_generation',
        );

        $last = $saved['last_observed'] ?? $saved['confirmed'];
        QueueDocument::check(DriveClient::matches([
            'id' => $last['id'], 'version' => $last['version'],
        ], $observed), 'queue_publication');
        if (
            isset($saved['pending']) && $format === 'aut-drive-queue-3' && $projection['state'] === 'HELD'
            && DriveClient::matches($saved['confirmed'], $observed)
        ) {
            $pending = QueueDocument::decode($saved['pending']['body']);
            if (
                $pending['format'] === $format && $pending['state'] === 'READY'
                && $pending['request']['request_sha256'] === $projection['request']['request_sha256']
            ) {
                // A withdrawn approval must never cause a previously uncommitted READY write to be replayed.
                unset($saved['pending']);
                QueueDocument::save($path, $saved, self::LIMIT);
            }
        }
        if (isset($saved['pending'])) {
            if ($batch) {
                $original = $this->work . '/batch-queue-' . $saved['pending']['number'] . '.json';
                AtomicFile::replace($original, $saved['pending']['body']);
            }
            $saved = $this->deliver($saved, $observed);
            QueueDocument::save($path, $saved, self::LIMIT);
            $observed = $saved['confirmed'];
        }
        QueueDocument::check(DriveClient::matches($saved['confirmed'], $observed), 'queue_publication');
        $digest = ImportPackage::digest($projection);
        if ($digest !== $saved['projection_sha256']) {
            $number = $saved['number'] + 1;
            $document = [
                'format' => $format, 'number' => $number,
                'published_at' => (new DateTimeImmutable())->format(DATE_ATOM),
            ] + $projection;
            $saved['pending'] = [
                'number' => $number, 'projection_sha256' => $digest,
                'body' => json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n",
            ];
            QueueDocument::save($path, $saved, self::LIMIT);
            if ($batch) {
                $original = $this->work . '/batch-queue-' . $saved['pending']['number'] . '.json';
                AtomicFile::replace($original, $saved['pending']['body']);
            }
            $saved = $this->deliver($saved, $observed);
            QueueDocument::save($path, $saved, self::LIMIT);
        }

        $latest = $saved['confirmed'];
        if (self::newer($observed['version'], $latest['version'])) {
            $latest = $observed;
        }
        if (($saved['last_observed'] ?? null) !== $latest) {
            $saved['last_observed'] = $latest;
            QueueDocument::save($path, $saved, self::LIMIT);
        }

        return ['number' => $saved['number'], 'sha256' => $saved['confirmed']['sha256Checksum']];
    }

    /**
     * @param array<string,mixed> $saved
     * @param DriveRecord $observed
     * @return array<string,mixed>
     */
    private function deliver(array $saved, array $observed): array
    {
        $pending = $saved['pending'];
        $body = $pending['body'];
        $hash = hash('sha256', $body);
        $previous = $saved['confirmed'];
        if (DriveClient::matches($previous, $observed)) {
            // QueueDocument saves normalized objects. Store the exact encoded projection as a byte string separately.
            AtomicFile::replace($this->work . '/queue.json', $body);
            $observed = $this->drive->update('queue', expectedBase: $observed)['file'];
        }
        QueueDocument::check(
            $observed['sha256Checksum'] === $hash && $observed['size'] === strlen($body)
                && self::newer($observed['version'], $previous['version']),
            'queue_publication',
        );
        $saved['confirmed'] = $observed;
        $saved['number'] = $pending['number'];
        $saved['projection_sha256'] = $pending['projection_sha256'];
        unset($saved['pending']);

        return $saved;
    }

    /** Compare unbounded decimal Drive versions without truncating them to PHP integers. */
    public static function newer(string $version, string $base): bool
    {
        return strlen($version) > strlen($base) || (strlen($version) === strlen($base) && strcmp($version, $base) > 0);
    }
}
