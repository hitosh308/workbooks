<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Content\Queue\QueueDocument;

final class Aut017Comparison
{
    public const METHOD = 'nfkc-casefold-bigram-jaccard-55-v1';

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function projection(array $row): array
    {
        return array_intersect_key($row, array_flip(['body', 'knowledge', 'learning_goal'])) + [
            'choices' => array_map(static fn(array $choice): array => ['body' => $choice['body']], $row['choices']),
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function features(array $row): array
    {
        $normalized = AutEvidenceVerification::duplicateKey($row);

        return [
            'normalized' => $normalized,
            'body' => self::grams($normalized[0]),
            'choices' => self::grams(implode(' ', $normalized[1])),
            'knowledge' => $row['knowledge'] ?? null,
            'learning_goal' => $row['learning_goal'] ?? null,
        ];
    }

    /**
     * @param array<string,mixed> $first
     * @param array<string,mixed> $second
     */
    public static function candidate(array $first, array $second): ?string
    {
        if ($first['normalized'] === $second['normalized']) {
            return 'EXACT';
        }
        foreach (['body', 'choices'] as $field) {
            $common = count(array_intersect_key($first[$field], $second[$field]));
            if ($common * 100 >= (count($first[$field]) + count($second[$field]) - $common) * 55) {
                return 'SIMILAR';
            }
        }
        foreach (['knowledge', 'learning_goal'] as $field) {
            if ($first[$field] !== null && $first[$field] === $second[$field]) {
                return 'SIMILAR';
            }
        }

        return null;
    }

    /** @return array<string,true> */
    private static function grams(string $text): array
    {
        $chars = mb_str_split($text);
        $last = count($chars) - 1;
        if ($last < 1) {
            return [$text => true];
        }
        $grams = [];
        for ($i = 0; $i < $last; $i++) {
            $grams[$chars[$i] . $chars[$i + 1]] = true;
        }

        return $grams;
    }

    /**
     * @param array<string,mixed> $target
     * @param array<int|string,array<string,mixed>> $pool
     * @return array<int|string,string>
     */
    public static function candidates(string $id, array $target, array $pool): array
    {
        $matches = [];
        foreach ($pool as $other => $candidate) {
            if ((string)$other === $id) {
                continue;
            }
            $status = self::candidate($target, $candidate);
            if ($status !== null) {
                $matches[$other] = $status;
            }
        }

        return $matches;
    }

    /**
     * @param array<string,mixed> $record
     * @param array<int|string,string> $expected
     * @param array<int|string,string> $fingerprints
     * @param array<int,mixed> $official
     */
    public static function verify(array $record, array $expected, array $fingerprints, array $official): void
    {
        $reported = $record['matches'] ?? null;
        $response = $record['event']['output'] ?? [];
        $semantic = $response['semantic'] ?? null;
        QueueDocument::check(
            is_array($reported) && is_array($semantic) && !in_array('EXACT', $expected, true)
            && Aut017Quality::same($reported, $expected)
            && Aut017Quality::same($record['fingerprints'] ?? null, $fingerprints)
            && count($semantic) === count($expected) && !array_diff_key($expected, $semantic),
            'aut017_duplicate',
        );
        foreach ($semantic as $verdict) {
            QueueDocument::check($verdict['result'] === 'CLEAR'
                && Aut017Quality::texts($verdict, ['goal', 'conditions', 'basis', 'distractors']), 'aut017_duplicate');
        }
        $entries = $response['official'] ?? null;
        QueueDocument::check(is_array($entries) && count($entries) === count($official)
            && !array_diff_key($official, $entries), 'aut017_official');
        $access = Aut017Quality::access($record['event']);
        foreach ($official as $id => $reference) {
            $entry = $entries[$id];
            $selected = $entry['selected'] ?? null;
            $exhaustive = $reference['fixed']['verification_mode'] === 'ALL';
            $searched = $entry['searched'] ?? null;
            QueueDocument::check(
                Aut017Quality::texts($entry, ['method', 'range']) && ($entry['complete'] ?? null) === true
                && ($entry['outstanding'] ?? null) === [] && is_array($selected) && is_array($searched)
                && !array_diff($searched, array_keys($access))
                && ($exhaustive ? count($selected) === count($reference['scope']['items'])
                    && !array_diff_key($reference['scope']['items'], $selected)
                    : in_array($reference['source']['url'], array_column(array_intersect_key(
                        $access,
                        array_fill_keys($searched, true),
                    ), 'url'), true)),
                'aut017_official',
            );
            $seen = [];
            foreach ($selected as $itemId => $item) {
                $position = array_intersect_key($item, ['url' => true, 'location' => true]);
                $key = ImportPackage::digest($position);
                QueueDocument::check(
                    $item['result'] === 'CLEAR' && Aut017Quality::texts($item, ['basis'])
                    && !isset($seen[$key]) && Aut017Quality::seen($access, $position)
                    && (!$exhaustive || Aut017Quality::same($reference['scope']['items'][$itemId], $position)),
                    'aut017_official',
                );
                $seen[$key] = true;
            }
        }
    }
}
