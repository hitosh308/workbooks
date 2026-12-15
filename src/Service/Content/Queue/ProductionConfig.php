<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Content\AutContentPackage;
use App\Service\Content\ImportPackage;
use App\Service\Drive\ProductionProfiles;
use DateTimeImmutable;

final readonly class ProductionConfig
{
    private ProductionConfigStore $store;

    /** Bind the operation to the existing version 3 Sheets profile. */
    public function __construct(
        private string $private,
        private QueueProfile $profile,
        private string $root,
        private int $transferLimit,
    ) {
        QueueDocument::check($profile->batch && $profile->productionSource() === 'sheets', 'queue_configuration');
        $this->store = new ProductionConfigStore($private);
    }

    /**
     * @param array<string,mixed> $master
     * @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    public function inspect(ProductionConfigInput $candidate, string $originals, array $master, array $raw): array
    {
        $index = $candidate->official();
        $pair = $candidate->pair();
        $legacy = $this->profile->identity();
        QueueDocument::check($pair !== array_intersect_key($legacy, $pair), 'config_legacy_scope');
        $sheets = ProductionConfigSheets::plan($raw, $candidate);
        $reviewSha = ImportPackage::digest([
            'input_sha256' => $candidate->sha,
            'masters' => array_diff_key($master, ['coverage' => true]),
        ]);
        $approval = $candidate->approval(ProductionProfiles::digest($sheets['snapshot']), $reviewSha);
        $retainedBytes = array_sum(array_column($index['sources'], 'size', 'sha256'));
        QueueDocument::check($retainedBytes <= $this->transferLimit, 'config_transfer_capacity');
        $comparison = new OfficialExampleIndex($this->private, $approval, $index, $originals);
        $this->requireSkill($approval['skill_commit']);
        $starts = AutContentPackage::instant($approval['starts_at']);
        $stops = $approval['stops_at'] === null ? null : AutContentPackage::instant($approval['stops_at']);
        QueueDocument::check($stops === null || $starts < $stops, 'approval_window');
        if ($approval['official_mode'] === QueueProfile::RETAINED_ORIGINAL) {
            foreach ($index['sources'] as $source) {
                QueueDocument::check(AutContentPackage::instant($source['checked_at'])
                    <= AutContentPackage::instant($index['acquired_at'])
                    && AutContentPackage::instant($source['acquired_at'])
                    <= AutContentPackage::instant($index['acquired_at']), 'official_index');
            }
        }
        $issues = ProductionConfigMaster::issues($master, $candidate->data['allocations'], $index);
        if ($issues !== []) {
            return ['operation' => 'ERROR', 'pair' => $pair, 'issues' => $issues];
        }

        $plan = $this->profile->withProduction($sheets['snapshot'], [])->plan(50, $master['coverage'], $pair);
        $members = [$plan, $index, $sheets['snapshot'] + ['approval' => $approval, 'official_index' => $index]];
        $knownBytes = array_sum(array_map(
            static fn(array $member): int => strlen(json_encode($member, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
            $members,
        ));
        QueueDocument::check($retainedBytes + $knownBytes <= $this->transferLimit, 'config_transfer_capacity');
        $state = $this->store->state($pair);
        $this->store->replaceApproval($state['document'], $pair, $approval);
        $before = ProductionConfigStore::fingerprint($state['approval'], $state['index_sha256']);
        $after = ProductionConfigStore::fingerprint($approval, $approval['official_index_sha256']);
        $counts = ['domain' => [], 'difficulty' => [], 'knowledge' => []];
        foreach ($plan as $slot) {
            foreach ($slot['domains'] as $domain) {
                $counts['domain'][$domain] = ($counts['domain'][$domain] ?? 0) + 1;
            }
            foreach (['difficulty', 'knowledge'] as $key) {
                $counts[$key][$slot[$key]] = ($counts[$key][$slot[$key]] ?? 0) + 1;
            }
        }
        $allocatedDomains = array_keys($counts['domain']);
        $allocatedKnowledge = array_keys($counts['knowledge']);
        $coverage = [
            'domains_without_planned_questions' => array_values(array_diff(
                array_keys(array_column($master['domains'], null, 'code')),
                $allocatedDomains,
            )),
            'knowledge_without_planned_questions' => array_values(array_diff(
                array_keys(array_column($master['knowledge'], null, 'code')),
                $allocatedKnowledge,
            )),
        ];

        return [
            'operation' => match (true) {
                $sheets['before'] === $sheets['after'] && $before === $after => 'UNCHANGED',
                $before['approval_sha256'] === null && $before['index_sha256'] === null
                    && $sheets['edits']['Profiles'][0]['before'] === [] => 'ADD',
                default => 'UPDATE',
            },
            'pair' => $pair,
            'issues' => [],
            'coverage' => $coverage,
            'planned' => $counts,
            'plan' => $plan,
            'sheet_edits' => $sheets['edits'],
            'sheet_version' => $raw['version'],
            'private' => [
                ProductionApprovals::FILE => ['before' => $state['approval'], 'after' => $approval],
                'aut-official/' . $pair['certification'] . '/' . $pair['exam'] . '/index.json' => [
                    'before_sha256' => $state['index_sha256'], 'after_sha256' => $approval['official_index_sha256'],
                    'before' => $state['index'] === null
                        ? null : self::indexSummary(QueueDocument::decode($state['index'])),
                    'after' => self::indexSummary($index),
                    'comparison_sha256' => ImportPackage::digest($comparison->population()),
                    'originals' => array_column($index['sources'], 'original'),
                ],
            ],
            'confirmation' => [
                'input_sha256' => $candidate->sha, 'master_sha256' => ImportPackage::digest($master),
                'queue_profile_sha256' => $this->profile->digest, 'transfer_limit' => $this->transferLimit,
                'sheets_before_sha256' => ImportPackage::digest($sheets['before']),
                'sheets_after_sha256' => ImportPackage::digest($sheets['after']),
                'private_before' => $before,
            ],
        ];
    }

    /**
     * Require the exact reviewed master, private state and resulting sheet contents under deploy.lock.
     *
     * @param array<string,mixed> $report freshly computed
     * @param array<string,mixed> $approval explicit owner decision
     * @param array<string,mixed> $confirmed original dry run's confirmation
     * @return array<string,mixed>
     */
    public function apply(
        ProductionConfigInput $candidate,
        string $originals,
        array $report,
        array $approval,
        array $confirmed,
    ): array {
        $this->store->requireStopped();
        $state = (new BatchQueue($this->private, $this->profile))->state();
        QueueDocument::check($state['active'] === null && !isset($state['outbox']), 'queue_drain');
        QueueDocument::check(ImportPackage::digest($approval) === ImportPackage::digest($candidate->pair()
            + $candidate->data['approval_candidate']), 'config_owner_approval');
        $live = $report['confirmation'] ?? null;
        QueueDocument::check(
            is_array($live) && isset($confirmed['private_before'], $confirmed['sheets_before_sha256']),
            'config_conflict',
        );
        QueueDocument::check($live['sheets_after_sha256'] === $live['sheets_before_sha256'], 'config_sheet_readback');
        $live['sheets_before_sha256'] = $confirmed['sheets_before_sha256'];
        $live['private_before'] = $confirmed['private_before'];
        QueueDocument::check($confirmed === $live, 'config_conflict');
        $row = $report['private'][ProductionApprovals::FILE]['after'];
        $result = $this->store->apply($candidate->pair(), $row, $candidate->official(), $originals, $live);

        return ['operation' => $result, 'pair' => $candidate->pair(), 'approval' => $row,
            'sheet_version' => $report['sheet_version']];
    }

    /**
     * Generate a pasteable Queue row or confirm its readback without reserving or issuing an ID.
     *
     * @param array<string,mixed> $report
     * @param list<list<mixed>> $queueRows
     * @return array<string,mixed>
     */
    public function queue(array $report, array $queueRows, string $id, int $priority): array
    {
        QueueDocument::check(
            $this->store->pending() === null && ($report['operation'] ?? null) === 'UNCHANGED',
            'config_unapplied',
        );
        $pair = $report['pair'];
        $row = $report['private'][ProductionApprovals::FILE]['after'];
        $now = new DateTimeImmutable();
        QueueDocument::check(AutContentPackage::instant($row['starts_at']) <= $now
            && ($row['stops_at'] === null || $now < AutContentPackage::instant($row['stops_at'])), 'approval_scope');
        new OfficialExampleIndex($this->private, $row);
        $journal = new BatchQueue($this->private, $this->profile);
        $journal->legacy();
        $state = $journal->state();
        QueueDocument::check(
            !isset($state['entries'][$id]) && !in_array($id, $state['used'], true),
            'queue_request_used',
        );

        $cells = [$id, $priority, $pair['certification'], $pair['exam'], 50, 'AUT-016', true];
        ProductionQueue::parseInput($cells, 50);
        QueueDocument::check(
            array_shift($queueRows) === ProductionQueue::INPUTS && count($queueRows) <= 500,
            'queue_sheet',
        );
        $seen = [];
        foreach ($queueRows as $existing) {
            if ($existing === [] || $existing === ['']) {
                continue;
            }
            $input = ProductionQueue::parseInput($existing, 500);
            QueueDocument::check(!isset($seen[$input['request_id']]), 'queue_duplicate');
            $seen[$input['request_id']] = $existing;
        }
        QueueDocument::check(!isset($seen[$id]) || $seen[$id] === $cells, 'queue_duplicate');
        QueueDocument::check(isset($seen[$id]) || count($queueRows) < 500, 'queue_capacity');

        return ['operation' => isset($seen[$id]) ? 'READ_BACK' : 'ADD', 'header' => ProductionQueue::INPUTS,
            'row' => $cells, 'tsv' => ProductionConfigSheets::tsv($cells), 'sheet_version' => $report['sheet_version']];
    }

    /**
     * Include review metadata in the report without copying retained example text into it.
     *
     * @param array<string,mixed> $index
     * @return array<string,mixed>
     */
    private static function indexSummary(array $index): array
    {
        $summary = array_intersect_key($index, array_flip(['format', 'status', 'basis', 'acquired_at', 'count']));
        $fields = array_flip(['id', 'url', 'edition', 'scope', 'terms', 'checked_by', 'checked_at', 'result', 'count']);
        $sources = $index['sources'] ?? [];
        if (is_array($sources)) {
            $summary['sources'] = array_map(
                static fn(array $row): array => array_intersect_key($row, $fields),
                array_filter($sources, 'is_array'),
            );
        }

        return $summary;
    }

    /** Check that the deployed checkout has the exact generic Work revision. */
    private function requireSkill(string $sha): void
    {
        QueueDocument::check(preg_match('/\A[a-f0-9]{40}\z/', $sha) === 1, 'config_skill_commit');
        $skill = 'tools/content/skills/shikakumo-preregistration/';
        $objects = [$sha => 'commit', "$sha:{$skill}SKILL.md" => 'blob', "$sha:{$skill}approved_request.py" => 'blob'];
        foreach ($objects as $object => $type) {
            $process = proc_open(['git', '--no-optional-locks', 'cat-file', '-t', (string)$object], [
                0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w'],
            ], $pipes, $this->root);
            QueueDocument::check(is_resource($process), 'config_skill_commit');
            $actual = stream_get_contents($pipes[1], 16);
            fclose($pipes[1]);
            QueueDocument::check(proc_close($process) === 0 && $actual === $type . "\n", 'config_skill_commit');
        }
    }
}
