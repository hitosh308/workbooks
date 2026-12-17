<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Content\AutContentArchive;
use App\Service\Content\AutContentPackage;
use App\Service\Content\ImportPackage;
use App\Service\Drive\DriveFailure;
use WorkbooksPrivateJson;

/** Links the DB receipt to the verified, immutable server originals without duplicating their bytes. */
final readonly class ApprovedRegistration
{
    /** @param array<string,mixed> $entry Verified selection from the queue journal. */
    public function __construct(
        private string $private,
        private array $entry,
        private ?string $recoverHeldResultId = null,
    ) {
    }

    /** Recheck the selected attempt and current approval under the existing deployment lock. */
    public function admit(): void
    {
        $recovery = $this->recoverHeldResultId !== null;
        $entry = self::entry($this->private, $this->entry['request']['request_id'], active: !$recovery);
        $selected = $recovery
            ? $entry['state'] === 'HELD' && !$entry['db_resolution_required']
                && ($entry['result']['result_id'] ?? null) === $this->recoverHeldResultId
            : $entry['state'] === 'RECEIVED' && $entry['db_resolution_required'];
        QueueDocument::check($selected
            && $entry['request'] === $this->entry['request']
            && $entry['completion'] === $this->entry['completion']
            && $entry['evidence'] === $this->entry['evidence']
            && $entry['attempt_id'] === $this->entry['attempt_id']
            && $entry['package_id'] === $this->entry['package_id'], 'queue_selection');
        try {
            ApprovedProduction::requireActive($this->private, $entry['request']);
        } catch (DriveFailure $failure) {
            if ($failure->category === 'queue_stopped') {
                throw $failure;
            }
            throw new DriveFailure('approval_inactive');
        }
    }

    /** @return array<string,mixed> */
    public function receipt(AutContentPackage $package): array
    {
        return self::selection($this->entry) + [
            'reviews_sha256' => hash('sha256', $package->evidenceBytes['reviews']),
            'evidence_document_sha256' => hash('sha256', $package->evidenceBytes['evidence']),
        ];
    }

    /**
     * @param array<string,mixed> $identity Verified DB documents.
     * @param array<string,mixed> $result Committed DB receipt.
     * @param array{string,string} $documents Document byte hashes in DB.
     */
    public static function requireHistory(string $private, array $identity, array $result, array $documents): void
    {
        $work = $private . '/drive-work';
        $entry = self::entry($private, $identity['request_id']);
        $request = $entry['request'];
        $selection = self::selection($entry);
        $receipt = $selection + ['reviews_sha256' => $documents[0], 'evidence_document_sha256' => $documents[1]];
        $journalResult = array_diff_key($entry['result'], ['result_id' => true]);
        $keys = array_flip(AutContentPackage::identityKeys($identity['rule_version'], true));
        $binding = array_intersect_key($request, $keys) + array_intersect_key($entry, $keys);
        QueueDocument::check($entry['state'] === 'DONE'
            && ImportPackage::digest($result) === ImportPackage::digest($journalResult)
            && ImportPackage::digest($result['approved_production'] ?? null)
            === ImportPackage::digest($receipt)
            && ImportPackage::digest(array_intersect_key($identity, $keys)) === ImportPackage::digest($binding)
            && ($result['zip_sha256'] ?? null) === $selection['completion_sha256']
            && ($result['drive_file_id'] ?? null) === $entry['completion']['id']
            && ($result['drive_version'] ?? null) === $entry['completion']['version'], 'approval_history');
        ApprovedProduction::restore($private, $work, $entry);
        $completion = self::requireArtifact($work, $entry['completion']);
        self::requireArtifact($work, $entry['evidence']);
        $archive = AutContentArchive::read($completion);
        $originalDocuments = [
            hash('sha256', $archive['files']['reviews.json']),
            hash('sha256', $archive['files']['evidence.json']),
        ];
        QueueDocument::check($archive['sha256'] === $selection['completion_sha256']
            && $documents === $originalDocuments, 'approval_history');
    }

    /** @param array<string,mixed> $file */
    public static function requireArtifact(string $work, array $file): string
    {
        $sha = $file['sha256Checksum'] ?? null;
        $size = $file['size'] ?? null;
        QueueDocument::check(QueueDocument::digest($sha) && is_int($size) && $size > 0
            && $size <= 104857600, 'approval_history');
        $path = $work . '/in-batch-' . $sha . '.zip';
        $handle = WorkbooksPrivateJson::open($path);
        try {
            $hash = hash_init('sha256');
            QueueDocument::check(hash_update_stream($hash, $handle, $size + 1) === $size
                && hash_final($hash) === $sha, 'approval_history');
        } finally {
            fclose($handle);
        }

        return $path;
    }

    /** @return array<string,mixed> */
    private static function entry(string $private, string $id, bool $active = false): array
    {
        $state = QueueDocument::read($private . '/aut-batch-state.json', 8388608);
        $entry = $state['entries'][$id] ?? null;
        QueueDocument::check(($state['format'] ?? null) === 'aut-production-queue-2'
            && ($entry['request']['format'] ?? null) === ApprovedProduction::FORMAT
            && $entry['request']['request_id'] === $id && $entry['request']['environment'] === $state['environment']
            && $entry['request']['generation'] === $state['generation']
            && (!$active || $state['active'] === $id), 'approval_history');

        return $entry;
    }

    /**
     * @param array<string,mixed> $entry
     * @return array<string,mixed>
     */
    private static function selection(array $entry): array
    {
        return [
            'request_sha256' => $entry['request']['request_sha256'],
            'approval_sha256' => $entry['request']['approval_sha256'],
            'attempt_id' => $entry['attempt_id'],
            'completion_sha256' => $entry['completion']['sha256Checksum'],
            'evidence_sha256' => $entry['evidence']['sha256Checksum'],
        ];
    }
}
