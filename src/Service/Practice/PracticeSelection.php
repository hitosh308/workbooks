<?php
declare(strict_types=1);

namespace App\Service\Practice;

final class PracticeSelection
{
    /**
     * Maximize the number of small questions without splitting a group or exceeding the request.
     * Visit the units in the preferred order and use suffix feasibility to break ties in that order.
     *
     * @param list<array{question:int,inclusion:int,version:int,group_id?:int,group_size?:int,group_position?:int}> $candidates
     * @param int $limit Maximum number of questions.
     * @param bool $random Randomize units before applying the capacity constraint.
     * @return list<array{question:int,inclusion:int,version:int,group_id?:int,group_size?:int,group_position?:int}>
     */
    public static function select(array $candidates, int $limit, bool $random): array
    {
        $complete = [];
        foreach (self::units($candidates) as $unit) {
            $size = reset($unit)['group_size'] ?? 1;
            if (array_keys($unit) === range(1, $size)) {
                $complete[] = array_values($unit);
            }
        }
        if ($random) {
            shuffle($complete);
        }

        // No feasible selection can use more than this many units of the same size.
        $seenSizes = [];
        $complete = array_values(array_filter($complete, static function (array $unit) use (&$seenSizes, $limit): bool {
            $size = count($unit);
            $seenSizes[$size] = ($seenSizes[$size] ?? 0) + 1;

            return $seenSizes[$size] * $size <= $limit;
        }));
        $count = count($complete);
        $possible = [$count => [0 => true]];
        for ($i = $count - 1; $i >= 0; $i--) {
            $suffix = $possible[$i + 1];
            $size = count($complete[$i]);
            $possible[$i] = $suffix;
            foreach ($suffix as $total => $_) {
                if ($total + $size <= $limit) {
                    $possible[$i][$total + $size] = true;
                }
            }
        }

        $remaining = max(array_keys($possible[0]));
        $selected = [];
        foreach ($complete as $i => $unit) {
            $size = count($unit);
            if (isset($possible[$i + 1][$remaining - $size])) {
                array_push($selected, ...$unit);
                $remaining -= $size;
            }
            if ($remaining === 0) {
                break;
            }
        }

        return $selected;
    }

    /**
     * Keep the individually selected domain questions within each group in their published order.
     *
     * @param list<array{question:int,inclusion:int,version:int,group_id?:int,group_size?:int,group_position?:int}> $selected
     * @return list<array{question:int,inclusion:int,version:int,group_id?:int,group_size?:int,group_position?:int}>
     */
    public static function orderSelected(array $selected): array
    {
        return array_merge(...array_values(self::units($selected)));
    }

    /**
     * Preserve the first occurrence of each unit and order its members by their fixed positions.
     *
     * @param list<array{question:int,inclusion:int,version:int,group_id?:int,group_size?:int,group_position?:int}> $candidates
     * @return array<string,array<int,array{question:int,inclusion:int,version:int,group_id?:int,group_size?:int,group_position?:int}>>
     */
    private static function units(array $candidates): array
    {
        $units = [];
        foreach ($candidates as $candidate) {
            $group = $candidate['group_id'] ?? null;
            $key = $group === null ? 'question-' . $candidate['question'] : 'group-' . $group;
            $position = $candidate['group_position'] ?? 1;
            $units[$key][$position] = $candidate;
        }

        foreach ($units as &$unit) {
            ksort($unit);
        }
        unset($unit);

        return $units;
    }
}
