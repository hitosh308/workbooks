<?php
declare(strict_types=1);

namespace App\Poc07;

use FilesystemIterator;
use RuntimeException;
use SplFileInfo;

// Convert expected I/O errors to exceptions without exposing storage paths.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class DeletionLedger
{
    /**
     * Open the existing local ledger using a key kept outside the database.
     */
    public function __construct(private string $directory, private string $key)
    {
        if (strlen($key) < 32) {
            throw new RuntimeException('Ledger key too short');
        }
    }

    /**
     * Provision an authenticated empty ledger explicitly.
     */
    public static function initialize(string $directory, string $key): self
    {
        if (file_exists($directory . '.head') || !@mkdir($directory, 0700)) {
            throw new RuntimeException('Ledger must be initialized in a new directory');
        }
        $ledger = new self($directory, $key);
        $ledger->publish([]);

        return $ledger;
    }

    /**
     * Load the full authenticated set selected by the protected head.
     *
     * @return array<string, array{member: string, state: string, at: string}>
     */
    public function records(): array
    {
        return $this->locked(LOCK_SH, fn(): array => $this->readRecords());
    }

    /**
     * Verify the snapshot while holding the ledger lock.
     *
     * @return array<string, array{member: string, state: string, at: string}>
     */
    private function readRecords(): array
    {
        $head = $this->read($this->directory . '.head');
        if (!preg_match('/\A[a-f0-9]{64}\z/', $head)) {
            throw new RuntimeException('Invalid ledger head');
        }
        $snapshot = $this->read($this->directory . '/' . $head);
        if (!hash_equals($head, hash_hmac('sha256', $snapshot, $this->key))) {
            throw new RuntimeException('Invalid ledger snapshot');
        }

        AtomicFile::syncDirectory(dirname($this->directory));

        return json_decode($snapshot, true, 32, JSON_THROW_ON_ERROR);
    }

    /**
     * Apply a monotonic transition for the bound operation and member.
     */
    public function transition(string $operation, string $member, string $state): void
    {
        $this->locked(LOCK_EX, function () use ($operation, $member, $state): void {
            $records = $this->readRecords();
            $current = $records[$operation] ?? null;
            $states = ['prepared' => 0, 'authorized' => 1, 'completed' => 2];
            if ($current !== null && $current['member'] !== $member) {
                throw new RuntimeException('Operation belongs to another member');
            }
            $previous = $current === null ? -1 : $states[$current['state']];
            if ($states[$state] <= $previous) {
                return;
            }
            if ($states[$state] !== $previous + 1) {
                throw new RuntimeException('Invalid deletion transition');
            }
            foreach ($records as $other => $record) {
                if ($other !== $operation && $record['member'] === $member && $record['state'] !== 'prepared') {
                    throw new RuntimeException('Deletion already authorized');
                }
            }
            $records[$operation] = ['member' => $member, 'state' => $state, 'at' => gmdate(DATE_ATOM)];
            $this->publish($records);
        });
    }

    /**
     * Coordinate readers with the local ledger writer.
     *
     * @param \LOCK_SH|\LOCK_EX $mode
     */
    private function locked(int $mode, callable $work): mixed
    {
        // The snapshot, head and lock are provisioned outside the DB restore path.
        $lock = @fopen($this->directory . '/lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Ledger lock unavailable');
        }
        try {
            if (!flock($lock, $mode)) {
                throw new RuntimeException('Cannot acquire ledger lock');
            }

            return $work();
        } finally {
            fclose($lock);
        }
    }

    /**
     * Commit the new head only after its snapshot has been persisted.
     *
     * @param array<string, array{member: string, state: string, at: string}> $records
     */
    private function publish(array $records): void
    {
        $snapshot = json_encode($records, JSON_THROW_ON_ERROR);
        $head = hash_hmac('sha256', $snapshot, $this->key);
        AtomicFile::replace($this->directory . '/' . $head, $snapshot);
        AtomicFile::replace($this->directory . '.head', $head);
        // Only the protected head names an authoritative snapshot. A staged snapshot can
        // survive a crash and is discarded after the next successful publication.
        $files = new FilesystemIterator($this->directory, FilesystemIterator::SKIP_DOTS);
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo) {
                continue;
            }
            $name = $file->getFilename();
            if ($name !== $head && preg_match('/\A[a-f0-9]{64}\z/', $name)) {
                @unlink($file->getPathname());
            }
        }
    }

    /**
     * Treat a missing or unreadable file as an unavailable ledger.
     */
    private function read(string $path): string
    {
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Ledger data unavailable');
        }

        return $contents;
    }
}
