<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Content\AutContentPackage;
use App\Service\Content\AutEvidenceVerification;
use App\Service\Content\AutQualityRule;
use App\Service\Content\AutRegistrationRequest;
use App\Service\Content\ImportPackage;
use App\Service\Drive\DriveSettings;
use App\Service\Drive\SupportReceipts;
use Closure;

final readonly class QueueEvidence
{
    /** Bind the adapter to the receiver private area and Drive IDs. */
    public function __construct(
        private string $private,
        private string $work,
        private QueueProfile $profile,
        private int $limit,
        private string $pendingParent,
        private string $supportParent,
        private string $supportId,
    ) {
    }

    /**
     * Compare the observation read from the approved Drive principal with the Work index and preserved originals.
     *
     * @param array<string,mixed> $entry
     */
    public function verify(
        array $entry,
        string $archivePath,
        string $completionPath,
        string $raw,
    ): AutRegistrationRequest {
        QueueDocument::check(
            ($entry['observation']['size'] ?? null) === strlen($raw)
                && ($entry['observation']['sha256Checksum'] ?? null) === hash('sha256', $raw),
            'evidence_observation',
        );
        $run = $entry['request'];
        $file = $entry['completion'];
        $snapshotId = $run['support']['snapshot_id'];
        $receipt = SupportReceipts::readIssuance($this->work, $snapshotId);
        QueueDocument::check($receipt['drive_file_id'] === $this->supportId
            && $receipt['drive_parent_id'] === $this->supportParent
            && $receipt['zip_sha256'] === $run['support']['sha256']
            && $receipt['zip_size'] === $run['support']['size']
            && $receipt['drive_version'] === $run['support']['version'], 'support_integrity');
        $package = AutContentPackage::verify(
            $completionPath,
            $run['environment'],
            $run['certification'],
            $run['exam'],
            $receipt['manifest'],
            rule: AutQualityRule::VERSION,
        );
        $identity = array_intersect_key($run, array_flip(AutContentPackage::IDENTITY));
        foreach ($identity as $key => $value) {
            QueueDocument::check($package->manifest[$key] === $value, 'queue_scope');
        }
        foreach ($entry['counts'] as $key => $value) {
            QueueDocument::check($package->manifest['counts'][$key] === $value, 'queue_counts');
        }
        QueueDocument::check(
            $package->zipSha256 === $file['sha256Checksum'] && $package->zipSize === $file['size'],
            'queue_artifact_changed',
        );
        AutQualityRule::requireActive(
            $identity,
            AutContentPackage::instant($package->manifest['created_at']),
            $run['environment'],
        );
        $binding = $identity + [
            'requested' => $run['requested'], 'snapshot_id' => $snapshotId, 'zip_sha256' => $package->zipSha256,
            'zip_size' => $package->zipSize, 'drive_file_id' => $file['id'], 'drive_version' => $file['version'],
        ];

        $archive = new QueueEvidenceArchive($archivePath, $this->limit);
        try {
            $observation = QueueDocument::decode($raw);
            $intake = $observation['intake'] ?? [];
            if (is_array($intake['binding'] ?? null) && !array_key_exists('drive_version', $intake['binding'])) {
                // The Drive version is independently acquired by the receiver. Work needs only the actual file ID.
                $intake['binding']['drive_version'] = $file['version'];
            }
            QueueDocument::check(
                ($observation['format'] ?? null) === 'aut-receiver-observation-2'
                    && ($observation['generation'] ?? null) === $this->profile->generation
                    && ($observation['worker'] ?? null) === $this->profile->worker
                    && ($observation['execution'] ?? null) === $entry['session']
                    && ($observation['claim_sha256'] ?? null) === $entry['grant']['file']['sha256Checksum']
                    && ($observation['request_sha256'] ?? null) === ImportPackage::digest($run)
                    && is_array($intake) && ($intake['observer'] ?? null) === $this->profile->observer
                    && ($intake['method'] ?? null) === $this->profile->method
                    && ImportPackage::digest($intake['binding'] ?? null) === ImportPackage::digest($binding)
                    && ($intake['parent_id'] ?? null) === $this->pendingParent
                    && ($intake['mime_type'] ?? null) === $file['mimeType']
                    && ImportPackage::digest($intake['plan'] ?? null) === ImportPackage::digest($run['plan'])
                    && ($intake['support']['file_id'] ?? null) === $this->supportId
                    && ($intake['support']['parent_id'] ?? null) === $this->supportParent,
                'evidence_observation',
            );
            // Issuance comes from AUT-003's read-back, independently of the event transport.
            $intake['support']['issuance'] = $receipt;
            $origins = $observation['objects'] ?? null;
            QueueDocument::check(is_array($origins), 'evidence_observation');
            $read = static function (string $reference, string $version) use ($archive, $origins): array {
                $object = $origins[$reference] ?? [];
                QueueDocument::check(
                    preg_match('/\Asha-[a-f0-9]{64}\z/', $reference) === 1
                    && ($object['version'] ?? null) === $version && is_string($object['origin'] ?? null),
                    'evidence_original',
                );
                $bytes = $archive->member('objects/' . $reference);
                QueueDocument::check('sha-' . hash('sha256', $bytes) === $reference, 'evidence_original');

                return ['bytes' => $bytes, 'origin' => $object['origin']];
            };
            $official = new OfficialExampleIndex($this->private, $this->profile);
            $populations = $intake['populations']['official_examples'] ?? [];
            QueueDocument::check(is_array($populations) && $populations !== [], 'official_index');
            foreach ($populations as $record) {
                $bytes = $read($record['reference'], $record['version'])['bytes'];
                QueueDocument::check(ImportPackage::digest(QueueDocument::decode($bytes))
                    === ImportPackage::digest($official->population()), 'official_index');
            }
            $this->verifyCaptures($run['run_id'], $intake, $read);
            $index = $archive->member('external-evidence.json', 4194304);
            $proof = AutEvidenceVerification::verify($package, $intake, $index, $read);
            $record = $proof->record + [
                'evidence_file' => $entry['evidence'], 'approval_sha256' => $entry['approval_sha256'],
                'observation_file' => $entry['observation'], 'observer_principal' => $this->profile->observerEmail,
                'observation_sha256' => hash('sha256', $raw), 'generation' => $this->profile->generation,
                'support_issuance' => $receipt,
            ];
            $this->preserveReceipt($run['run_id'], $record);
        } finally {
            $archive->close();
        }

        return new AutRegistrationRequest(
            $run['environment'],
            $run['request_id'],
            $run['run_id'],
            $run['certification'],
            $run['exam'],
            $run['requested'],
            $run['rule_version'],
            $file['id'],
            $file['version'],
            $file['sha256Checksum'],
            $snapshotId,
            evidenceVerification: $proof,
        );
    }

    /** @param array<string,mixed> $record */
    private function preserveReceipt(string $run, array $record): void
    {
        QueueDocument::check(QueueDocument::code($run), 'queue_scope');
        $path = $this->work . '/verification-' . $run . '.json';
        if (DriveSettings::exists($path)) {
            $prior = QueueDocument::read($path);
            $record['verified_at'] = $prior['verified_at'] ?? null;
            QueueDocument::check(ImportPackage::digest($prior) === ImportPackage::digest($record), 'evidence_changed');

            return;
        }
        QueueDocument::save($path, $record);
    }

    /**
     * Match native captures to the events the receiver passes to the existing AUT-007 validator.
     *
     * @param array<string,mixed> $intake
     * @param \Closure(string,string):array{bytes:string,origin:string} $read
     */
    private function verifyCaptures(string $run, array $intake, Closure $read): void
    {
        $method = $this->profile->method;
        $sources = [
            'target_fixed' => 'PROCESS', 'distributed' => $method, 'answer_received' => $method,
            'answer_fixed' => 'PROCESS', 'disclosed' => $method, 'reviewed' => $method,
        ];
        QueueDocument::check(is_array($intake['items'] ?? null) && $intake['items'] !== [], 'evidence_capture');
        foreach ($intake['items'] as $id => $revisions) {
            QueueDocument::check(is_array($revisions), 'evidence_capture');
            foreach ($revisions as $revision => $observation) {
                $ref = $observation['execution_capture'] ?? [];
                QueueDocument::check(
                    is_array($ref) && is_string($ref['reference'] ?? null)
                    && is_string($ref['version'] ?? null) && QueueDocument::digest($ref['sha256'] ?? null),
                    'evidence_capture',
                );
                $origin = $read($ref['reference'], $ref['version']);
                $bytes = $origin['bytes'];
                QueueDocument::check(
                    $origin['origin'] === ($method === 'PLATFORM' ? 'platform' : 'witness')
                        && hash('sha256', $bytes) === $ref['sha256'],
                    'evidence_capture',
                );
                $capture = QueueDocument::decode($bytes);
                QueueDocument::check(
                    ($capture['format'] ?? null) === 'aut-execution-capture-1'
                        && ($capture['method'] ?? null) === $method
                        && ($capture['run_id'] ?? null) === $run && ($capture['production_id'] ?? null) === $id
                        && ($capture['revision'] ?? null) === (int)$revision
                        && QueueDocument::code($capture['capture_id'] ?? null)
                        && ImportPackage::digest($capture['event_sources'] ?? null) === ImportPackage::digest($sources),
                    'evidence_capture',
                );
                $keys = array_flip([
                    'events', 'inherited_context', 'author_context_id', 'reviewer_context_id',
                    'author_id', 'reviewer_id', 'launched_at', 'disclosure_sent_at',
                ]);
                QueueDocument::check(
                    ImportPackage::digest(array_intersect_key($capture, $keys))
                        === ImportPackage::digest(array_intersect_key($observation, $keys)),
                    'evidence_capture',
                );
            }
        }
    }
}
