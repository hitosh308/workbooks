<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Content\AutContentPackage;
use App\Service\Content\AutQualityRule;
use App\Service\Content\ImportPackage;
use App\Service\Drive\DriveFailure;
use App\Service\Drive\ProductionProfiles;
use Closure;
use DateTimeImmutable;

/** The approval, allocation and official index selected for one pending request. */
final readonly class ApprovedProduction
{
    public const FORMAT = 'aut-production-request-3';
    public const QUEUE_FORMAT = 'aut-drive-queue-3';
    private const IDENTITY = ['environment', 'certification', 'exam', 'rule_version', 'approval_ref', 'skill_commit'];

    /**
     * @param array<string,mixed> $approval
     * @param array<string,mixed> $production
     */
    private function __construct(
        private string $private,
        private array $approval,
        public array $production,
        private OfficialExampleIndex $official,
    ) {
    }

    /**
     * Resolve only the selected scope, before acquiring support or spending the dispatch slot.
     *
     * @param array<string,mixed> $input
     * @param \Closure():array<string,mixed> $readProfiles
     */
    public static function select(string $private, array $input, Closure $readProfiles): self
    {
        $certification = $input['certification'];
        $exam = $input['exam'];
        $approval = ProductionApprovals::load($private)->requireActive($certification, $exam);
        $production = ProductionProfiles::snapshot($readProfiles(), certification: $certification, exam: $exam);

        self::requireProductionInput($approval, $production);

        return new self($private, $approval, $production, new OfficialExampleIndex($private, $approval));
    }

    /**
     * @param array<string,mixed> $approval
     * @param array<string,mixed> $production
     */
    private static function requireProductionInput(array $approval, array $production): void
    {
        if (isset($approval['production_input_sha256'])) {
            QueueDocument::check(
                $approval['production_input_sha256'] === ProductionProfiles::digest($production),
                'approval_production_input',
            );
        }
    }

    /** @return array<string,string> */
    public function identity(): array
    {
        return array_intersect_key($this->approval, array_flip(self::IDENTITY));
    }

    /** @return array<string,string> */
    public function policy(): array
    {
        return self::policyFor($this->approval);
    }

    /**
     * @param array<string,mixed> $approval
     * @return array<string,string>
     */
    private static function policyFor(array $approval): array
    {
        return ['rule' => QueueProfile::EVIDENCE_RULE, 'method' => QueueProfile::WORK_PROCESS,
            'official_mode' => $approval['official_mode'],
            'official_index_sha256' => $approval['official_index_sha256']];
    }

    /** @return array<string,mixed> */
    public function population(): array
    {
        return $this->official->population();
    }

    /** @param array<string,mixed> $request */
    public static function requireActive(string $private, array $request): void
    {
        $active = ProductionApprovals::load($private)->requireMatch($request, $request['evidence_policy']);
        QueueDocument::check(ImportPackage::digest($active) === $request['approval_sha256'], 'approval_identity');
    }

    /** @param array<string,mixed> $request */
    public static function version(array $request): int
    {
        return match ($request['format'] ?? null) {
            self::FORMAT => 3,
            'aut-production-request-2' => 2,
            default => throw new DriveFailure('batch_binding'),
        };
    }

    /** @return array{approval_sha256:string,production_ref:array{sha256:string,sheet_version:?string},prepared_at:string} */
    public function seal(): array
    {
        $index = new OfficialExampleIndex($this->private, $this->approval);
        $snapshot = $this->production + ['approval' => $this->approval,
            'official_index' => $index->preserve($this->private)];
        $ref = ProductionSnapshot::preserve($this->private, $snapshot);
        // Re-read inside the deployment lock immediately before committing the queue entry.
        $active = ProductionApprovals::load($this->private)->requireMatch($this->identity(), $this->policy());
        QueueDocument::check(
            ImportPackage::digest($active) === ImportPackage::digest($this->approval),
            'approval_identity',
        );
        $prepared = BatchQueue::now();
        self::requireWindow($active, AutContentPackage::instant($prepared));

        return ['approval_sha256' => ImportPackage::digest($this->approval), 'production_ref' => $ref,
            'prepared_at' => $prepared];
    }

    /** @param array<string,mixed> $approval */
    private static function requireWindow(array $approval, DateTimeImmutable $prepared): void
    {
        QueueDocument::check(
            $approval['enabled'] === true
            && AutContentPackage::instant($approval['starts_at']) <= $prepared
            && ($approval['stops_at'] === null || $prepared < AutContentPackage::instant($approval['stops_at'])),
            'approval_scope',
        );
    }

    /**
     * Cross-check the official authoring masters from the same support ZIP as coverage.
     *
     * @param array<string,mixed> $authoring
     */
    public function requireAuthoring(array $authoring): void
    {
        $certification = $this->approval['certification'];
        $exam = $this->approval['exam'];
        $pair = static fn(array $row): bool => ($row['certification'] ?? null) === $certification
            && ($row['exam'] ?? null) === $exam;
        $versions = array_filter(
            $authoring['exam_versions'] ?? [],
            static fn(array $row): bool => ($row['certification'] ?? null) === $certification
                && ($row['code'] ?? null) === $exam,
        );
        QueueDocument::check(in_array($certification, array_column($authoring['certifications'] ?? [], 'code'), true)
            && count($versions) === 1, 'queue_plan_scope');
        $domains = array_column(array_filter($authoring['exam_domains'] ?? [], $pair), 'code');
        $knowledge = array_column($authoring['knowledge_items'] ?? [], 'code');
        $links = [];
        foreach (array_filter($authoring['domain_knowledge'] ?? [], $pair) as $row) {
            $links[$row['knowledge']][$row['domain']] = true;
        }
        $managed = isset($this->approval['production_input_sha256']);
        $sourceDomains = [];
        if ($managed) {
            foreach (array_filter($authoring['exam_sources'] ?? [], $pair) as $source) {
                $sourceDomains[$source['domain'] ?? ''] = true;
            }
        }
        foreach ($this->production['allocation'] as $slot) {
            QueueDocument::check(in_array($slot['knowledge'], $knowledge, true)
                && !array_diff($slot['domains'], $domains)
                && !array_diff($slot['domains'], array_keys($links[$slot['knowledge']] ?? [])), 'queue_plan_scope');
            QueueDocument::check(!$managed || isset($sourceDomains[''])
                || !array_diff($slot['domains'], array_keys($sourceDomains)), 'queue_plan_evidence');
        }
    }

    /**
     * Reopen a fixed original for backup, recovery or the AUT-016-C receiver.
     *
     * @param array<string,mixed> $entry
     * @return array{approval:array<string,mixed>,production:array<string,mixed>,official:array<string,mixed>,index:array<string,mixed>}
     */
    public static function restore(string $private, string $work, array $entry): array
    {
        $request = $entry['request'] ?? null;
        QueueDocument::check(
            is_array($request) && ($request['format'] ?? null) === self::FORMAT,
            'queue_request_changed',
        );
        $pins = $request;
        unset($pins['request_sha256']);
        QueueDocument::check(is_array($entry['production_ref'] ?? null)
            && ($request['production_ref'] ?? null) === $entry['production_ref']
            && ($request['request_sha256'] ?? null) === ImportPackage::digest($pins), 'queue_request_changed');
        foreach (['request_id', 'certification', 'exam', 'requested', 'conditions'] as $key) {
            QueueDocument::check(
                isset($request[$key]) && $request[$key] === ($entry['input'][$key] ?? null),
                'queue_request_changed',
            );
        }
        $snapshot = ProductionSnapshot::restore($private, $entry['production_ref']);
        $approval = $snapshot['approval'] ?? null;
        QueueDocument::check(is_array($approval) && is_array($snapshot['official_index'] ?? null)
            && ($request['approval_sha256'] ?? null) === ImportPackage::digest($approval), 'approval_identity');
        foreach (self::IDENTITY as $key) {
            QueueDocument::check(
                isset($request[$key]) && $request[$key] === ($approval[$key] ?? null),
                'approval_identity',
            );
        }
        self::requireWindow($approval, AutContentPackage::instant($request['prepared_at']));
        QueueDocument::check($approval['rule_version'] === AutQualityRule::BATCH
            && AutQualityRule::validSkillCommit($approval['skill_commit'])
            && AutQualityRule::matchesPolicy(
                $approval,
                AutQualityRule::REQUIRED,
            ), 'approval_identity');
        QueueDocument::check($request['evidence_policy'] === self::policyFor($approval), 'approval_official_index');
        $index = $snapshot['official_index'];
        QueueDocument::check(AutContentPackage::instant($index['acquired_at'])
            <= AutContentPackage::instant($request['prepared_at']), 'official_index');
        $official = (new OfficialExampleIndex($private, $approval, $index))->population();
        QueueDocument::check($request['official_sha256'] === ImportPackage::digest($official), 'official_index');
        ProductionSnapshot::supportPath($work, $request['support']);
        unset($snapshot['approval'], $snapshot['official_index']);
        QueueDocument::check(
            is_array($snapshot['original'] ?? null) && is_string($snapshot['profile_id'] ?? null),
            'queue_configuration',
        );
        $matched = ProductionProfiles::snapshot(
            $snapshot['original'],
            $snapshot['profile_id'],
            $approval['certification'],
            $approval['exam'],
        );
        QueueDocument::check($matched === $snapshot, 'queue_plan_scope');
        self::requireProductionInput($approval, $matched);

        return ['approval' => $approval, 'production' => $snapshot, 'official' => $official, 'index' => $index];
    }
}
