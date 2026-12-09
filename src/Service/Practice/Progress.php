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
     * Find the adjacent positions that can be opened from the displayed question.
     *
     * @param array<string,mixed> $session Exercise after applying publication restrictions.
     * @param int $position Displayed position.
     * @return array{previous:?int,next:?int}
     */
    public static function navigation(array $session, int $position): array
    {
        $neighbors = ['previous' => null, 'next' => null];
        $mock = $session['mode'] === Practice::MOCK_TEST;
        $active = $session['status'] === 'IN_PROGRESS';
        if (!$active && ($session['status'] !== 'COMPLETED' || ($mock && !isset($session['test_result'])))) {
            return $neighbors;
        }

        $answered = isset($session['answers'][$position]);
        $unanswered = $active && !$mock && $answered ? self::next($session) : null;
        foreach ($session['slots'] as $number => $slot) {
            if ($slot['excluded']) {
                continue;
            }
            $canReview = $mock || isset($session['answers'][$number]);
            if ($number < $position && $canReview) {
                $neighbors['previous'] = $number;
            } elseif ($number > $position && ($mock || $answered) && ($canReview || $number === $unanswered)) {
                $neighbors['next'] = $number;
                break;
            }
        }

        return $neighbors;
    }

    /**
     * Calculate results for the exercise mode.
     *
     * @param array<string, mixed> $session Stored exercise snapshot.
     * @return array<string, mixed>
     */
    public static function result(array $session): array
    {
        if ($session['mode'] === Practice::MOCK_TEST && isset($session['test_result'])) {
            $result = $session['test_result'];
            $score = MockTestResult::score($result['counts']);

            return $score + [
                'session_id' => $session['id'], 'status' => $session['status'],
                'denominator' => $score['question_count'] - $score['excluded_count'],
                'domains' => array_values(array_map(
                    static fn(array $domain): array => ['domain_code' => $domain['code']]
                        + MockTestResult::score($domain['counts']),
                    $result['domains'],
                )),
            ];
        }
        $valid = array_filter($session['slots'], static fn(array $slot): bool => !$slot['excluded']);
        $answers = array_intersect_key($session['answers'], $valid);
        $correct = count(array_filter(array_column($answers, 'correct')));
        $denominator = count($answers);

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
     * Project common learning API state.
     *
     * @param array<string,mixed> $session Owned exercise.
     * @return array<string,mixed>
     */
    public static function state(array $session): array
    {
        $result = self::result($session);
        $answered = $result['answered_count'];
        if ($session['mode'] === Practice::MOCK_TEST && !isset($session['test_result'])) {
            $answered = count(array_filter(
                $session['drafts'] ?? [],
                static fn(array $draft, int $position): bool => $draft['selected'] !== []
                    && !$session['slots'][$position]['excluded'],
                ARRAY_FILTER_USE_BOTH,
            ));
        }

        return [
            'session_id' => $session['id'], 'mode' => $session['mode'], 'status' => $session['status'],
            'revision' => $session['revision'], 'question_count' => $result['question_count'],
            'current_position' => $session['position'], 'answered_count' => $answered,
            'excluded_count' => $result['excluded_count'], 'end_reason' => $session['reason'],
        ];
    }

    /**
     * Reserve capacity for all answers in one save.
     *
     * @param array<string, mixed> $data Guest data within the current storage lock.
     * @param non-negative-int $incoming Number of new confirmed answers.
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
