<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Poc07\AtomicFile;
use App\Service\Content\ImportPackage;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Content\Queue\QueueProfile;
use Psr\Http\Message\StreamInterface;
use ZipArchive;

/**
 * Publish the independent Work input before the Queue advertises a READY request.
 *
 * @phpstan-import-type DriveRecord from \App\Service\Drive\DriveClient
 */
final readonly class ApprovedInputPublication
{
    public const JOURNAL = 'approved-input-publication.json';

    /** Use the same private work area and fixed-file Drive client as Queue. */
    public function __construct(
        private string $private,
        private string $work,
        private DriveClient $drive,
        private int $limit,
    ) {
    }

    /**
     * @param array<string,mixed> $request Fixed private request.
     * @param array<string,mixed> $approval Restored private approval.
     * @param array<string,mixed> $index Restored private index.
     */
    public function sync(QueueProfile $profile, array $request, array $approval, array $index): void
    {
        $pins = [
            'environment' => $profile->environment, 'generation' => $profile->generation,
            'created_by' => $profile->worker, 'skill_commit' => $approval['skill_commit'],
            'request_sha256' => ImportPackage::digest(array_diff_key($request, ['request_sha256' => true])),
        ];
        QueueDocument::check(array_intersect_key($request, $pins) == $pins, 'queue_request_changed');
        $name = 'approved-input-' . $pins['request_sha256'] . '.zip';
        $path = $this->work . '/' . self::JOURNAL;
        $saved = DriveSettings::exists($path) ? QueueDocument::read($path) : null;
        $initial = false;
        $checkInitial = static function (StreamInterface $body) use (&$initial): void {
            $initial = $body->getSize() === 22 && $body->read(22) === "PK\x05\x06" . str_repeat("\0", 18);
        };
        $current = $this->drive->inspectFixed('approved-input', $checkInitial);
        if ($saved === null) {
            QueueDocument::check($initial, 'queue_publication');
            $saved = ['generation' => $profile->generation, 'environment' => $profile->environment,
                'confirmed' => $current];
        }
        QueueDocument::check($saved['generation'] === $profile->generation
            && $saved['environment'] === $profile->environment, 'queue_generation');
        if (isset($saved['pending'])) {
            $saved = $this->deliver($saved, $current, $saved['pending']);
            QueueDocument::save($path, $saved);
            $current = $saved['confirmed'];
        }
        QueueDocument::check(DriveClient::matches($saved['confirmed'], $current), 'queue_publication');
        $source = $this->bundle($name, $pins, $request, $index);
        if ($source['sha256Checksum'] === $current['sha256Checksum'] && $source['size'] === $current['size']) {
            return;
        }
        $saved['pending'] = ['name' => $name, 'source' => $source];
        QueueDocument::save($path, $saved);
        QueueDocument::save($path, $this->deliver($saved, $current, $saved['pending']));
    }

    /** Resolve the last write without uploading inputs for a terminal request. */
    public function closePending(QueueProfile $profile): void
    {
        $path = $this->work . '/' . self::JOURNAL;
        $saved = DriveSettings::exists($path) ? QueueDocument::read($path) : [];
        if (!isset($saved['pending'])) {
            return;
        }
        QueueDocument::check($saved['generation'] === $profile->generation
            && $saved['environment'] === $profile->environment, 'queue_generation');
        $previous = $saved['confirmed'];
        $current = $this->drive->inspectFixed('approved-input', static function (): void {
        });
        if (!DriveClient::matches($previous, $current)) {
            QueueDocument::check($current['id'] === $previous['id']
                && DriveClient::matches($saved['pending']['source'], $current)
                && QueuePublication::newer($current['version'], $previous['version']), 'queue_publication');
        }
        $saved['confirmed'] = $current;
        unset($saved['pending']);
        QueueDocument::save($path, $saved);
    }

    /**
     * @param array<string,mixed> $saved
     * @param DriveRecord $current
     * @param array{name:string,source:array{sha256Checksum:string,size:int}} $pending
     * @return array<string,mixed>
     */
    private function deliver(array $saved, array $current, array $pending): array
    {
        $previous = $saved['confirmed'];
        QueueDocument::check(
            DriveClient::matches(['id' => $previous['id'], 'version' => $previous['version']], $current),
            'queue_publication',
        );
        if (!DriveClient::matches($pending['source'], $current) && DriveClient::matches($previous, $current)) {
            $current = $this->drive->update(
                'approved-input',
                localName: $pending['name'],
                expectedBase: $current,
                expectedSource: $pending['source'],
            )['file'];
        }
        QueueDocument::check(DriveClient::matches($pending['source'], $current)
            && QueuePublication::newer($current['version'], $previous['version']), 'queue_publication');
        $saved['confirmed'] = $current;
        unset($saved['pending']);

        return $saved;
    }

    /**
     * @param array<string,mixed> $pins
     * @param array<string,mixed> $request
     * @param array<string,mixed> $index
     * @return array{sha256Checksum:string,size:int}
     */
    private function bundle(string $name, array $pins, array $request, array $index): array
    {
        $path = $this->work . '/' . $name;
        $json = static fn(array $data): string => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
            . "\n";
        $ref = $request['production_ref']['sha256'];
        $original = QueueDocument::readBytes($this->private . '/aut-production-' . $ref . '.json', 8388608);
        QueueDocument::check(hash('sha256', $original) === $ref, 'queue_storage');
        $members = ['launch.json' => $json($pins), 'request.json' => $json($request),
            'production-original.json' => $original, 'official-index.json' => $json($index)];
        $retained = [];
        foreach ($index['sources'] as $source) {
            if (isset($source['sha256'])) {
                $retained['aut-official-original-' . $source['sha256']] = $source['sha256'];
            }
        }
        if (!DriveSettings::exists($path)) {
            $this->build($path, $members, $retained);
        }
        $file = (new DriveFiles($this->work))->snapshot($name, $this->limit);
        try {
            $records = array_map(static fn(string $bytes): string => hash('sha256', $bytes), $members) + $retained;
            $this->verifyBundle($path, $records);
            $info = fstat($file);
            $hash = hash_init('sha256');
            QueueDocument::check(is_array($info) && $info['size'] > 0
                && hash_update_stream($hash, $file) === $info['size'], 'queue_storage');

            return ['sha256Checksum' => hash_final($hash), 'size' => $info['size']];
        } finally {
            fclose($file);
        }
    }

    /** @param array<string,string> $records Expected member hashes. */
    private function verifyBundle(string $path, array $records): void
    {
        $zip = new ZipArchive();
        QueueDocument::check($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'queue_storage');
        try {
            QueueDocument::check($zip->numFiles === count($records), 'queue_storage');
            $total = 0;
            foreach ($records as $member => $expected) {
                $stat = $zip->statName($member);
                QueueDocument::check(
                    is_array($stat) && $stat['size'] > 0 && $stat['size'] <= $this->limit - $total,
                    'queue_capacity',
                );
                $total += $stat['size'];
                $stream = $zip->getStream($member);
                QueueDocument::check(is_resource($stream), 'queue_storage');
                try {
                    $hash = hash_init('sha256');
                    QueueDocument::check(hash_update_stream($hash, $stream, $stat['size'] + 1) === $stat['size']
                        && hash_final($hash) === $expected, 'queue_storage');
                } finally {
                    fclose($stream);
                }
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * @param array<string,string> $members
     * @param array<string,string> $retained
     */
    private function build(string $path, array $members, array $retained): void
    {
        $total = array_sum(array_map(strlen(...), $members));
        $temp = tempnam($this->work, '.approved-input-');
        QueueDocument::check(is_string($temp), 'queue_storage');
        try {
            $zip = new ZipArchive();
            QueueDocument::check($zip->open($temp, ZipArchive::OVERWRITE) === true, 'queue_storage');
            try {
                foreach ($members as $member => $bytes) {
                    QueueDocument::check($zip->addFromString($member, $bytes), 'queue_storage');
                }
                foreach (array_keys($retained) as $member) {
                    $original = $this->private . '/' . $member;
                    $size = filesize($original);
                    QueueDocument::check(
                        is_int($size) && $size > 0 && $size <= $this->limit - $total,
                        'queue_capacity',
                    );
                    QueueDocument::check($zip->addFile($original, $member), 'queue_storage');
                    $total += $size;
                }
            } finally {
                QueueDocument::check($zip->close(), 'queue_storage');
            }
            clearstatcache(true, $temp);
            QueueDocument::check($total <= $this->limit && filesize($temp) <= $this->limit
                && chmod($temp, 0600), 'queue_capacity');
            $handle = fopen($temp, 'rb');
            QueueDocument::check(is_resource($handle), 'queue_storage');
            try {
                QueueDocument::check(fsync($handle) && rename($temp, $path), 'queue_storage');
            } finally {
                fclose($handle);
            }
            AtomicFile::syncDirectory($this->work);
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }
}
