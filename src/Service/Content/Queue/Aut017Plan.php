<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Admin\CatalogImportInput;
use App\Service\Admin\CatalogImportProduction;
use App\Service\Content\Aut017Media;
use App\Service\Content\ImportPackage;

final class Aut017Plan
{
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
     * @return list<array{number:int,format_code:string,allocation:int,media?:string}>
     */
    public static function generate(int $count, array $settings, array $counts): array
    {
        QueueDocument::check($count >= 1 && $count <= 500, 'aut017_limit');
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
        for ($number = 1; $number <= $count; $number++) {
            $format = $formatWeights->next();
            $countsForFormat = array_map(static fn(string $item): int => $counts[$item], $knowledge[$format]);
            $slot = $weights[$format]->next($countsForFormat);
            $counts[$knowledge[$format][$slot]]++;
            $target = ['number' => $number, 'format_code' => $formats[$format]['code'], 'allocation' => $slot + 1];
            $plan[] = $media ? $target + ['media' => $formats[$format]['media'] ?? Aut017Media::NONE] : $target;
        }

        return $plan;
    }
}
