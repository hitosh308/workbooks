<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Drive\ProductionProfiles;

final class ProductionConfigSheets
{
    /**
     * Plan cell edits at physical sheet coordinates. Blank removed rows in place so other profiles do not move.
     *
     * @param array<string,mixed> $raw
     * @return array{before:array<string,mixed>,after:array<string,mixed>,edits:array<string,mixed>,snapshot:array<string,mixed>}
     */
    public static function plan(array $raw, ProductionConfigInput $candidate): array
    {
        $pair = $candidate->pair();
        $id = $candidate->data['profile']['id'];
        $profiles = self::tab($raw['profiles'], ProductionProfiles::PROFILES, 100);
        $allocations = self::tab($raw['allocations'], ProductionProfiles::ALLOCATIONS, 10000);
        $profileRows = $allocationRows = [];
        foreach (array_slice($profiles, 1, preserve_keys: true) as $offset => $row) {
            if ($row === []) {
                continue;
            }
            $matches = array_values($pair) === [$row[1], $row[2]];
            if ($row[0] === $id) {
                QueueDocument::check($matches && !$profileRows, 'config_profile_conflict');
                $profileRows[] = $offset;
            } else {
                QueueDocument::check(!$matches || $row[5] === false, 'config_profile_conflict');
            }
        }
        foreach (array_slice($allocations, 1, preserve_keys: true) as $offset => $row) {
            if (($row[0] ?? null) === $id) {
                QueueDocument::check($profileRows !== [], 'config_profile_conflict');
                $allocationRows[] = $offset;
            }
        }
        $desired = [];
        foreach ($candidate->data['allocations'] as $slot) {
            $desired[] = [$id, $slot['knowledge'], self::encode($slot['domains']), $slot['difficulty'],
                $slot['learning_goal'], self::encode($slot['syllabus_ids']), $slot['weight']];
        }
        $before = ['profiles' => $profiles, 'allocations' => $allocations];
        $desiredProfile = [$id, ...array_values($pair), 'SINGLE_CHOICE', 4, true, 50];
        $profileEdits = self::edit($profiles, $profileRows, [$desiredProfile]);
        $allocationEdits = self::edit($allocations, $allocationRows, $desired);
        $after = ['profiles' => $profiles, 'allocations' => $allocations];
        $snapshot = ProductionProfiles::snapshot($after, $id, $pair['certification'], $pair['exam']);

        return ['before' => $before, 'after' => $after, 'edits' => [
            'Profiles' => $profileEdits,
            'Allocations' => $allocationEdits,
        ], 'snapshot' => $snapshot];
    }

    /** @param list<mixed> $cells */
    public static function tsv(array $cells): string
    {
        return implode("\t", array_map(static fn(mixed $cell): string => match ($cell) {
            true => 'TRUE',
            false => 'FALSE',
            default => (string)$cell,
        }, $cells));
    }

    /**
     * @param list<list<mixed>> $rows
     * @param list<int> $offsets
     * @param list<list<mixed>> $desired
     * @return list<array<string,mixed>>
     */
    private static function edit(array &$rows, array $offsets, array $desired): array
    {
        $edits = [];
        $limit = max(count($offsets), count($desired));
        for ($i = 0; $i < $limit; $i++) {
            $offset = $offsets[$i] ?? count($rows);
            $before = $rows[$offset] ?? [];
            $after = $desired[$i] ?? [];
            $rows[$offset] = $after;
            $edits[] = [
                'range' => 'A' . ($offset + 1) . ':G' . ($offset + 1),
                'operation' => match (true) {
                    $before === $after => 'UNCHANGED',
                    $before === [] => 'ADD',
                    $after === [] => 'CLEAR',
                    default => 'UPDATE',
                },
                'before' => $before,
                'after' => $after,
                'tsv' => self::tsv($after),
            ];
        }
        while (end($rows) === []) {
            array_pop($rows);
        }

        return $edits;
    }

    /**
     * @param list<string> $header
     * @return list<list<mixed>>
     */
    private static function tab(mixed $rows, array $header, int $limit): array
    {
        QueueDocument::check(is_array($rows) && array_is_list($rows)
            && ($rows[0] ?? null) === $header && count($rows) <= $limit + 1, 'config_sheet');
        foreach ($rows as &$row) {
            QueueDocument::check(is_array($row) && array_is_list($row), 'config_sheet');
            if (!array_filter($row, static fn(mixed $cell): bool => $cell !== '')) {
                $row = [];
                continue;
            }
            QueueDocument::check(count($row) === count($header), 'config_sheet');
        }
        unset($row);
        while (end($rows) === []) {
            array_pop($rows);
        }

        return $rows;
    }

    /** @param list<string> $values */
    private static function encode(array $values): string
    {
        sort($values, SORT_STRING);

        return json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
