<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Practice;

use App\Service\Practice\MockTestResult;
use App\Service\Practice\Practice;
use App\Service\Practice\Progress;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;
use PHPUnit\Framework\TestCase;

final class ProgressTest extends TestCase
{
    /** Check the practice projection and submitted test counts. */
    public function testResultsExcludeStoppedQuestionsWithoutChangingSavedGrades(): void
    {
        $session = [
            'id' => 'example', 'mode' => 'PRACTICE', 'status' => 'TERMINATED',
            'slots' => [1 => ['excluded' => false], ['excluded' => true], ['excluded' => false]],
            'answers' => [1 => ['correct' => true], ['correct' => false]],
        ];
        $practice = Progress::result($session);
        self::assertSame(1, $practice['answered_count']);
        self::assertSame(1, $practice['correct_count']);
        self::assertSame(0, $practice['incorrect_count']);
        self::assertSame(1, $practice['excluded_count']);
        self::assertSame(1, $practice['unanswered_count']);
        self::assertEquals(100, $practice['accuracy']);
        self::assertSame(3, Progress::next($session));
        self::assertFalse($session['answers'][2]['correct']);

        $session['mode'] = Practice::MOCK_TEST;
        $counts = MockTestResult::counts($session['slots'], $session['answers']);
        $session['test_result'] = ['counts' => $counts, 'domains' => ['alpha' => ['code' => 'alpha', 'counts' => $counts]]];
        $test = Progress::result($session);
        self::assertEquals(50, $test['accuracy']);
        self::assertEquals(50, $test['domains'][0]['accuracy']);

        // A later publication stop can hide the slot without changing any submitted counts.
        $session['slots'][1]['excluded'] = true;
        self::assertSame($test, Progress::result($session));
        $session['mode'] = 'PRACTICE';
        unset($session['answers'][1]);
        self::assertNull(Progress::result($session)['accuracy']);
    }

    /** Only the oldest eligible completed exercise may be evicted. */
    public function testAnswerCapacityPreservesActivePausedAndMigratingData(): void
    {
        $data = ['sessions' => [
            'ongoing' => ['status' => 'IN_PROGRESS', 'answers' => array_fill(0, 495, [])],
            'paused' => ['status' => 'PAUSED', 'answers' => [[]]],
            'migration' => ['status' => 'COMPLETED', 'answers' => [[]], 'migration_pending' => true],
            'old' => ['status' => 'COMPLETED', 'answers' => [[], []], 'ended_at' => 10],
            'new' => ['status' => 'TERMINATED', 'answers' => [[]], 'ended_at' => 20],
        ]];
        Progress::makeAnswerSpace($data);
        self::assertSame(['ongoing', 'paused', 'migration', 'new'], array_keys($data['sessions']));
    }

    /** Protected history cannot be overwritten when it fills all available space. */
    public function testProtectedCapacityRejectsTheNewAnswer(): void
    {
        $data = ['sessions' => [
            'ongoing' => ['status' => 'IN_PROGRESS', 'answers' => array_fill(0, 500, [])],
        ]];
        $this->expectException(ConflictException::class);
        Progress::makeAnswerSpace($data);
    }

    /** Reserve the entire batch before storing any of its answers. */
    public function testBatchCapacityEvictsOnlyEnoughCompletedHistory(): void
    {
        $data = ['sessions' => [
            'ongoing' => ['status' => 'IN_PROGRESS', 'answers' => array_fill(0, 477, [])],
            'paused' => ['status' => 'PAUSED', 'answers' => [[]]],
            'old' => ['status' => 'COMPLETED', 'answers' => array_fill(0, 10, []), 'ended_at' => 10],
            'new' => ['status' => 'COMPLETED', 'answers' => [[], []], 'ended_at' => 20],
        ]];

        Progress::makeAnswerSpace($data, 20);

        self::assertSame(['ongoing', 'paused', 'new'], array_keys($data['sessions']));
        self::assertCount(480, array_merge(...array_column($data['sessions'], 'answers')));
    }

    /** Failed reservations leave both evictable history and active drafts intact. */
    public function testBatchCapacityFailurePreservesTheSnapshot(): void
    {
        $data = ['sessions' => [
            'ongoing' => ['status' => 'IN_PROGRESS', 'answers' => array_fill(0, 495, []), 'drafts' => [[42]]],
            'old' => ['status' => 'COMPLETED', 'answers' => [[], []], 'ended_at' => 10],
        ]];
        $original = $data;

        Progress::makeAnswerSpace($data, 0);
        self::assertSame($original, $data);
        try {
            Progress::makeAnswerSpace($data, 10);
            self::fail('Expected the batch reservation to fail.');
        } catch (ConflictException) {
            self::assertSame($original, $data);
        }
    }

    /** Distinguish an unanswered test from a test with no eligible questions. */
    public function testUnansweredTestResultsDistinguishZeroFromUnmeasured(): void
    {
        $session = [
            'id' => 'example',
            'mode' => 'MOCK_TEST',
            'status' => 'COMPLETED',
            'slots' => [1 => ['excluded' => false], ['excluded' => true]],
            'answers' => [],
        ];
        $session['test_result'] = [
            'counts' => MockTestResult::counts($session['slots'], []), 'domains' => [],
        ];
        $result = Progress::result($session);
        self::assertEquals(0, $result['accuracy']);
        self::assertSame(1, $result['unanswered_count']);
        self::assertSame(0, $result['incorrect_count']);
        self::assertSame(1, $result['excluded_count']);

        $session['slots'][1]['excluded'] = true;
        $session['test_result']['counts'] = MockTestResult::counts($session['slots'], []);
        $result = Progress::result($session);
        self::assertNull($result['accuracy']);
        self::assertSame(0, $result['denominator']);
    }

    /** The approved counts and default settings are available on both transports. */
    public function testPracticeSettings(): void
    {
        self::assertSame([
            'domain_codes' => [], 'question_count' => 10, 'order' => 'RANDOM', 'shuffle_choices' => true,
        ], Practice::settings([]));
        foreach ([5, 10, 20, 50] as $count) {
            self::assertSame($count, Practice::settings(['question_count' => (string)$count])['question_count']);
        }
        self::assertSame(['alpha', 'beta'], Practice::settings(['domain_codes' => ['beta', 'alpha']])['domain_codes']);
        $this->expectException(BadRequestException::class);
        Practice::settings(['domain_codes' => ['alpha', 'alpha']]);
    }
}
