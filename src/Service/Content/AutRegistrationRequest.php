<?php
declare(strict_types=1);

namespace App\Service\Content;

/** Received from the trusted queue with an independent attestation of the exact submission. */
final readonly class AutRegistrationRequest
{
    public const FORMAT = 'aut-registration-request-1';

    /** The legacy boolean is only used by the isolated candidate runner. */
    public function __construct(
        public string $environment,
        public string $requestId,
        public string $runId,
        public string $certification,
        public string $exam,
        public int $requested,
        public string $rule,
        public string $driveFileId,
        public string $driveVersion,
        public string $zipSha256,
        public string $snapshotId,
        public bool $externalEvidenceVerified = false,
        public AutEvidenceVerification|Queue\BatchEvidence|null $evidenceVerification = null,
        public ?Queue\ApprovedRegistration $approved = null,
    ) {
    }
}
