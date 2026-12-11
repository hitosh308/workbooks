<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Content\AutQualityRule;
use App\Service\Content\ImportPackage;
use App\Service\Drive\DriveSettings;

final readonly class QueueProfile
{
    public string $environment;
    public string $generation;
    public string $worker;
    public string $observer;
    public string $method;
    public string $digest;
    public string $officialIndex;
    public string $observerEmail;
    public int $maxRequested;

    /**
     * @param array<string,mixed> $data
     * @param array<string,string> $driveScope
     */
    private function __construct(private array $data, array $driveScope)
    {
        QueueDocument::check(($data['format'] ?? null) === 'aut-queue-profile-1'
            && ($data['environment'] ?? null) === AutQualityRule::ENVIRONMENT
            && QueueDocument::code($data['generation'] ?? null)
            && QueueDocument::code($data['worker'] ?? null) && QueueDocument::code($data['observer'] ?? null)
            && $data['worker'] !== $data['observer']
            && in_array($data['method'] ?? null, ['INDEPENDENT_WITNESS', 'PLATFORM'], true)
            && is_string($data['skill_commit'] ?? null)
            && preg_match('/\A[0-9a-f]{40}\z/', $data['skill_commit']) === 1
            && QueueDocument::digest($data['official_index_sha256'] ?? null)
            && is_string($data['observer_email'] ?? null)
            && filter_var($data['observer_email'], FILTER_VALIDATE_EMAIL)
            && strcasecmp($data['observer_email'], $driveScope['queue_worker_email'] ?? '') !== 0
            && strcasecmp($data['observer_email'], $driveScope['service_account_email'] ?? '') !== 0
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
                && is_int($slot['weight'] ?? null) && $slot['weight'] >= 1 && $slot['weight'] <= 100,
                'queue_configuration',
            );
        }
        $this->environment = $data['environment'];
        $this->generation = $data['generation'];
        $this->worker = $data['worker'];
        $this->observer = $data['observer'];
        $this->method = $data['method'];
        $this->officialIndex = $data['official_index_sha256'];
        $this->observerEmail = $data['observer_email'];
        $this->maxRequested = $data['max_requested'];
        $this->digest = ImportPackage::digest(['profile' => $data, 'drive' => $driveScope]);
    }

    /** Load the staging owner policy from a fixed private file. */
    public static function load(string $private, ?DriveSettings $drive = null): self
    {
        return new self(QueueDocument::read($private . '/aut-queue-profile.json', 65536), $drive?->queueScope() ?? []);
    }

    /** @return array<string,string> */
    public function identity(): array
    {
        return [
            'environment' => $this->environment, 'certification' => AutQualityRule::CERTIFICATION,
            'exam' => AutQualityRule::EXAM, 'rule_version' => AutQualityRule::VERSION,
            'approval_ref' => AutQualityRule::APPROVAL, 'skill_commit' => $this->data['skill_commit'],
        ];
    }

    /**
     * Weighted allocation with stable ties in the approved order.
     *
     * @param array<string,mixed> $coverage
     * @return array<string,array<string,mixed>>
     */
    public function plan(int $requested, array $coverage): array
    {
        $allocation = $this->data['allocation'];
        $byKnowledge = [];
        foreach ($coverage['exam_knowledge'] ?? [] as $row) {
            if ($row['certification'] === AutQualityRule::CERTIFICATION && $row['exam'] === AutQualityRule::EXAM) {
                $byKnowledge[$row['knowledge']] = $row['active_inclusions'];
            }
        }
        $links = [];
        foreach ($coverage['domain_knowledge'] ?? [] as $row) {
            if ($row['certification'] === AutQualityRule::CERTIFICATION && $row['exam'] === AutQualityRule::EXAM) {
                $links[$row['knowledge']][$row['domain']] = true;
            }
        }
        foreach ($allocation as $slot) {
            QueueDocument::check(isset($byKnowledge[$slot['knowledge']])
                && !array_diff($slot['domains'], array_keys($links[$slot['knowledge']] ?? [])), 'queue_plan_scope');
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
