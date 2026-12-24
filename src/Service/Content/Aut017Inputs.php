<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Content\Queue\QueueDocument;

/** Rebuild the inputs that the producer delivered from its issued instructions and slot originals. */
final readonly class Aut017Inputs
{
    private const GROUP_SIZE = 10;

    /**
     * @param array<string,mixed> $binding
     * @param array<string,mixed> $request
     * @param array<string,array<string,mixed>> $sources
     * @param array<int,array<int,array<string,mixed>>> $history
     * @param array<string,mixed>|null $policy
     */
    public function __construct(
        private array $binding,
        private array $request,
        private array $sources,
        private array $history,
        private ?array $policy = null,
    ) {
    }

    /** The first round sends every planned slot. The correction round sends the first-round failures. */
    public function verifyAuthors(): void
    {
        $pair = array_intersect_key($this->request, ['certification' => true, 'exam' => true]);
        $members = Aut017Groups::membership($this->request['plan']);
        $retry = Aut017Groups::retries($members, $this->history);
        foreach ([1, 2] as $revision) {
            $groups = $events = [];
            foreach ($this->request['plan'] as $plan) {
                $number = $plan['number'];
                $initial = $this->history[$number][1] ?? [];
                if ($revision === 2 && !($retry[$number] ?? (self::initialState($initial) === 'FAIL'))) {
                    continue;
                }
                $slot = Aut017Quality::slot($this->request, $plan);
                $group = self::group($number);
                $input = $pair + [
                    'slot' => $slot,
                    'sources' => $this->catalog(array_column($slot['allocation']['evidence'], 'source_code')),
                ];
                if ($revision === 2) {
                    QueueDocument::check(array_key_exists('reason', $initial), 'aut017_input_hash');
                    $input['revision'] = [
                        'draft' => $initial['author']['output'] ?? null, 'reason' => $initial['reason'],
                        'findings' => $initial['revision_findings'] ?? [],
                    ];
                }
                $groups[$group][$number] = $input;
                $author = $this->history[$number][$revision]['author'] ?? null;
                if ($author !== null) {
                    $events[$group][$number][] = $author;
                }
            }
            foreach ($events as $group => $bySlot) {
                $input = $groups[$group];
                $this->verifyGroup('author', $revision, $group, $input, $input, $bySlot);
            }
        }
    }

    /**
     * @param array<string,array<string,mixed>> $shared Prepared comparison rows from support and earlier requests.
     * @param array<int,array<string,mixed>> $first First-round comparison rows.
     * @param array<int,array<string,mixed>> $final Final comparison rows.
     * @param array<int,mixed> $official Verified published official scopes.
     * @return array<int,array{matches:array<int|string,string>,fingerprints:array<int,string>,media_evidence?:array<int|string,string|null>}>
     */
    public function verifyReviews(array $shared, array $first, array $final, array $official, bool $complete): array
    {
        // Inputs for the model used the original scope rows, without the evidence index fields.
        $published = array_map(static fn(array $row): array => array_diff_key(
            $row,
            ['reference' => true, 'observed' => true],
        ), $official);
        $groupContract = $this->binding['quality_rule'] === Aut017Groups::RULE;
        $members = Aut017Groups::membership($this->request['plan']);
        $media = $groupContract || $this->binding['quality_rule'] === Aut017Media::RULE;
        $visual = $groupContract || ($this->request['media_comparison'] ?? null) === Aut017ComparisonMedia::VERSION;
        $featuresFor = static fn(array $row): array => Aut017Comparison::features(
            $row,
            $media,
            $visual,
            $groupContract,
        );
        $sharedFeatures = array_map($featuresFor, $shared);
        $populations = [1 => $first, 2 => $final];
        $declarations = $features = $hashes = [];
        foreach ([['review', 1], ['review', 2], ['recheck', 2]] as [$stage, $revision]) {
            $local = $populations[$revision];
            $pool = $shared + $local;
            $features[$revision] ??= $sharedFeatures + array_map($featuresFor, $local);
            $hashes[$revision] ??= array_map(ImportPackage::digest(...), $local);
            $localFeatures = $features[$revision];
            $localHashes = $hashes[$revision];
            $groups = $events = [];
            foreach ($this->request['plan'] as $plan) {
                $number = $plan['number'];
                $records = $this->history[$number] ?? [];
                $review = $stage === 'review';
                $row = $records[$review ? $revision : 1] ?? [];
                if ($review && isset($row['initial_comparison'])) {
                    QueueDocument::check(
                        $revision === 1 && !isset($records[2])
                        && ($row['initial_comparison']['state'] ?? null) === 'PASS',
                        'aut017_input_hash',
                    );
                }
                if (!isset($row['answer'], $row['disclosure'], $local[$number])) {
                    QueueDocument::check(
                        !$review || (!isset($row['review']) && !isset($row['comparison'])
                            && !isset($row['initial_comparison'])),
                        'aut017_input_hash',
                    );
                    continue;
                }
                if (!$review && (isset($records[2]) || self::initialState($row) !== 'PASS')) {
                    continue;
                }

                $matches = Aut017Comparison::candidates((string)$number, $localFeatures[$number], $localFeatures);
                $declaration = [
                    'matches' => $matches,
                    'fingerprints' => [$number => $localHashes[$number]] + array_intersect_key($localHashes, $matches),
                ];
                if ($visual && !in_array('EXACT', $matches, true)) {
                    $proofs = Aut017ComparisonMedia::proofs($matches, $local[$number], $pool);
                    if ($proofs !== []) {
                        $declaration['media_evidence'] = $proofs;
                    }
                }
                if (!$review) {
                    if (Aut017Quality::same($declarations[$number] ?? null, $declaration)) {
                        QueueDocument::check(!isset($row['initial_comparison']), 'aut017_input_hash');
                        continue;
                    }
                    if (!isset($row['initial_comparison'])) {
                        QueueDocument::check(!$complete, 'aut017_input_hash');
                        continue;
                    }
                }
                $declarations[$number] = $declaration;

                $group = $members === [] ? self::group($number) : $number;
                $exact = in_array('EXACT', $matches, true);
                $item = ['candidate_ids' => $exact ? [] : array_map('strval', array_keys($matches))];
                if ($review) {
                    $peers = Aut017Groups::reviewPeers(
                        $members[$plan['group']['id'] ?? ''] ?? [],
                        $this->history,
                        $revision,
                    );
                    $item['quality'] = $this->qualityInput($row, Aut017Quality::slot($this->request, $plan), $peers);
                    $comparison = $row['initial_comparison'] ?? $row['comparison'] ?? [];
                    $events[$group][$number] = array_filter([$row['review'] ?? null, $comparison['event'] ?? null]);
                } else {
                    $item['target'] = $local[$number];
                    $events[$group][$number] = array_filter([$row['comparison']['event'] ?? null]);
                }
                if ($exact) {
                    $item['mechanical_duplicate'] = true;
                }
                if (isset($declaration['media_evidence'])) {
                    $item['media_evidence'] = $declaration['media_evidence'];
                }
                if ($groupContract || isset($declaration['media_evidence'])) {
                    $item['target'] = $local[$number];
                }
                $groups[$group] ??= ['items' => [], 'candidate_rows' => [], 'official' => $published];
                $groups[$group]['items'][$number] = $item;
                if (!$exact) {
                    $groups[$group]['candidate_rows'] += array_intersect_key($pool, $matches);
                }
            }
            foreach ($groups as $group => $input) {
                $this->verifyGroup($stage, $revision, $group, $input, $input['items'], $events[$group]);
            }
        }

        return $declarations;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $slot
     * @param list<array<string,mixed>> $peers
     * @return array<string,mixed>
     */
    private function qualityInput(array $row, array $slot, array $peers): array
    {
        $references = $row['question']['sources'];
        $checks = Aut017Media::checks(!empty($row['blind']['images']));
        if (isset($row['shared_material'])) {
            array_push($checks, ...Aut017Groups::CHECKS);
        }
        sort($checks, SORT_STRING);

        return array_intersect_key($this->request, ['certification' => true, 'exam' => true]) + [
            'blind' => $row['blind'], 'answer' => $row['answer']['response']['output'],
            'disclosure' => $row['disclosure'], 'slot' => $slot, 'sources' => $references,
            'source_catalog' => $this->catalog(array_column($references, 'code')), 'checks' => $checks,
        ] + (isset($row['figures']) ? ['figures' => $row['author']['output']['figures'],
            'media_assets' => array_column($row['figures'], 'asset')] : []) + (isset($row['shared_material']) ? [
            'group_review' => $peers, 'shared_material' => $row['shared_material'],
            'shared_source' => $row['author']['output']['shared_material'],
        ] : []) + ($this->policy === null ? [] : [
            'production_rights' => Aut017Quality::productionInput($row, $this->policy),
        ]);
    }

    /**
     * @param list<string> $codes
     * @return list<array<string,mixed>>
     */
    private function catalog(array $codes): array
    {
        $rows = [];
        foreach (array_unique($codes) as $code) {
            QueueDocument::check(isset($this->sources[$code]), 'aut017_input_hash');
            $rows[] = $this->sources[$code];
        }

        return $rows;
    }

    /**
     * @param array<mixed> $input
     * @param array<int,array<string,mixed>> $targets
     * @param array<int,array<array<string,mixed>>> $events
     */
    private function verifyGroup(
        string $stage,
        int $revision,
        int $group,
        array $input,
        array $targets,
        array $events,
    ): void {
        $scope = array_intersect_key($this->binding, ['request_uuid' => true, 'attempt_id' => true])
            + compact('stage', 'revision', 'group');
        $hash = ImportPackage::digest(compact('scope', 'input'));
        foreach ($events as $number => $list) {
            $targetHash = ImportPackage::digest($targets[$number]);
            foreach ($list as $event) {
                QueueDocument::check(
                    ($event['input_sha256'] ?? null) === $hash && ($event['target_sha256'] ?? null) === $targetHash,
                    'aut017_input_hash',
                );
            }
        }
    }

    /** @param array<string,mixed> $row */
    private static function initialState(array $row): ?string
    {
        return $row['initial_comparison']['state'] ?? $row['state'] ?? null;
    }

    /** Use the producer's stable ten-slot grouping, including slots with missing responses. */
    private static function group(int $number): int
    {
        return intdiv($number - 1, self::GROUP_SIZE) + 1;
    }
}
