<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Content\Queue\QueueDocument;
use App\Service\Question\QuestionMarkdown;

final class Aut017Groups
{
    public const RULE = 'AUT012-PRE-GROUP-1.0';
    public const COMPARISON = 'visual-group-1';
    public const REQUEST = 'aut017-request-3';
    public const CHECK = 'SHARED_MATERIAL';
    public const CHECKS = [
        self::CHECK, 'GROUP_QUESTION_ALIGNMENT', 'GROUP_INDEPENDENT_ANSWER', 'GROUP_ANSWER_LEAK',
        'GROUP_DATA_ACCURACY', 'GROUP_MATERIAL_ACCESSIBILITY', 'GROUP_MEMBERSHIP', 'GROUP_DISTINCT_JUDGMENT',
    ];
    public const METHOD = 'nfkc-casefold-bigram-jaccard-55-group-v1';

    /** Resolve the ZIP contract from the fixed quality rule. */
    public static function version(string $rule): int
    {
        return match ($rule) {
            self::RULE => 3,
            Aut017Media::RULE => 2,
            default => 1,
        };
    }

    /**
     * @param list<int> $members
     * @param array<int,array<int,array<string,mixed>>> $history
     * @return list<array<string,mixed>>
     */
    public static function reviewPeers(array $members, array $history, int $revision): array
    {
        $peers = [];
        foreach ($members as $number) {
            $peer = $history[$number][$revision] ?? [];
            QueueDocument::check(isset($peer['question'], $peer['answer']), 'aut017_shared_material');
            $images = [];
            foreach ($peer['figures'] ?? [] as $figure) {
                $images[] = array_intersect_key($figure['asset'], ['file' => true, 'code' => true]) + $figure['bytes'];
            }
            $peers[] = ['position' => count($peers) + 1, 'question' => $peer['question'], 'images' => $images];
        }

        return $peers;
    }

    /**
     * @param list<array<string,mixed>> $plan
     * @return array<string,list<int>>
     */
    public static function membership(array $plan): array
    {
        $groups = [];
        foreach ($plan as $slot) {
            if (isset($slot['group'])) {
                $groups[$slot['group']['id']][] = $slot['number'];
            }
        }

        return $groups;
    }

    /**
     * @param array<string,list<int>> $groups
     * @param array<int,array<int,array<string,mixed>>> $history
     * @return array<int,bool> Eligibility for the correction round.
     */
    public static function retries(array $groups, array $history): array
    {
        $retry = [];
        foreach ($groups as $numbers) {
            $authored = false;
            $needsCorrection = false;
            foreach ($numbers as $number) {
                $row = $history[$number][1] ?? [];
                $authored = $authored || isset($row['author']);
                $state = $row['initial_comparison']['state'] ?? $row['state'] ?? null;
                $needsCorrection = $needsCorrection || $state !== 'PASS';
            }
            foreach ($numbers as $number) {
                $retry[$number] = $authored && $needsCorrection;
            }
        }

        return $retry;
    }

    /**
     * @param array<string,list<int>> $groups
     * @param array<int,array<int,array<string,mixed>>> $history
     */
    public static function verifyRounds(array $groups, array $history): void
    {
        foreach ($groups as $numbers) {
            foreach ([1, 2] as $revision) {
                $records = array_map(static fn(int $n): array => $history[$n][$revision] ?? [], $numbers);
                $material = array_column($records, 'shared_material');
                if ($material === []) {
                    continue;
                }
                QueueDocument::check(count($material) === count($numbers), 'aut017_shared_material');
                $fields = array_fill_keys(['context_id', 'input_sha256', 'sent_at', 'received_at'], true);
                $author = array_intersect_key($records[0]['author'] ?? [], $fields);
                $latest = null;
                foreach ($records as $row) {
                    QueueDocument::check(
                        Aut017Quality::same($row['shared_material'], $material[0]),
                        'aut017_shared_material',
                    );
                    QueueDocument::check(
                        count($author) === count($fields)
                        && Aut017Quality::same(array_intersect_key($row['author'] ?? [], $fields), $author),
                        'aut017_context',
                    );
                    if (isset($row['answer'])) {
                        $instant = AutContentPackage::instant($row['answer']['fixed_at']);
                        $latest = $latest === null || $instant > $latest ? $instant : $latest;
                    }
                }
                $opened = array_column($records, 'disclosure');
                if ($opened !== []) {
                    QueueDocument::check(
                        count($opened) === count($numbers)
                        && $latest !== null && count(array_column($records, 'answer')) === count($numbers),
                        'aut017_context',
                    );
                    foreach ($opened as $item) {
                        QueueDocument::check(
                            $latest <= AutContentPackage::instant($item['disclosed_at']),
                            'aut017_context',
                        );
                    }
                }
            }
        }
    }

    /**
     * @param array<string,list<int>> $groups
     * @param array<int,string> $states
     * @return array<int,string>
     */
    public static function states(array $groups, array $states): array
    {
        foreach ($groups as $numbers) {
            $members = array_intersect_key($states, array_fill_keys($numbers, true));
            $passed = array_keys($members, 'PASS', true);
            if (count($passed) === count($numbers)) {
                continue;
            }
            foreach ($members as $number => $state) {
                if ($state === 'PASS') {
                    $states[$number] = 'HELD';
                }
            }
        }

        return $states;
    }

    /**
     * @param array<string,mixed> $draft
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function comparisonDraft(array $draft, array $row): array
    {
        $material = $row['shared_material'] ?? null;
        if ($material === null) {
            unset($draft['comparison_version'], $draft['comparison_media']);
            $draft['shared_material'] = ['body' => '', 'media' => []];

            return $draft;
        }
        $materialFields = ['body' => true, 'media' => true, 'material_sha256' => true];
        $draft['shared_material'] = array_intersect_key($material, $materialFields);
        $draft['comparison_version'] = ['local_id' => $row['question']['local_id'],
            'revision' => $row['revision'], 'sha256' => $row['question_sha256']];
        foreach ($material['figures'] as $index => $figure) {
            $draft['comparison_media'][] = [
                'sha256' => $figure['bytes']['sha256'],
                'data' => $row['author']['output']['shared_material']['figures'][$index]['data'],
            ];
        }

        return $draft;
    }

    /**
     * @param list<array<string,mixed>> $groups
     * @return array<string,array<string,mixed>>
     */
    public static function registeredMaterials(array $groups): array
    {
        $index = [];
        foreach ($groups as $group) {
            QueueDocument::check(QueueDocument::digest($group['material_sha256'] ?? null), 'aut017_shared_material');
            foreach ($group['members'] as $member) {
                $key = $group['certification'] . '/' . $member['question'] . '/' . $member['version_no'];
                QueueDocument::check(!isset($index[$key]), 'aut017_shared_material');
                $fields = ['body' => true, 'media' => true, 'material_sha256' => true];
                $index[$key] = array_intersect_key($group, $fields);
            }
        }

        return $index;
    }

    /**
     * @param array<string,mixed> $row
     * @return array{array<string,mixed>,list<array<string,mixed>>}
     */
    public static function blindMaterial(array $row): array
    {
        $shared = $row['shared_material'] ?? null;
        if ($shared === null) {
            return [[], []];
        }
        $digest = ImportPackage::digest([
            'body' => $shared['body'], 'media' => $shared['media'],
            'images' => array_column($shared['figures'], 'bytes'),
        ]);
        $images = array_map(static fn(array $figure): array => [
            'code' => $figure['asset']['code'], 'file' => $figure['asset']['file'],
        ] + $figure['bytes'], $shared['figures']);

        return [['shared_material' => ['body' => $shared['body'], 'sha256' => $digest]], array_values($images)];
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $binding
     * @param array<string,string> $files
     * @return list<string>
     */
    public static function verifyMaterial(array $row, array $binding, string $group, array $files): array
    {
        $draft = $row['author']['output']['shared_material'] ?? [];
        $material = $row['shared_material'];
        $figures = $material['figures'];
        QueueDocument::check(
            Aut017Quality::texts($draft, ['body']) && is_array($draft['media'] ?? null)
            && !array_diff_key($draft, ['body' => true, 'media' => true, 'figures' => true])
            && is_array($figures) && array_is_list($figures) && count($draft['media']) === count($figures),
            'aut017_shared_material',
        );
        $paths = [];
        $definition = $draft + ['explanation' => '', 'choices' => []];
        $codes = array_column(array_column($figures, 'asset'), 'code');
        if ($figures !== []) {
            $paths = Aut017Media::verifyFigures(
                ['revision' => $row['revision'], 'figures' => $figures],
                $draft,
                $binding,
                $group,
                $files,
            );
            $replace = static fn(string $code): string => "![](media:$code)";
            $replacements = array_combine(array_map($replace, $draft['media']), array_map($replace, $codes));
            $definition = Aut017Media::replaceCodes($definition, $replacements);
            $definition['media'] = $codes;
            Aut017Media::presentation($definition, $figures);
        } else {
            QueueDocument::check(!isset($draft['figures'])
                && (new QuestionMarkdown())->render($draft['body'])['violations'] === [], 'aut017_shared_material');
        }
        $assets = array_map(static fn(array $figure): array => $figure['asset']
            + ['content_hash' => hex2bin($figure['bytes']['sha256'])], $figures);
        QueueDocument::check(Aut017Quality::same($material, [
            'body' => $definition['body'], 'media' => $definition['media'], 'figures' => $figures,
            'material_sha256' => QuestionContent::materialDigest($definition['body'], $assets),
        ]), 'aut017_shared_material');

        return $paths;
    }

    /**
     * @param array<string,mixed> $binding
     * @param list<int> $numbers
     * @param array<int,array<string,mixed>> $records
     * @return array<string,mixed>
     */
    public static function projection(array $binding, string $id, array $numbers, array $records): array
    {
        $material = $records[$numbers[0]]['shared_material'];
        $members = [];
        foreach ($numbers as $number) {
            QueueDocument::check(isset($records[$number]) && Aut017Quality::same(
                $material,
                $records[$number]['shared_material'] ?? null,
            ), 'aut017_shared_material');
            $members[] = [
                'question' => $records[$number]['question']['local_id'],
                'version_no' => 1, 'position' => count($members) + 1,
            ];
        }

        return array_intersect_key($binding, ['certification' => true, 'exam' => true]) + [
            'code' => 'g-' . substr(hash('sha256', $binding['attempt_id'] . '/' . $id), 0, 32),
            'version_no' => 1, 'body' => $material['body'], 'media' => $material['media'], 'members' => $members,
        ];
    }
}
