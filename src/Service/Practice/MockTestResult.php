<?php
declare(strict_types=1);

namespace App\Service\Practice;

/** The submitted counts are the source for every displayed test score. */
final class MockTestResult
{
    /**
     * @param array<int,array<string,mixed>> $slots Fixed slots.
     * @param array<int,array<string,mixed>> $answers Answered positions.
     * @return array<string,int>
     */
    public static function counts(array $slots, array $answers): array
    {
        $valid = array_filter($slots, static fn(array $slot): bool => !$slot['excluded']);
        $answered = array_intersect_key($answers, $valid);

        return [
            'question_count' => count($slots),
            'answered_count' => count($answered),
            'correct_count' => count(array_filter(array_column($answered, 'correct'))),
            'unanswered_count' => count($valid) - count($answered),
            'excluded_count' => count($slots) - count($valid),
        ];
    }

    /**
     * @param array<string,int> $counts Stored whole-test or per-domain counts.
     * @return array<string,int|float|null>
     */
    public static function score(array $counts): array
    {
        $total = $counts['question_count'] - $counts['excluded_count'];

        return $counts + [
            'incorrect_count' => $counts['answered_count'] - $counts['correct_count'],
            'accuracy' => $total === 0 ? null : 100 * $counts['correct_count'] / $total,
        ];
    }
}
