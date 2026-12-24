<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Content\Queue\QueueDocument;

final class Aut017Comparison
{
    public const METHOD = 'nfkc-casefold-bigram-jaccard-55-v1';
    public const MEDIA_METHOD = 'nfkc-casefold-bigram-jaccard-55-media-v1';

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function projection(array $row, bool $withMedia = false, bool $groups = false): array
    {
        $fields = ['body', 'knowledge', 'learning_goal'];
        if ($withMedia) {
            $fields = [...$fields, 'comparison_media', 'comparison_version'];
        }

        $choices = ['body' => true];
        if ($groups) {
            $fields = [
                ...$fields, 'shared_material', 'question_type', 'required_selection_count', 'explanation', 'sources',
            ];
            $choices += ['is_correct' => true, 'explanation' => true];
        }

        return array_intersect_key($row, array_flip($fields)) + [
            'choices' => array_map(
                static fn(array $choice): array => array_intersect_key($choice, $choices),
                $row['choices'],
            ),
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function features(
        array $row,
        bool $withMedia = false,
        bool $visual = false,
        bool $groups = false,
    ): array {
        $exact = $visual && isset($row['comparison_media']) ? self::exactVisual($row) : null;
        if ($withMedia) {
            $row['body'] = self::neutralImage($row['body']);
            foreach ($row['choices'] as &$choice) {
                $choice['body'] = self::neutralImage($choice['body']);
            }
            unset($choice);
        }
        $normalized = AutEvidenceVerification::duplicateKey($row);
        $exact = $exact ?? ($visual && isset($row['comparison_media']) ? null : $normalized);
        $shared = $groups ? ($row['shared_material'] ?? null) : null;
        if ($shared !== null) {
            $digest = $shared['material_sha256'] ?? null;
            $exact = $exact !== null && QueueDocument::digest($digest) ? [...$exact, $digest] : null;
        }

        return [
            'normalized' => $normalized,
            'exact' => $exact,
            'body' => self::grams($normalized[0]),
            'choices' => self::grams(implode(' ', $normalized[1])),
            'knowledge' => $row['knowledge'] ?? null,
            'learning_goal' => $row['learning_goal'] ?? null,
            'images' => $withMedia ? array_filter(array_column($row['comparison_media'] ?? [], 'sha256')) : [],
            'shared' => $shared === null ? [] : self::grams(self::neutralImage($shared['body'])),
        ];
    }

    /**
     * @param array<string,mixed> $first
     * @param array<string,mixed> $second
     */
    public static function candidate(array $first, array $second): ?string
    {
        if ($first['exact'] !== null && $first['exact'] === $second['exact']) {
            return 'EXACT';
        }
        if ($first['normalized'] === $second['normalized'] || array_intersect($first['images'], $second['images'])) {
            return 'SIMILAR';
        }
        foreach (['body', 'choices', 'shared'] as $field) {
            if (empty($first[$field]) || empty($second[$field])) {
                continue;
            }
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

    /**
     * Bind images to their actual placement for exact matches. Equal words with different images go to review.
     *
     * @param array<string,mixed> $row
     * @return array{string,list<string>}|null
     */
    private static function exactVisual(array $row): ?array
    {
        $images = array_column($row['comparison_media'], 'sha256', 'code');
        if ($images === [] || in_array(null, $images, true)) {
            return null;
        }
        $replace = static fn(string $text): string => preg_replace_callback(
            '~(!\[[^\]\n]*\]\(media:)([A-Za-z0-9_-]{1,64})\)~',
            static fn(array $part): string => isset($images[$part[2]])
                ? '![](sha:' . $images[$part[2]] . ')' : $part[0],
            $text,
        ) ?? $text;
        $row['body'] = $replace($row['body']);
        foreach ($row['choices'] as &$choice) {
            $choice['body'] = $replace($choice['body']);
        }
        unset($choice);

        return AutEvidenceVerification::duplicateKey($row);
    }

    /** Normalize the Markdown image destination and its alt label for duplicate detection. */
    private static function neutralImage(string $markdown): string
    {
        return preg_replace('~!\[[^\]\n]*\]\(media:[A-Za-z0-9_-]{1,64}\)~', '![](image)', $markdown) ?? $markdown;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,string> $hashes
     * @return array<string,mixed>
     */
    public static function addImageHashes(array $row, array $hashes): array
    {
        $images = [];
        foreach ($row['media'] ?? [] as $code) {
            if (isset($hashes[$code])) {
                $images[] = ['sha256' => $hashes[$code]];
            }
        }

        return $images === [] ? $row : $row + ['comparison_media' => $images];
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
     * @param array<int|string,string|null> $proofs
     */
    public static function verify(
        array $record,
        array $expected,
        array $fingerprints,
        array $official,
        array $proofs = [],
    ): void {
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
        QueueDocument::check(
            Aut017Quality::same($record['media_evidence'] ?? [], $proofs),
            'aut017_comparison_media',
        );
        foreach ($semantic as $id => $verdict) {
            if (array_key_exists($id, $proofs)) {
                QueueDocument::check(
                    $proofs[$id] !== null && ($verdict['media_evidence'] ?? null) === $proofs[$id],
                    'aut017_comparison_media',
                );
            }
            QueueDocument::check($verdict['result'] === 'CLEAR'
                && Aut017Quality::texts($verdict, ['goal', 'conditions', 'basis', 'distractors']), 'aut017_duplicate');
        }
        self::verifyOfficial($record['event'], $official);
    }

    /**
     * @param array<string,mixed> $event
     * @param array<int,mixed> $official
     */
    public static function verifyOfficial(array $event, array $official): void
    {
        $entries = $event['output']['official'] ?? null;
        QueueDocument::check(is_array($entries) && count($entries) === count($official)
            && !array_diff_key($official, $entries), 'aut017_official');
        $access = Aut017Quality::access($event);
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
            $plan = $reference['fixed']['viewing_plan'] ?? null;
            if ($plan !== null) {
                QueueDocument::check($entry['range'] === $reference['fixed']['scope'], 'aut017_official');
                if (!$exhaustive) {
                    foreach ($plan['searches'] as $probe) {
                        QueueDocument::check(Aut017Quality::viewed($access, $probe, 'SEARCH')
                            && Aut017Quality::viewed($access, $probe, $probe['view'])
                            && in_array(Aut017Quality::viewId('SEARCH', $probe), $searched, true), 'aut017_official');
                    }
                }
            }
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
                if ($plan !== null && $exhaustive) {
                    QueueDocument::check(
                        Aut017Quality::viewed($access, $position, $plan['items'][$itemId]['view']),
                        'aut017_official',
                    );
                } elseif ($plan !== null) {
                    $modes = array_column(array_filter(
                        $plan['searches'],
                        static fn(array $probe): bool => $probe['url'] === $item['url'],
                    ), 'view');
                    QueueDocument::check(
                        $itemId === 'item-' . substr($key, 0, 32) && $modes !== []
                        && (Aut017Quality::viewed($access, $position, 'TEXT_AND_IMAGE')
                            || (!in_array('TEXT_AND_IMAGE', $modes, true)
                                && Aut017Quality::viewed($access, $position, 'TEXT'))),
                        'aut017_official',
                    );
                }
                $seen[$key] = true;
            }
        }
    }
}
