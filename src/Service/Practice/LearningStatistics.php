<?php
declare(strict_types=1);

namespace App\Service\Practice;

/**
 * Count the current learning history from the ordered EffectiveAnswers projection.
 *
 * @phpstan-import-type Projection from \App\Service\Practice\EffectiveAnswers
 * @phpstan-type ProgressCounts array{completed:int,total:int}
 * @phpstan-type Counts array{
 *     progress:ProgressCounts, answers:int, correct:int, first_correct:int,
 *     retries:int, retry_correct:int, latest_correct:int
 * }
 * @phpstan-type Domain array{id:int,code:string,name:string,parent_id:int|null}
 * @phpstan-type DomainCounts array{name:string,progress:ProgressCounts,latest_correct:int}
 */
final class LearningStatistics
{
    /**
     * @param Projection $projection Current question slots and ordered answers.
     * @return array{progress:ProgressCounts,answers:int}
     */
    public static function summary(array $projection): array
    {
        return [
            'progress' => ['completed' => count($projection['answers']), 'total' => count($projection['questions'])],
            'answers' => array_sum(array_map('count', $projection['answers'])),
        ];
    }

    /**
     * @param Projection $projection Current question slots and ordered answers.
     * @return Counts
     */
    public static function counts(array $projection): array
    {
        $summary = self::summary($projection);
        $correct = $firstCorrect = $latestCorrect = 0;
        foreach ($projection['answers'] as $answers) {
            $correct += count(array_filter(array_column($answers, 'correct')));
            $firstCorrect += (int)(bool)$answers[0]['correct'];
            $latestCorrect += (int)EffectiveAnswers::latestCorrect($answers);
        }

        return $summary + [
            'correct' => $correct, 'first_correct' => $firstCorrect,
            'retries' => $summary['answers'] - $summary['progress']['completed'],
            'retry_correct' => $correct - $firstCorrect,
            'latest_correct' => $latestCorrect,
        ];
    }

    /**
     * Fold each mapped question into its published ancestors once.
     *
     * @param Projection $projection Current question slots and ordered answers.
     * @param array<int,Domain> $domains Published domains of the selected exam.
     * @param list<array{inclusion:int,domain:int}> $mappings Domain memberships for the current slots.
     * @return array<int,DomainCounts>
     */
    public static function domains(array $projection, array $domains, array $mappings): array
    {
        $byInclusion = array_column($projection['questions'], 'question', 'inclusion');
        $byDomain = [];
        foreach ($mappings as $mapping) {
            $question = $byInclusion[$mapping['inclusion']] ?? null;
            $domain = $mapping['domain'];
            while ($question !== null && isset($domains[$domain]) && !isset($byDomain[$domain][$question])) {
                $byDomain[$domain][$question] = true;
                $domain = $domains[$domain]['parent_id'];
            }
        }

        $latest = array_map(EffectiveAnswers::latestCorrect(...), $projection['answers']);
        $results = [];
        foreach ($domains as $id => $domain) {
            $questions = $byDomain[$id] ?? [];
            $answered = $correct = 0;
            foreach ($questions as $question => $_) {
                $answered += (int)isset($latest[$question]);
                $correct += (int)($latest[$question] ?? false);
            }
            $results[$id] = [
                'name' => $domain['name'],
                'progress' => ['completed' => $answered, 'total' => count($questions)],
                'latest_correct' => $correct,
            ];
        }

        return $results;
    }
}
