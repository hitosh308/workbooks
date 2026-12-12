<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Content\AutContentPackage;
use App\Service\Content\AutEvidenceVerification;
use App\Service\Content\ImportPackage;
use DateTimeImmutable;

/** Recompute the Work candidate set over the frozen population, without a top-N cutoff. */
final class BatchComparison
{
    /**
     * @param array<string,mixed> $support
     * @param array<string,mixed> $official
     * @param array<string,mixed> $finals
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $log
     * @param array<string,mixed> $passed
     */
    public static function verify(
        array $support,
        array $official,
        array $finals,
        array $plan,
        array $log,
        array $passed,
    ): void {
        $rows = $targets = $keys = $pairs = [];
        foreach (
            [
            'registered' => $support['authoring']['questions'],
            'prior' => $support['projection']['rows'],
            'official' => $official['rows'] ?? [],
            ] as $name => $list
        ) {
            foreach ($list as $i => $row) {
                $rows["$name/$i"] = $row;
            }
        }
        foreach ($finals as $id => $record) {
            $rows[$id] = $record['question'] + ['learning_goal' => $plan[$id]['learning_goal']];
            $targets[$id] = $record['target'];
        }
        foreach ($rows as $id => $row) {
            [$body, $choices] = AutEvidenceVerification::duplicateKey($row);
            $keys[$id] = [self::grams($body), self::grams(implode(' ', $choices)), $body, $choices];
        }
        foreach ($finals as $id => $record) {
            foreach ($rows as $key => $row) {
                if ($key === $id) {
                    continue;
                }
                $exact = $keys[$id][2] === $keys[$key][2] && $keys[$id][3] === $keys[$key][3];
                if (
                    $exact || ($row['knowledge'] ?? null) === $rows[$id]['knowledge']
                    || ($row['learning_goal'] ?? null) === $rows[$id]['learning_goal']
                    || self::similar($keys[$id][0], $keys[$key][0]) || self::similar($keys[$id][1], $keys[$key][1])
                ) {
                    $pairs[$id][$key] = $exact ? 'EXACT' : 'SIMILAR';
                }
            }
        }
        QueueDocument::check(ImportPackage::digest($log['machine']) === ImportPackage::digest([
            'method' => 'nfkc-casefold-bigram-jaccard-55-v1', 'count' => count($rows),
            'population_sha256' => ImportPackage::digest($rows), 'targets' => $targets, 'pairs' => $pairs,
        ]), 'comparison_scope');
        foreach ($passed as $id => $review) {
            $checks = $log['semantic'][$id] ?? [];
            QueueDocument::check(count($checks) === count($pairs[$id] ?? []), 'comparison_count');
            $checked = AutContentPackage::instant($log['checked_at']);
            QueueDocument::check($checked >= AutContentPackage::instant($review['reviewed_at'])
                && $checked <= new DateTimeImmutable(), 'comparison_time');
            foreach ($pairs[$id] ?? [] as $key => $kind) {
                $row = $checks[$key] ?? [];
                QueueDocument::check($kind !== 'EXACT' && ($row['result'] ?? null) === 'CLEAR'
                    && ($row['context_id'] ?? null) === $review['reviewer']['context_id'], 'comparison_duplicate');
                foreach (['goal', 'conditions', 'basis', 'distractors'] as $field) {
                    QueueDocument::check(is_string($row[$field] ?? null) && trim($row[$field]) !== '', 'comparison');
                }
            }
            if ($official['format'] === 'aut-official-public-reference-1') {
                QueueDocument::check(AutEvidenceVerification::completePublicReview(
                    $log['public'][$id] ?? null,
                    $official['sources'],
                ), 'official_review');
            }
        }
    }

    /** @return array<string|int,true> */
    private static function grams(string $text): array
    {
        $chars = mb_str_split($text);
        $grams = [];
        $length = max(1, count($chars) - 1);
        for ($i = 0; $i < $length; $i++) {
            $grams[($chars[$i] ?? '') . ($chars[$i + 1] ?? '')] = true;
        }

        return $grams;
    }

    /**
     * @param array<string|int,true> $a
     * @param array<string|int,true> $b
     */
    private static function similar(array $a, array $b): bool
    {
        return count(array_intersect_key($a, $b)) * 100 >= count($a + $b) * 55;
    }
}
