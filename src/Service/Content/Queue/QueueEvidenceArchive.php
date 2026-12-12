<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Drive\DriveFailure;
use ZipArchive;

// Classify malformed archive diagnostics at the intake boundary.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class QueueEvidenceArchive
{
    private const LIMIT = 104857600;
    private ZipArchive $zip;

    /** Open a bounded private archive without extracting its members. */
    public function __construct(string $path, int $limit)
    {
        $this->zip = new ZipArchive();
        QueueDocument::check(
            @$this->zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true,
            'evidence_archive',
        );
        try {
            $this->checkMembers(min($limit, self::LIMIT));
        } catch (DriveFailure $failure) {
            $this->zip->close();
            throw $failure;
        }
    }

    /** @param array<string,mixed> $reference Opaque content address from the external index.
     * @return array<string,mixed>
     */
    public function original(array $reference): array
    {
        $sha = $reference['sha256'] ?? null;
        QueueDocument::check(QueueDocument::digest($sha) && ($reference['reference'] ?? null) === 'sha-' . $sha
            && ($reference['version'] ?? '1') === '1', 'evidence_reference');
        $bytes = $this->member('objects/sha-' . $sha);
        QueueDocument::check(strlen($bytes) === $reference['size'] && hash('sha256', $bytes) === $sha, 'evidence_hash');

        return QueueDocument::decode($bytes);
    }

    /** Close the private archive. */
    public function close(): void
    {
        $this->zip->close();
    }

    /** Check for an optional allowed member without reading its contents. */
    public function has(string $name): bool
    {
        return $this->zip->locateName($name, ZipArchive::FL_UNCHANGED) !== false;
    }

    /** Load one exact member by logical name, with no extraction onto disk. */
    public function member(string $name, int $limit = self::LIMIT): string
    {
        $entry = $this->zip->statName($name, ZipArchive::FL_UNCHANGED);
        QueueDocument::check(
            is_array($entry) && $entry['size'] > 0 && $entry['size'] <= $limit,
            'evidence_member',
        );
        $bytes = @$this->zip->getFromIndex($entry['index'], $entry['size'] + 1, ZipArchive::FL_UNCHANGED);
        QueueDocument::check(is_string($bytes) && strlen($bytes) === $entry['size'], 'evidence_member');

        return $bytes;
    }

    /** Reject ambiguous members and bound total expanded size. */
    private function checkMembers(int $limit): void
    {
        QueueDocument::check($this->zip->numFiles >= 1 && $this->zip->numFiles <= 20000, 'evidence_archive');
        $total = 0;
        $seen = [];
        for ($i = 0; $i < $this->zip->numFiles; $i++) {
            $entry = $this->zip->statIndex($i, ZipArchive::FL_UNCHANGED);
            QueueDocument::check(is_array($entry) && $entry['size'] > 0, 'evidence_archive');
            $name = $entry['name'];
            $total += $entry['size'];
            QueueDocument::check(!isset($seen[$name]) && $total <= $limit && $entry['encryption_method'] === 0
                && in_array($entry['comp_method'], [ZipArchive::CM_STORE, ZipArchive::CM_DEFLATE], true)
                && preg_match('~\A(?:objects/sha-[a-f0-9]{64}|external-evidence\.json|submission\.json'
                    . '|result\.json|dispositions\.json|queue-hold\.json)\z~', $name) === 1, 'evidence_archive');
            $seen[$name] = true;
        }
    }
}
