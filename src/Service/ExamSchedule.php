<?php
declare(strict_types=1);

namespace App\Service;

use DateTimeImmutable;
use DateTimeZone;

final class ExamSchedule
{
    private const DAY = 86400000;
    private const JST_OFFSET = 32400000;
    private const BOUNDARIES = [
        'exam_starts' => 'exam_starts_at',
        'exam_ends' => 'exam_ends_exclusive_at',
        'apply_starts' => 'apply_starts_at',
        'apply_deadline' => 'apply_deadline_exclusive_at',
    ];

    /**
     * Keep the database's start/code order for ties. A future CBT is visible
     * among the other announced rounds until it qualifies for the lead.
     *
     * @param list<array<string,mixed>> $rows Published occurrences ordered by start and code.
     * @return list<array<string,mixed>>
     */
    public static function upcoming(array $rows, DateTimeImmutable $now): array
    {
        $utc = new DateTimeZone('UTC');
        $jst = new DateTimeZone('Asia/Tokyo');
        $moment = self::milliseconds($now);
        $rounds = [];
        foreach ($rows as $row) {
            $dates = $bounds = [];
            foreach (self::BOUNDARIES as $key => $column) {
                $stamp = isset($row[$column]) ? new DateTimeImmutable($row[$column], $utc) : null;
                $precision = $row[$key . '_precision'];
                $bounds[$key] = $stamp === null ? null : self::milliseconds($stamp);
                if ($stamp === null) {
                    continue;
                }
                $local = $stamp->setTimezone($jst);
                if ($precision === 'DATE') {
                    if ($key === 'exam_ends' || $key === 'apply_deadline') {
                        $local = $local->modify('-1 day');
                    }
                    $dates[$key] = [
                        'iso' => $local->format('Y-m-d'), 'label' => $local->format('Y年n月j日'),
                    ];
                } else {
                    $fraction = rtrim($local->format('u'), '0');
                    $dates[$key] = [
                        'iso' => $local->format('Y-m-d\TH:i:s') . ($fraction === '' ? '' : '.' . $fraction) . '+09:00',
                        'label' => $local->format($local->format('s.u') === '00.000000' ? 'Y年n月j日 H:i' : 'Y年n月j日 H:i:s')
                            . ($fraction === '' ? '' : '.' . $fraction) . ' JST',
                    ];
                }
            }

            $start = $bounds['exam_starts'];
            $end = $bounds['exam_ends'];
            if ($end === null && $start !== null) {
                if ($row['exam_starts_precision'] === 'TIME') {
                    $end = $start;
                } elseif ($row['kind'] === 'FIXED') {
                    $end = $start + self::DAY;
                }
            }
            if ($end !== null && $moment >= $end) {
                continue;
            }

            $rolling = (bool)$row['rolling'];
            $opens = $bounds['apply_starts'];
            $deadline = $bounds['apply_deadline'];
            $dateOnly = $row['apply_deadline_precision'] === 'DATE';
            $status = match (true) {
                $rolling => '随時受付',
                $deadline !== null && $moment >= $deadline => '受付終了',
                $opens !== null && $moment < $opens => '受付前',
                $opens !== null && $deadline !== null => '受付中',
                default => '受付期間未確認',
            };
            $rounds[] = [
                'row' => $row, 'dates' => $dates, 'status' => $status,
                'countdown' => $status === '受付中' && $deadline !== null
                    ? self::countdown($moment, $deadline, $dateOnly) : null,
                'rank' => match ($row['kind']) {
                    'FIXED' => $moment >= $start ? 0 : 1,
                    'CBT' => $start === null || $moment >= $start ? 2 : 4,
                    default => 3,
                },
                'client' => [
                    'kind' => $row['kind'], 'start' => $start, 'end' => $end, 'rolling' => $rolling,
                    'opens' => $opens, 'deadline' => $deadline, 'dateOnly' => $dateOnly,
                ],
            ];
        }
        usort($rounds, static fn(array $a, array $b): int => $a['rank'] <=> $b['rank']);

        return $rounds;
    }

    /** Convert UTC boundaries and the comparison clock to the same unit used by JavaScript. */
    private static function milliseconds(DateTimeImmutable $date): float
    {
        return (float)$date->format('U') * 1000 + (int)$date->format('u') / 1000;
    }

    /** Use JST calendar days for date-only deadlines and remaining minutes for timed deadlines. */
    private static function countdown(float $now, float $deadline, bool $dateOnly): string
    {
        if ($dateOnly) {
            $days = floor(($deadline + self::JST_OFFSET) / self::DAY) - 1
                - floor(($now + self::JST_OFFSET) / self::DAY);

            return $days === 0.0 ? '締切当日' : "あと{$days}日";
        }
        $minutes = (int)ceil(($deadline - $now) / 60000);

        return sprintf('あと%d日%d時間%d分', intdiv($minutes, 1440), intdiv($minutes % 1440, 60), $minutes % 60);
    }
}
