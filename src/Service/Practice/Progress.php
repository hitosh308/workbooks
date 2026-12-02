<?php
declare(strict_types=1);

namespace App\Service\Practice;

use Cake\Http\Exception\ConflictException;

final class Progress
{
    /**
     * Check whether an exercise has ended.
     *
     * @param string $status Exercise or response status.
     * @return bool
     */
    public static function terminal(string $status): bool
    {
        return in_array($status, ['TERMINATED', 'COMPLETED'], true);
    }

    /**
     * Find the first unanswered eligible slot.
     *
     * @param array<string, mixed> $session Stored exercise snapshot.
     * @return ?int
     */
    public static function next(array $session): ?int
    {
        foreach ($session['slots'] as $position => $slot) {
            if (!$slot['excluded'] && !isset($session['answers'][$position])) {
                return $position;
            }
        }

        return null;
    }

    /**
     * Calculate results for the exercise mode.
     *
     * @param array<string, mixed> $session Stored exercise snapshot.
     * @return array<string, mixed>
     */
    public static function result(array $session): array
    {
        $valid = array_filter($session['slots'], static fn(array $slot): bool => !$slot['excluded']);
        $answers = array_intersect_key($session['answers'], $valid);
        $correct = count(array_filter(array_column($answers, 'correct')));
        $denominator = $session['mode'] === 'MOCK_TEST' ? count($valid) : count($answers);

        return [
            'session_id' => $session['id'], 'status' => $session['status'],
            'question_count' => count($session['slots']), 'answered_count' => count($answers),
            'correct_count' => $correct, 'incorrect_count' => count($answers) - $correct,
            'unanswered_count' => count($valid) - count($answers),
            'excluded_count' => count($session['slots']) - count($valid),
            'accuracy' => $denominator ? 100 * $correct / $denominator : null,
            'denominator' => $denominator, 'domains' => [],
        ];
    }

    /**
     * Reserve capacity for all answers in one save.
     *
     * @param array<string, mixed> $data Guest data within the current storage lock.
     * @param int<0, 50> $incoming Number of new confirmed answers.
     * @return void
     */
    public static function makeAnswerSpace(array &$data, int $incoming = 1): void
    {
        if ($incoming === 0) {
            return;
        }

        $count = 0;
        $evictable = [];
        foreach ($data['sessions'] as $id => $session) {
            $answers = count($session['answers']);
            $count += $answers;
            if ($answers && self::terminal($session['status']) && empty($session['migration_pending'])) {
                $evictable[$id] = $session['ended_at'];
            }
        }
        asort($evictable);
        $remove = [];
        foreach (array_keys($evictable) as $id) {
            if ($count + $incoming <= 500) {
                break;
            }
            $count -= count($data['sessions'][$id]['answers']);
            $remove[] = $id;
        }
        if ($count + $incoming > 500) {
            throw new ConflictException('回答履歴が上限に達しました。進行中または中断中の演習を終了してから再試行してください。');
        }
        foreach ($remove as $id) {
            unset($data['sessions'][$id]);
        }
    }
}
