<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Content\AutQualityRule;
use App\Service\Content\ImportPackage;
use App\Service\Drive\DriveSettings;

final readonly class QueueProfile
{
    public const WORK_PROCESS = 'WORK_PROCESS';
    public const PUBLIC_REFERENCE = 'PUBLIC_SOURCE_REVIEW';
    public const RETAINED_ORIGINAL = 'RETAINED_ORIGINAL';
    public const EVIDENCE_RULE = 'AUT010-EVIDENCE-1';

    public bool $batch;
    public string $environment;
    public string $generation;
    public string $worker;
    public ?string $observer;
    public string $method;
    public string $digest;
    public string $officialIndex;
    public ?string $observerEmail;
    public string $officialMode;
    public int $maxRequested;

    /**
     * @param array<string,mixed> $data
     * @param array<string,string> $driveScope
     */
    private function __construct(private array $data, array $driveScope)
    {
        $format = $data['format'] ?? null;
        $method = $data['method'] ?? null;
        $this->batch = $format === 'aut-queue-profile-3';
        $versioned = ($format === 'aut-queue-profile-2' || $this->batch)
            && ($data['evidence_rule'] ?? null) === self::EVIDENCE_RULE
            && in_array($data['official_mode'] ?? null, [self::RETAINED_ORIGINAL, self::PUBLIC_REFERENCE], true);
        $legacy = $format === 'aut-queue-profile-1'
            && !array_key_exists('evidence_rule', $data) && !array_key_exists('official_mode', $data);
        $work = $versioned && $method === self::WORK_PROCESS;
        QueueDocument::check(($legacy || $versioned)
            && (!$this->batch || ($work && ($data['max_requested'] ?? null) === 50
                && ($data['rule_version'] ?? null) === AutQualityRule::BATCH
                && ($data['approval_ref'] ?? null) === AutQualityRule::BATCH_APPROVAL))
            && ($work
                ? !array_key_exists('observer', $data) && !array_key_exists('observer_email', $data)
                : self::independentObserver($data, $driveScope))
            && ($data['environment'] ?? null) === AutQualityRule::ENVIRONMENT
            && QueueDocument::code($data['generation'] ?? null)
            && QueueDocument::code($data['worker'] ?? null)
            && AutQualityRule::validSkillCommit($data['skill_commit'] ?? null)
            && QueueDocument::digest($data['official_index_sha256'] ?? null)
            && is_int($data['max_requested'] ?? null) && $data['max_requested'] >= 1 && $data['max_requested'] <= 500
            && is_array($data['allocation'] ?? null) && array_is_list($data['allocation'])
            && count($data['allocation']) >= 1 && count($data['allocation']) <= 100, 'queue_configuration');
        foreach ($data['allocation'] as $slot) {
            QueueDocument::check(
                is_array($slot)
                && QueueDocument::code($slot['knowledge'] ?? null)
                && is_array($slot['domains'] ?? null) && array_is_list($slot['domains']) && $slot['domains']
                && !array_filter($slot['domains'], static fn($v) => !QueueDocument::code($v))
                && count(array_unique($slot['domains'])) === count($slot['domains'])
                && in_array($slot['difficulty'] ?? null, ['BASIC', 'STANDARD', 'ADVANCED'], true)
                && is_int($slot['choice_count'] ?? null) && $slot['choice_count'] >= 2 && $slot['choice_count'] <= 20
                && is_string($slot['learning_goal'] ?? null) && trim($slot['learning_goal']) !== ''
                && is_array($slot['syllabus_ids'] ?? null) && array_is_list($slot['syllabus_ids'])
                && $slot['syllabus_ids'] && !array_filter(
                    $slot['syllabus_ids'],
                    static fn($v) => !is_string($v) || trim($v) === '',
                )
                && (!$this->batch || $slot['choice_count'] === 4)
                && is_int($slot['weight'] ?? null) && $slot['weight'] >= 1 && $slot['weight'] <= 100,
                'queue_configuration',
            );
        }
        $this->environment = $data['environment'];
        $this->generation = $data['generation'];
        $this->worker = $data['worker'];
        $this->observer = $data['observer'] ?? null;
        $this->method = $data['method'];
        $this->officialIndex = $data['official_index_sha256'];
        $this->observerEmail = $data['observer_email'] ?? null;
        $this->officialMode = $versioned ? $data['official_mode'] : self::RETAINED_ORIGINAL;
        $this->maxRequested = $data['max_requested'];
        $this->digest = ImportPackage::digest(['profile' => $data, 'drive' => $driveScope]);
    }

    /**
     * Require a separate approved Drive principal for independently acquired observations.
     *
     * @param array<string,mixed> $data
     * @param array<string,string> $driveScope
     */
    private static function independentObserver(array $data, array $driveScope): bool
    {
        $email = $data['observer_email'] ?? null;

        return in_array($data['method'] ?? null, ['INDEPENDENT_WITNESS', 'PLATFORM'], true)
            && QueueDocument::code($data['observer'] ?? null)
            && ($data['worker'] ?? null) !== $data['observer']
            && is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)
            && strcasecmp($email, $driveScope['queue_worker_email'] ?? '') !== 0
            && strcasecmp($email, $driveScope['service_account_email'] ?? '') !== 0;
    }

    /** @return array<string,string> */
    public function evidencePolicy(): array
    {
        return $this->data['format'] !== 'aut-queue-profile-1' ? [
            'rule' => self::EVIDENCE_RULE,
            'method' => $this->method,
            'official_mode' => $this->officialMode,
            'official_index_sha256' => $this->officialIndex,
        ] : [];
    }

    /** Load the staging owner policy from a fixed private file. */
    public static function load(string $private, ?DriveSettings $drive = null): self
    {
        return new self(QueueDocument::read($private . '/aut-queue-profile.json', 65536), $drive?->queueScope() ?? []);
    }

    /** @return array<string,mixed> */
    public function production(): array
    {
        return $this->data['production_snapshot'] ?? ['allocation' => $this->data['allocation']];
    }

    /** Explicit server selection; missing/unknown sources never fall back to JSON. */
    public function productionSource(): string
    {
        $source = $this->data['production_source'] ?? null;
        QueueDocument::check(in_array($source, ['json', 'sheets'], true), 'queue_configuration');

        return $source;
    }

    /** Restore only production inputs. All trust settings still come from the private server file.
     *
     * @param array<string,mixed> $snapshot
     * @param array<string,string> $scope
     */
    public function withProduction(array $snapshot, array $scope): self
    {
        QueueDocument::check(is_array($snapshot['allocation'] ?? null), 'queue_configuration');
        $data = $this->data;
        $data['allocation'] = $snapshot['allocation'];
        $data['production_snapshot'] = $snapshot;
        unset($data['production_source'], $data['profile_id']);

        return new self($data, $scope);
    }

    /** @return array<string,string> */
    public function identity(): array
    {
        return [
            'environment' => $this->environment, 'certification' => AutQualityRule::CERTIFICATION,
            'exam' => AutQualityRule::EXAM,
            'rule_version' => $this->batch ? AutQualityRule::BATCH : AutQualityRule::VERSION,
            'approval_ref' => $this->batch ? AutQualityRule::BATCH_APPROVAL : AutQualityRule::APPROVAL,
            'skill_commit' => $this->data['skill_commit'],
        ];
    }

    /**
     * Weighted allocation with stable ties in the approved order.
     *
     * @param array<string,mixed> $coverage
     * @param array<string,string>|null $scope Approved request identity for the versioned queue
     * @return array<string,array<string,mixed>>
     */
    public function plan(int $requested, array $coverage, ?array $scope = null): array
    {
        QueueDocument::check(!$this->batch || $requested === 50, 'queue_counts');
        $allocation = $this->data['allocation'];
        $identity = $scope ?? $this->identity();
        $certification = $identity['certification'];
        $exam = $identity['exam'];
        $pair = static fn(array $row): bool => ($row['certification'] ?? null) === $certification
            && ($row['exam'] ?? null) === $exam;
        $byKnowledge = [];
        foreach ($coverage['exam_knowledge'] ?? [] as $row) {
            if ($pair($row)) {
                $byKnowledge[$row['knowledge']] = $row['active_inclusions'];
            }
        }
        $links = [];
        foreach ($coverage['domain_knowledge'] ?? [] as $row) {
            if ($pair($row)) {
                $links[$row['knowledge']][$row['domain']] = true;
            }
        }
        foreach ($allocation as $slot) {
            QueueDocument::check(isset($byKnowledge[$slot['knowledge']])
                && !array_diff($slot['domains'], array_keys($links[$slot['knowledge']] ?? [])), 'queue_plan_scope');
        }
        if ($this->batch) {
            $active = static fn(array $row): bool => in_array($row['status'] ?? null, ['DRAFT', 'PUBLISHED'], true);
            $activePair = static fn(array $row): bool => $active($row) && $pair($row);
            $activeCertification = static fn(array $row): bool => $active($row)
                && ($row['certification'] ?? null) === $certification;
            // Knowledge masters are global. The links above must establish membership in this exact exam version.
            $activeKnowledge = static fn(array $row): bool => $active($row)
                && ($row['certification'] ?? $certification) === $certification
                && ($row['exam'] ?? $exam) === $exam;
            QueueDocument::check(array_filter($coverage['certifications'] ?? [], $activeCertification)
                && array_filter($coverage['exam_versions'] ?? [], $activePair), 'queue_plan_scope');
            $domains = array_column(array_filter($coverage['exam_domains'] ?? [], $activePair), 'domain');
            $knowledge = array_column(array_filter($coverage['knowledge_items'] ?? [], $activeKnowledge), 'knowledge');
            foreach ($allocation as $slot) {
                QueueDocument::check(in_array($slot['knowledge'], $knowledge, true)
                    && !array_diff($slot['domains'], $domains), 'queue_plan_scope');
            }
        }
        $weights = array_column($allocation, 'weight');
        $total = array_sum($weights);
        $scores = array_fill(0, count($weights), 0);
        $plan = [];
        for ($number = 1; $number <= $requested; $number++) {
            $best = 0;
            foreach ($weights as $index => $weight) {
                $scores[$index] += $weight;
                $knowledge = $allocation[$index]['knowledge'];
                $bestKnowledge = $allocation[$best]['knowledge'];
                if (
                    $scores[$index] > $scores[$best]
                    || ($scores[$index] === $scores[$best] && $byKnowledge[$knowledge] < $byKnowledge[$bestKnowledge])
                ) {
                    $best = $index;
                }
            }
            $scores[$best] -= $total;
            $byKnowledge[$allocation[$best]['knowledge']]++;
            $slot = array_intersect_key($allocation[$best], array_flip([
                'knowledge', 'domains', 'difficulty', 'choice_count', 'learning_goal', 'syllabus_ids',
            ]));
            $plan[sprintf('P%04d', $number)] = $slot + ['sort_order' => $number, 'practice_only' => false];
        }

        return $plan;
    }
}
