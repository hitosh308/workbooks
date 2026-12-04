<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Practice;

use App\Service\Practice\LearningStatistics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** @phpstan-import-type Projection from \App\Service\Practice\EffectiveAnswers */
final class LearningStatisticsTest extends TestCase
{
    /** @return iterable<string,array{int,array<int,list<bool>>,list<int>}> */
    public static function examples(): iterable
    {
        yield 'fixed example' => [5, [1 => [false, true, true], 2 => [true, false], 3 => [false]],
            [6, 3, 5, 3, 1, 3, 2, 1]];
        yield 'no eligible questions' => [0, [], [0, 0, 0, 0, 0, 0, 0, 0]];
        yield 'no answers' => [5, [], [0, 0, 5, 0, 0, 0, 0, 0]];
        yield 'one correct, no retries' => [1, [1 => [true]], [1, 1, 1, 1, 1, 0, 0, 1]];
        yield 'one incorrect, no retries' => [1, [1 => [false]], [1, 1, 1, 0, 0, 0, 0, 0]];
        yield 'incorrect then correct' => [1, [1 => [false, true]], [2, 1, 1, 1, 0, 1, 1, 1]];
        yield 'correct then incorrect' => [1, [1 => [true, false]], [2, 1, 1, 1, 1, 1, 0, 0]];
        yield 'all correct' => [2, [1 => [true], 2 => [true, true]], [3, 2, 2, 3, 2, 1, 1, 2]];
        yield 'all incorrect' => [2, [1 => [false, false], 2 => [false]], [3, 2, 2, 0, 0, 1, 0, 0]];
    }

    /**
     * @param int $questions Eligible question count.
     * @param array<int,list<bool>> $answers Ordered effective answers.
     * @param list<int> $expected Answer count and integer components of M02–06.
     */
    #[DataProvider('examples')]
    public function testCounts(int $questions, array $answers, array $expected): void
    {
        $result = LearningStatistics::counts(self::projection($questions, $answers));
        self::assertSame($expected, [
            $result['answers'], $result['progress']['completed'], $result['progress']['total'],
            $result['correct'], $result['first_correct'], $result['retries'], $result['retry_correct'],
            $result['latest_correct'],
        ]);
    }

    public function testDomainSetsDeduplicateAndKeepUnassignedQuestionsInTheExam(): void
    {
        $projection = self::projection(4, [1 => [true], 2 => [false], 4 => [true]]);
        $domains = [
            1 => ['id' => 1, 'name' => 'P', 'code' => 'parent', 'parent_id' => null],
            2 => ['id' => 2, 'name' => 'X', 'code' => 'x', 'parent_id' => 1],
            3 => ['id' => 3, 'name' => 'Y', 'code' => 'y', 'parent_id' => 1],
            4 => ['id' => 4, 'name' => 'Z', 'code' => 'z', 'parent_id' => null],
        ];
        $memberships = [
            ['inclusion' => 101, 'domain' => 2], ['inclusion' => 102, 'domain' => 2],
            ['inclusion' => 102, 'domain' => 3], ['inclusion' => 103, 'domain' => 3],
            ['inclusion' => 100, 'domain' => 2], ['inclusion' => 104, 'domain' => 5],
        ];
        $expected = [
            1 => ['name' => 'P', 'progress' => ['completed' => 2, 'total' => 3], 'latest_correct' => 1],
            2 => ['name' => 'X', 'progress' => ['completed' => 2, 'total' => 2], 'latest_correct' => 1],
            3 => ['name' => 'Y', 'progress' => ['completed' => 1, 'total' => 2], 'latest_correct' => 0],
            4 => ['name' => 'Z', 'progress' => ['completed' => 0, 'total' => 0], 'latest_correct' => 0],
        ];
        self::assertSame($expected, LearningStatistics::domains($projection, $domains, $memberships));
        self::assertSame(['completed' => 3, 'total' => 4], LearningStatistics::summary($projection)['progress']);
        self::assertSame(2, LearningStatistics::counts($projection)['latest_correct']);

        $domains[1]['parent_id'] = 2;
        $expected[2]['progress']['total'] = 3;
        self::assertSame($expected, LearningStatistics::domains($projection, $domains, $memberships));

        unset($domains[1]);
        unset($expected[1]);
        $expected[2]['progress']['total'] = 2;
        self::assertSame($expected, LearningStatistics::domains($projection, $domains, $memberships));
    }

    /**
     * @param int $questions Eligible question count.
     * @param array<int,list<bool>> $answers Ordered effective answers.
     * @return Projection
     */
    private static function projection(int $questions, array $answers): array
    {
        $projection = ['questions' => [], 'answers' => []];
        for ($question = 1; $question <= $questions; $question++) {
            $projection['questions'][] = ['question' => $question, 'version' => $question, 'inclusion' => 100 + $question];
            if (!empty($answers[$question])) {
                $projection['answers'][$question] = array_map(
                    static fn(bool $correct): array => ['correct' => $correct],
                    $answers[$question],
                );
            }
        }

        return $projection;
    }
}
