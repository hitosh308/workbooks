<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Content\AutContentArchive;
use App\Service\Content\AutContentPackage;
use App\Service\Content\AutQualityRule;
use App\Service\Drive\DriveFailure;
use App\Service\Drive\DriveSettings;
use DateTimeImmutable;
use RuntimeException;
use stdClass;
use WorkbooksPrivateJson;

/** The server-owned approval source for new production requests. */
final readonly class ProductionApprovals
{
    public const FILE = 'aut-production-approvals.json';
    private const FIELDS = [
        'certification', 'exam', 'enabled', 'approval_ref', 'rule_version', 'skill_commit',
        'starts_at', 'stops_at', 'required_checks', 'media', 'masters', 'official_mode', 'official_index_sha256',
    ];

    /**
     * @param array<string,array{
     *     approval: array<string,mixed>, starts: \DateTimeImmutable, stops: ?\DateTimeImmutable
     * }> $entries
     */
    private function __construct(private string $private, private array $entries)
    {
    }

    /** Load one snapshot from the application's private directory and bind it to the runtime environment. */
    public static function load(string $private): self
    {
        return self::fromDocument($private, self::document($private));
    }

    /** Read the complete approval document so a scoped change can preserve other rows. */
    public static function document(string $private): stdClass
    {
        try {
            WorkbooksPrivateJson::directory($private, writable: false);
            $document = AutContentArchive::decode(QueueDocument::readBytes($private . '/' . self::FILE, 1048576));
            QueueDocument::check($document instanceof stdClass, 'approval_configuration');

            return $document;
        } catch (RuntimeException) {
            throw new DriveFailure('approval_configuration');
        }
    }

    /** Validate a proposed document before publishing it to private storage. */
    public static function fromDocument(string $private, stdClass $document): self
    {
        $environment = getenv('APP_ENV');
        QueueDocument::check(count((array)$document) === 3
            && ($document->format ?? null) === 'aut-production-approvals-1'
            && is_array($document->approvals ?? null), 'approval_configuration');
        QueueDocument::check(in_array($environment, ['staging', 'production'], true)
            && ($document->environment ?? null) === $environment, 'approval_environment');
        $entries = [];
        foreach ($document->approvals as $item) {
            QueueDocument::check($item instanceof stdClass, 'approval_configuration');
            $row = (array)$item;
            $fields = self::FIELDS;
            foreach (['production_input_sha256', 'config_review_sha256'] as $pin) {
                if (array_key_exists($pin, $row)) {
                    QueueDocument::check(QueueDocument::digest($row[$pin]), 'approval_configuration');
                    $fields[] = $pin;
                }
            }
            QueueDocument::check(
                isset($row['production_input_sha256']) === isset($row['config_review_sha256']),
                'approval_configuration',
            );
            QueueDocument::check(!array_diff($fields, array_keys($row)) && count($row) === count($fields)
                && QueueDocument::code($row['certification']) && QueueDocument::examCode($row['exam'])
                && is_bool($row['enabled']) && QueueDocument::code($row['approval_ref'])
                && $row['rule_version'] === AutQualityRule::BATCH
                && AutQualityRule::validSkillCommit($row['skill_commit'])
                && AutQualityRule::matchesPolicy($row, AutQualityRule::REQUIRED)
                && is_string($row['starts_at']) && ($row['stops_at'] === null || is_string($row['stops_at']))
                && in_array(
                    $row['official_mode'],
                    [QueueProfile::RETAINED_ORIGINAL, QueueProfile::PUBLIC_REFERENCE],
                    true,
                )
                && QueueDocument::digest($row['official_index_sha256']), 'approval_configuration');
            try {
                $starts = AutContentPackage::instant($row['starts_at']);
                $stops = $row['stops_at'] === null ? null : AutContentPackage::instant($row['stops_at']);
            } catch (RuntimeException) {
                throw new DriveFailure('approval_configuration');
            }
            $key = $row['certification'] . ':' . $row['exam'];
            QueueDocument::check(
                !isset($entries[$key]) && ($stops === null || $starts < $stops),
                'approval_configuration',
            );
            $entries[$key] = [
                'approval' => $row + ['environment' => $environment], 'starts' => $starts, 'stops' => $stops,
            ];
        }

        return new self($private, $entries);
    }

    /** @return array<string,mixed>|null The exact row, including disabled and expired approvals. */
    public function configured(string $certification, string $exam): ?array
    {
        return $this->entries[$certification . ':' . $exam]['approval'] ?? null;
    }

    /** @return list<array<string,mixed>> Active approvals in configuration order. */
    public function active(): array
    {
        $now = $this->admissionTime();
        $active = [];
        foreach ($this->entries as $entry) {
            if (self::allowsAt($entry, $now)) {
                $active[] = $entry['approval'];
            }
        }

        return $active;
    }

    /** @return array<string,mixed> Pins for the exact approved pair. */
    public function requireActive(string $certification, string $exam): array
    {
        $now = $this->admissionTime();
        QueueDocument::check(QueueDocument::code($certification) && QueueDocument::examCode($exam), 'approval_scope');
        $entry = $this->entries[$certification . ':' . $exam] ?? null;
        QueueDocument::check($entry !== null && self::allowsAt($entry, $now), 'approval_scope');

        return $entry['approval'];
    }

    /**
     * Check pins in a proposed new request. Verify the actual official inventory before use.
     *
     * @param array<string,mixed> $identity Request identity
     * @param array<string,mixed> $policy Official example policy
     * @return array<string,mixed> Server approval to bind to the request
     */
    public function requireMatch(array $identity, array $policy): array
    {
        $certification = $identity['certification'] ?? null;
        $exam = $identity['exam'] ?? null;
        QueueDocument::check(is_string($certification) && is_string($exam), 'approval_scope');
        $approval = $this->requireActive($certification, $exam);
        QueueDocument::check(($identity['environment'] ?? null) === $approval['environment'], 'approval_environment');
        foreach (['approval_ref', 'rule_version', 'skill_commit'] as $key) {
            QueueDocument::check(($identity[$key] ?? null) === $approval[$key], 'approval_identity');
        }
        QueueDocument::check(
            ($policy['official_mode'] ?? null) === $approval['official_mode']
                && ($policy['official_index_sha256'] ?? null) === $approval['official_index_sha256'],
            'approval_official_index',
        );

        return $approval;
    }

    /** Use server time and the same stop marker as the current queue. */
    private function admissionTime(): DateTimeImmutable
    {
        QueueDocument::check(!DriveSettings::exists($this->private . '/aut-queue.stop')
            && !DriveSettings::exists($this->private . '/' . ProductionConfigStore::PENDING), 'queue_stopped');

        return new DateTimeImmutable();
    }

    /**
     * @param array{
     *     approval: array<string,mixed>, starts: \DateTimeImmutable, stops: ?\DateTimeImmutable
     * } $entry
     */
    private static function allowsAt(array $entry, DateTimeImmutable $now): bool
    {
        return $entry['approval']['enabled'] === true && $entry['starts'] <= $now
            && ($entry['stops'] === null || $now < $entry['stops']);
    }
}
