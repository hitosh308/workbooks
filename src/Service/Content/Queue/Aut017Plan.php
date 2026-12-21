<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Admin\CatalogImportInput;
use App\Service\Admin\CatalogImportProduction;
use App\Service\Content\Aut017Media;
use App\Service\Content\ImportPackage;

final class Aut017Plan
{
    public const GROUP_LIMIT = 5;

    /**
     * Find the closest realizable number of grouped slots. Ties prefer fewer grouped slots,
     * then the configured size order. Only a 100% setting requires every slot to be grouped.
     *
     * @param array<string,mixed> $settings
     * @return list<int>|null Group sizes, or null when an all-group reservation cannot be made.
     */
    public static function groupSizes(int $count, array $settings): ?array
    {
        $groups = $settings['question_groups'] ?? [];
        $percentage = $groups['percentage'] ?? 0;
        if ($percentage === 0) {
            return [];
        }
        $partitions = [[]];
        $best = 0;
        for ($number = 1; $number <= $count; $number++) {
            foreach ($groups['sizes'] as $size) {
                if (isset($partitions[$number - $size])) {
                    $partitions[$number] = [$size, ...$partitions[$number - $size]];
                    break;
                }
            }
            if (
                isset($partitions[$number]) && abs($number * 100 - $percentage * $count)
                < abs($best * 100 - $percentage * $count)
            ) {
                $best = $number;
            }
        }

        return $percentage === 100 ? ($partitions[$count] ?? null) : $partitions[$best];
    }

    /** @param array<string,mixed> $settings */
    public static function reservationError(int $count, array $settings): ?string
    {
        $sizes = self::groupSizes($count, $settings);

        return match (true) {
            $sizes === null => 'aut017_group_count',
            $sizes !== [] && $count > self::GROUP_LIMIT => 'aut017_group_limit',
            Aut017Media::rule($settings) === Aut017Media::RULE && $count > Aut017Media::PILOT_LIMIT
                => 'aut017_media_limit',
            default => null,
        };
    }

    /** Translate reservation constraints for input errors and issue history. */
    public static function reservationMessage(string $reason): string
    {
        return match ($reason) {
            'aut017_group_count' => '指定問数を承認済みの大問の小問数で構成できません。',
            'aut017_group_limit' => '大問を含む依頼は、小問と独立問題を合わせて5問以内にしてください。',
            'aut017_media_limit' => '画像必須形式を含む設定は、1回の依頼を5問以内にしてください。',
            default => '制作問数を確認してください。',
        };
    }

    /** @param array<string,mixed> $request */
    public static function verifyGroups(array $request): void
    {
        $plan = $request['plan'];
        $settings = $request['settings'];
        $sizes = self::groupSizes($request['question_count'], $settings);
        QueueDocument::check(self::reservationError($request['question_count'], $settings) === null
            && $sizes !== null && count($plan) === $request['question_count'], 'aut017_group_plan');
        $offset = 0;
        foreach ($sizes as $index => $size) {
            $head = $plan[$offset];
            for ($position = 1; $position <= $size; $position++) {
                $slot = $plan[$offset++];
                QueueDocument::check(($slot['group'] ?? null) == [
                    'id' => 'g-' . ($index + 1), 'size' => $size, 'position' => $position,
                ] && $slot['format_code'] === $head['format_code']
                  && $slot['allocation'] === $head['allocation'], 'aut017_group_plan');
            }
        }
        $formats = array_column($settings['formats'], null, 'code');
        foreach ($plan as $index => $slot) {
            $allocation = $settings['allocations'][$slot['allocation'] - 1] ?? null;
            QueueDocument::check(
                $slot['number'] === $index + 1
                && ($index < $offset || !isset($slot['group']))
                && $allocation !== null && isset($formats[$slot['format_code']])
                && in_array($slot['format_code'], $allocation['format_codes'] ?? array_keys($formats), true),
                'aut017_group_plan',
            );
        }
    }

    /**
     * Recheck the persisted settings with the catalog input contract.
     *
     * @param array<string,mixed> $job Reservation and current approved revision.
     * @return array<string,mixed>
     */
    public static function settings(array $job): array
    {
        $stored = json_decode($job['settings'], flags: JSON_THROW_ON_ERROR);
        $input = CatalogImportInput::parse(json_encode([
            'format' => CatalogImportInput::AUT_FORMAT, 'request_id' => $job['request_uuid'],
            'certification_code' => $job['cert_code'], 'aut_production' => [$stored],
        ], JSON_THROW_ON_ERROR));
        $settings = json_decode($job['settings'], true, 64, JSON_THROW_ON_ERROR);
        QueueDocument::check($input->aut_production[0]->exam_version_code === $job['exam_code']
            && ImportPackage::digest($settings) === $job['settings_hash']
            && CatalogImportProduction::preparation($settings) === [], 'aut017_settings');

        return $settings;
    }

    /**
     * Validate the links against the same snapshot delivered to the producer.
     *
     * @param array<string,mixed> $settings Approved catalog input.
     * @param array<string,mixed> $coverage Coverage projection.
     * @param array<string,mixed> $authoring Authoring projection.
     * @return array<string,int>
     */
    public static function coverage(
        array $settings,
        string $certification,
        string $exam,
        array $coverage,
        array $authoring,
    ): array {
        $pair = static fn(array $row): bool => $row['certification'] === $certification && $row['exam'] === $exam;
        $active = static fn(array $row): bool => in_array($row['status'], ['DRAFT', 'PUBLISHED'], true);
        QueueDocument::check(array_filter(
            $coverage['certifications'],
            static fn(array $row): bool => $active($row) && $row['certification'] === $certification,
        )
            && array_filter(array_filter($coverage['exam_versions'], $pair), $active), 'aut017_master');
        $domains = array_column(array_filter(array_filter($coverage['exam_domains'], $pair), $active), 'domain');
        $knowledge = array_column(array_filter($coverage['knowledge_items'], $active), 'knowledge');
        $counts = array_column(array_filter($coverage['exam_knowledge'], $pair), 'active_inclusions', 'knowledge');
        $relations = [];
        foreach (array_filter($coverage['domain_knowledge'], $pair) as $relation) {
            $relations[$relation['knowledge']][$relation['domain']] = true;
        }
        $links = [];
        foreach (array_filter($authoring['exam_sources'], $pair) as $link) {
            $links[$link['source']][$link['domain'] ?? ''][(string)$link['reference_location']] = true;
        }
        $sourceTypes = array_column(array_filter($authoring['sources'], $active), 'source_type', 'code');
        foreach ($settings['allocations'] as $slot) {
            $item = $slot['knowledge_code'];
            QueueDocument::check(in_array($item, $knowledge, true) && isset($counts[$item])
                && !array_diff($slot['domain_codes'], $domains)
                && !array_diff($slot['domain_codes'], array_keys($relations[$item] ?? [])), 'aut017_master');
            foreach ($slot['evidence'] as $evidence) {
                $domain = $evidence['domain_code'];
                $source = $evidence['source_code'];
                QueueDocument::check(
                    ($domain === null || in_array($domain, $slot['domain_codes'], true))
                    && isset($sourceTypes[$source], $links[$source][$domain ?? ''][$evidence['reference_location']]),
                    'aut017_master',
                );
            }
        }
        foreach ($settings['official_references'] as $reference) {
            $source = $reference['source_code'];
            QueueDocument::check(($sourceTypes[$source] ?? null) === 'OFFICIAL'
                && isset($links[$source]), 'aut017_master');
        }

        return $counts;
    }

    /**
     * Choose formats by relative format weight, then choose a compatible allocation by its relative weight.
     *
     * @param array<string,mixed> $settings Verified settings.
     * @param array<string,int> $counts Active inclusions by knowledge item.
     * @return list<array<string,mixed>>
     */
    public static function generate(int $count, array $settings, array $counts): array
    {
        QueueDocument::check($count >= 1 && $count <= 500, 'aut017_limit');
        $error = self::reservationError($count, $settings);
        QueueDocument::check($error === null, $error ?? 'aut017_limit');
        $groups = self::groupSizes($count, $settings) ?? [];
        $sizes = [...$groups, ...array_fill(0, $count - array_sum($groups), 1)];
        $formats = $settings['formats'];
        $allocations = $settings['allocations'];
        $formatWeights = new WeightedAllocation(array_column($formats, 'weight'));
        $weights = $knowledge = [];
        foreach ($formats as $index => $format) {
            $eligible = [];
            foreach ($allocations as $slot => $allocation) {
                if (in_array($format['code'], $allocation['format_codes'] ?? [$format['code']], true)) {
                    $eligible[$slot] = $allocation['weight'];
                    $knowledge[$index][$slot] = $allocation['knowledge_code'];
                }
            }
            QueueDocument::check($eligible !== [], 'aut017_settings');
            $weights[$index] = new WeightedAllocation($eligible);
        }
        $plan = [];
        $media = Aut017Media::rule($settings) === Aut017Media::RULE;
        foreach ($sizes as $index => $size) {
            $format = $formatWeights->next(size: $size);
            $countsForFormat = array_map(static fn(string $item): int => $counts[$item], $knowledge[$format]);
            $slot = $weights[$format]->next($countsForFormat, $size);
            $counts[$knowledge[$format][$slot]] += $size;
            for ($position = 1; $position <= $size; $position++) {
                $target = [
                    'number' => count($plan) + 1,
                    'format_code' => $formats[$format]['code'],
                    'allocation' => $slot + 1,
                ];
                if ($media) {
                    $target['media'] = $formats[$format]['media'] ?? Aut017Media::NONE;
                }
                if ($size > 1) {
                    $target['group'] = ['id' => 'g-' . ($index + 1), 'size' => $size, 'position' => $position];
                }
                $plan[] = $target;
            }
        }

        return $plan;
    }
}
