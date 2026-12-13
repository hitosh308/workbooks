<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\ExamSchedule;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ExamScheduleTest extends TestCase
{
    /** Calendar dates are displayed as announced and expire at the next JST midnight. */
    public function testDateOnlyDeadlineUsesJapanCalendarDays(): void
    {
        $rows = [$this->round('round', [
            'apply_starts_at' => '2026-12-01 15:00:00',
            'apply_starts_precision' => 'DATE',
            'apply_deadline_exclusive_at' => '2026-12-04 15:00:00',
            'apply_deadline_precision' => 'DATE',
        ])];
        $cases = [
            '2026-12-01T23:59:59.999999+09:00' => ['受付前', null],
            '2026-12-02T00:00:00+09:00' => ['受付中', 'あと2日'],
            '2026-12-03T23:59:59.999999+09:00' => ['受付中', 'あと1日'],
            '2026-12-04T00:00:00+09:00' => ['受付中', '締切当日'],
            '2026-12-04T23:59:59.999999+09:00' => ['受付中', '締切当日'],
            '2026-12-05T00:00:00+09:00' => ['受付終了', null],
            '2026-12-05T00:00:00.000001+09:00' => ['受付終了', null],
        ];
        foreach ($cases as $at => $expected) {
            $round = ExamSchedule::upcoming($rows, new DateTimeImmutable($at))[0];
            self::assertSame($expected, [$round['status'], $round['countdown']]);
            self::assertSame(['iso' => '2026-12-04', 'label' => '2026年12月4日'], $round['dates']['apply_deadline']);
        }
    }

    /** Timed deadlines and missing reception boundaries have distinct states. */
    public function testTimedDeadlineAndIncompleteReception(): void
    {
        $round = $this->round('timed', [
            'apply_starts_at' => '2026-12-01 00:00:00',
            'apply_starts_precision' => 'TIME',
            'apply_deadline_exclusive_at' => '2026-12-04 06:30:00.123456',
            'apply_deadline_precision' => 'TIME',
        ]);
        $before = new DateTimeImmutable('2026-12-04T15:30:00.123455+09:00');
        $at = new DateTimeImmutable('2026-12-04T15:30:00.123456+09:00');
        $result = ExamSchedule::upcoming([$round], $before)[0];
        self::assertSame('あと0日0時間1分', $result['countdown']);
        self::assertSame('2026-12-04T15:30:00.123456+09:00', $result['dates']['apply_deadline']['iso']);
        self::assertSame('受付終了', ExamSchedule::upcoming([$round], $at)[0]['status']);
        $after = new DateTimeImmutable('2026-12-04T15:30:00.123457+09:00');
        self::assertNull(ExamSchedule::upcoming([$round], $after)[0]['countdown']);

        $round['apply_starts_at'] = $round['apply_starts_precision'] = null;
        self::assertSame('受付期間未確認', ExamSchedule::upcoming([$round], $before)[0]['status']);
        self::assertNull(ExamSchedule::upcoming([$round], $before)[0]['countdown']);
        self::assertSame('受付終了', ExamSchedule::upcoming([$round], $at)[0]['status']);
    }

    /** Keep published future rounds and select the lead from today's candidates. */
    public function testRoundPriorityAndExclusiveEnds(): void
    {
        $noStart = ['exam_starts_at' => null, 'exam_starts_precision' => null];
        $rows = [
            $this->round('rolling', ['kind' => 'CBT', 'rolling' => 1] + $noStart),
            $this->round('unknown', ['kind' => 'UNANNOUNCED'] + $noStart),
            $this->round('first', []),
            $this->round('second', []),
            $this->round('future', [
                'exam_starts_at' => '2026-12-12 01:00:00', 'exam_starts_precision' => 'TIME',
            ]),
            $this->round('future-cbt', [
                'kind' => 'CBT', 'exam_starts_at' => '2026-12-14 15:00:00',
            ]),
        ];
        $get = static fn(string $at): array => ExamSchedule::upcoming($rows, new DateTimeImmutable($at));
        $names = static fn(array $rounds): array => array_column(array_column($rounds, 'row'), 'code');
        $during = $get('2026-12-10T00:00:00+09:00');
        self::assertSame(['first', 'second', 'future', 'rolling', 'unknown', 'future-cbt'], $names($during));
        self::assertSame([0, 0, 1, 2, 3, 4], array_column($during, 'rank'));
        self::assertSame('随時受付', $during[3]['status']);
        self::assertSame(['future', 'rolling', 'unknown', 'future-cbt'], $names($get('2026-12-11T00:00:00+09:00')));
        self::assertSame(['rolling', 'unknown', 'future-cbt'], $names($get('2026-12-12T10:00:00+09:00')));

        $period = $this->round('period', ['exam_ends_exclusive_at' => '2026-12-11 15:00:00', 'exam_ends_precision' => 'DATE']);
        $published = [$period];
        $before = ExamSchedule::upcoming($published, new DateTimeImmutable('2026-12-11T23:59:59+09:00'));
        self::assertSame('2026-12-11', $before[0]['dates']['exam_ends']['iso']);
        self::assertSame([], ExamSchedule::upcoming($published, new DateTimeImmutable('2026-12-12T00:00:00+09:00')));
    }

    /**
     * @param array<string,mixed> $fields Fields specific to this occurrence.
     * @return array<string,mixed>
     */
    private function round(string $code, array $fields): array
    {
        return $fields + [
            'code' => $code, 'kind' => 'FIXED', 'rolling' => 0,
            'exam_starts_at' => '2026-12-09 15:00:00', 'exam_starts_precision' => 'DATE',
            'exam_ends_exclusive_at' => null, 'exam_ends_precision' => null,
            'apply_starts_at' => null, 'apply_starts_precision' => null,
            'apply_deadline_exclusive_at' => null, 'apply_deadline_precision' => null,
        ];
    }
}
