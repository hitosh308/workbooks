<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Practice;

use App\Service\Practice\GuestPractice;
use App\Service\Practice\Progress;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;
use PHPUnit\Framework\TestCase;

final class ProgressTest extends TestCase
{
    /** Check the practice and future test denominators against the same snapshot. */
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

        $session['mode'] = 'MOCK_TEST';
        self::assertEquals(50, Progress::result($session)['accuracy']);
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

    /** The approved counts and default settings are available on both transports. */
    public function testPracticeSettings(): void
    {
        self::assertSame([
            'domain_codes' => [], 'question_count' => 10, 'order' => 'RANDOM', 'shuffle_choices' => true,
        ], GuestPractice::settings([]));
        foreach ([5, 10, 20, 50] as $count) {
            self::assertSame($count, GuestPractice::settings(['question_count' => (string)$count])['question_count']);
        }
        self::assertSame(['alpha', 'beta'], GuestPractice::settings(['domain_codes' => ['beta', 'alpha']])['domain_codes']);
        $this->expectException(BadRequestException::class);
        GuestPractice::settings(['domain_codes' => ['alpha', 'alpha']]);
    }
}
