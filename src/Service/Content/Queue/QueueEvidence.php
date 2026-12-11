<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Content\AutContentPackage;
use App\Service\Content\AutEvidenceVerification;
use App\Service\Content\AutQualityRule;
use App\Service\Content\AutRegistrationRequest;
use App\Service\Content\ImportPackage;
use App\Service\Drive\DriveFailure;
use App\Service\Drive\DriveSettings;
use App\Service\Drive\SupportReceipts;
use RuntimeException;
use WorkbooksPrivateJson;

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
     * Authenticate the observation independently of the Work index and resolve only signed original bytes.
     *
     * @param array<string,mixed> $entry
     */
    public function verify(array $entry, string $archivePath, string $completionPath): AutRegistrationRequest
    {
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
            $raw = $archive->member('observation.json', 4194304);
            $signature = base64_decode(trim($archive->member('observation.sig', 8192)), true);
            $this->authenticate($raw, $signature);
            $observation = QueueDocument::decode($raw);
            $intake = $observation['intake'] ?? [];
            QueueDocument::check(
                ($observation['format'] ?? null) === 'aut-receiver-observation-1'
                    && ($observation['generation'] ?? null) === $this->profile->generation
                    && ($observation['worker'] ?? null) === $this->profile->worker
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
            // Issuance comes from AUT-003's read-back, never from the signed event transport itself.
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
            $index = $archive->member('external-evidence.json', 4194304);
            $proof = AutEvidenceVerification::verify($package, $intake, $index, $read);
            $record = $proof->record + [
                'evidence_file' => $entry['evidence'], 'approval_sha256' => $entry['approval_sha256'],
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

    /** Verify the exact observation bytes with the configured observer public key. */
    private function authenticate(string $raw, string|false $signature): void
    {
        QueueDocument::check(is_string($signature) && strlen($signature) >= 256, 'evidence_signature');
        try {
            $key = WorkbooksPrivateJson::open($this->private . '/aut-observer.pem');
            try {
                $pem = stream_get_contents($key, 8193);
            } finally {
                fclose($key);
            }
        } catch (RuntimeException) {
            throw new DriveFailure('evidence_signature');
        }
        QueueDocument::check(is_string($pem) && strlen($pem) <= 8192
            && hash('sha256', $pem) === $this->profile->observerKey, 'evidence_signature');
        $publicKey = openssl_pkey_get_public($pem);
        $details = $publicKey === false ? false : openssl_pkey_get_details($publicKey);
        QueueDocument::check(
            $publicKey !== false && is_array($details) && $details['type'] === OPENSSL_KEYTYPE_RSA
            && $details['bits'] >= 2048 && openssl_verify($raw, $signature, $publicKey, OPENSSL_ALGO_SHA256) === 1,
            'evidence_signature',
        );
    }
}
