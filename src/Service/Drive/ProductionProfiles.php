<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Service\Content\AutQualityRule;
use App\Service\Content\ImportPackage;
use App\Service\Content\Queue\QueueDocument;

/** Untrusted production inputs only. No quality, credentials or permission fields are accepted. */
final class ProductionProfiles
{
    public const PROFILES = ['profile_id', 'certification', 'exam', 'question_type', 'choice_count',
        'enabled', 'requested'];
    public const ALLOCATIONS = ['profile_id', 'knowledge', 'domains', 'difficulty', 'learning_goal',
        'syllabus_ids', 'weight'];

    /**
     * @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    public static function snapshot(
        array $raw,
        ?string $selected = null,
        string $certification = AutQualityRule::CERTIFICATION,
        string $exam = AutQualityRule::EXAM,
    ): array {
        QueueDocument::check(strlen(json_encode($raw, JSON_THROW_ON_ERROR)) <= 1048576, 'queue_capacity');
        $profiles = self::rows($raw['profiles'] ?? null, self::PROFILES, 100);
        $allocations = self::rows($raw['allocations'] ?? null, self::ALLOCATIONS, 10000);
        $byId = $slots = $seen = [];
        foreach ($profiles as $row) {
            [$id, $certCode, $examCode, $type, $choices, $enabled, $requested] = $row;
            QueueDocument::check(QueueDocument::code($id) && !isset($byId[$id])
                && QueueDocument::code($certCode) && QueueDocument::examCode($examCode)
                && $type === 'SINGLE_CHOICE' && $choices === 4 && is_bool($enabled)
                && $requested === 50, 'queue_configuration');
            $byId[$id] = $row;
        }
        foreach ($allocations as $row) {
            [$id, $knowledge, $domains, $difficulty, $goal, $syllabus, $weight] = $row;
            QueueDocument::check(is_string($id) && isset($byId[$id]) && QueueDocument::code($knowledge)
                && in_array($difficulty, ['BASIC', 'STANDARD', 'ADVANCED'], true)
                && is_string($goal) && trim($goal) !== '' && strlen($goal) <= 4000
                && is_int($weight) && $weight >= 1 && $weight <= 100, 'queue_configuration');
            $domains = self::items($domains, true);
            $syllabus = self::items($syllabus, false);
            $key = json_encode([$id, $knowledge, $domains, $difficulty, $goal, $syllabus], JSON_THROW_ON_ERROR);
            QueueDocument::check(!isset($seen[$key]), 'queue_duplicate');
            $seen[$key] = true;
            $slots[$id][] = ['knowledge' => $knowledge, 'domains' => $domains, 'difficulty' => $difficulty,
                'choice_count' => $byId[$id][4], 'learning_goal' => $goal, 'syllabus_ids' => $syllabus,
                'weight' => $weight];
            QueueDocument::check(count($slots[$id]) <= 100, 'queue_capacity');
        }
        foreach ($byId as $id => $row) {
            QueueDocument::check(isset($slots[$id]), 'queue_configuration');
        }
        $enabled = array_keys(array_filter($byId, static fn(array $row): bool => $row[5]
            && $row[1] === $certification && $row[2] === $exam));
        QueueDocument::check(count($enabled) <= 1, 'queue_configuration');
        QueueDocument::check(
            $enabled && ($selected === null || $selected === $enabled[0]),
            $selected === null ? 'queue_configuration' : 'queue_plan_scope',
        );
        $selected = $enabled[0];

        return ['profile_id' => $selected, 'allocation' => $slots[$selected], 'original' => $raw];
    }

    /**
     * Hash the chosen profile and allocation, irrespective of other pairs or where rows are placed.
     *
     * @param array<string,mixed> $snapshot
     */
    public static function digest(array $snapshot): string
    {
        return ImportPackage::digest(array_intersect_key($snapshot, ['profile_id' => true, 'allocation' => true]));
    }

    /**
     * @param mixed $rows
     * @param list<string> $header
     * @return list<list<mixed>>
     */
    private static function rows(mixed $rows, array $header, int $limit): array
    {
        QueueDocument::check(is_array($rows) && array_is_list($rows)
            && array_shift($rows) === $header && count($rows) <= $limit, 'queue_sheet');
        $result = [];
        foreach ($rows as $row) {
            QueueDocument::check(is_array($row) && array_is_list($row), 'queue_sheet');
            if ($row === [] || !array_filter($row, static fn($v) => $v !== '')) {
                continue;
            }
            QueueDocument::check(count($row) === count($header), 'queue_sheet');
            foreach ($row as $cell) {
                QueueDocument::check(is_string($cell) || is_int($cell) || is_bool($cell), 'queue_sheet');
                QueueDocument::check(!is_string($cell) || (strlen($cell) <= 8192
                    && !str_starts_with(ltrim($cell), '=')), 'queue_sheet');
            }
            $result[] = $row;
        }

        return $result;
    }

    /** @return list<string> */
    private static function items(mixed $value, bool $codes): array
    {
        QueueDocument::check(is_string($value), 'queue_configuration');
        $items = json_decode($value, true);
        QueueDocument::check(
            is_array($items) && array_is_list($items) && $items && count($items) <= 100,
            'queue_configuration',
        );
        foreach ($items as $item) {
            QueueDocument::check(is_string($item) && trim($item) !== ''
                && (!$codes || QueueDocument::code($item)), 'queue_configuration');
        }
        QueueDocument::check(count(array_unique($items)) === count($items), 'queue_duplicate');
        sort($items);

        return $items;
    }
}
