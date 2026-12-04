<?php
declare(strict_types=1);

namespace App\Service\Practice;

use Cake\Database\Driver\Mysql;
use DateTimeImmutable;
use DateTimeZone;

/**
 * GAP-020 projection of the currently exercisable questions and their accepted answers.
 *
 * @phpstan-type Slot array{inclusion:int,question:int,version:int}
 * @phpstan-type Answer array<string,mixed>
 * @phpstan-type Projection array{questions:list<Slot>,answers:array<int,non-empty-list<Answer>>}
 */
final class EffectiveAnswers
{
    public const MINOR_CHANGE = 'MINOR';

    /** @param \App\Service\Practice\PracticeCatalog $catalog Public eligibility and approval records. */
    public function __construct(private PracticeCatalog $catalog)
    {
    }

    /**
     * Each nonempty answers list is R in ascending order. Its first entry is the first answer,
     * subsequent entries are retries, and its final entry is the latest answer.
     *
     * @param int $exam Selected exam version.
     * @param array<string,mixed> $data Snapshot owned by the authenticated actor.
     * @param \App\Service\Practice\PracticeStore $store Actor's storage adapter.
     * @param bool $lock Hold publication state stable through start.
     * @param list<int>|null $questionIds Optional question subset for a history detail.
     * @return Projection
     */
    public function project(
        int $exam,
        array $data,
        PracticeStore $store,
        bool $lock = false,
        ?array $questionIds = null,
    ): array {
        $questions = $this->catalog->candidates($exam, [], null, $lock, $questionIds);
        if (!$questions) {
            return ['questions' => [], 'answers' => []];
        }

        $ids = array_column($questions, 'question');
        $answers = $store instanceof MemberStore
            ? $store->acceptedAnswers($exam, $ids) : ($this->guestAnswers([$exam => $ids], $data)[$exam] ?? []);

        return $this->projections([$exam => $questions], [$exam => $answers], $lock)[$exam];
    }

    /**
     * Read My Page's exam scopes together without combining their histories.
     *
     * @param list<int> $exams Selected exam versions.
     * @param array<string,mixed> $data Snapshot owned by the authenticated actor.
     * @param \App\Service\Practice\PracticeStore $store Actor's storage adapter.
     * @return array<int,Projection>
     */
    public function projectExams(array $exams, array $data, PracticeStore $store): array
    {
        $questions = $this->catalog->candidateSets($exams) + array_fill_keys($exams, []);
        $ids = array_map(static fn(array $slots): array => array_column($slots, 'question'), $questions);
        $answers = $store instanceof MemberStore
            ? $store->acceptedAnswersForExams($ids) : $this->guestAnswers($ids, $data);

        return $this->projections($questions, $answers, false);
    }

    /**
     * @param array<int,list<Slot>> $questions Current question slots by exam.
     * @param array<int,list<Answer>> $answers Accepted answers by exam.
     * @param bool $lock Hold publication state for a write.
     * @return array<int,Projection>
     */
    private function projections(array $questions, array $answers, bool $lock): array
    {
        $answeredQuestions = [];
        foreach ($answers as $exam => $accepted) {
            $ids = array_fill_keys(array_column($accepted, 'question_id'), true);
            foreach ($questions[$exam] as $slot) {
                if (isset($ids[$slot['question']])) {
                    $answeredQuestions[$slot['question']] = true;
                }
            }
        }
        if (!$answeredQuestions) {
            return array_map(static fn(array $slots): array => ['questions' => $slots, 'answers' => []], $questions);
        }

        $db = $this->catalog->connection();
        $lockClause = $lock && $db->getDriver() instanceof Mysql ? ' FOR SHARE' : '';
        $versions = [];
        foreach (array_chunk(array_keys($answeredQuestions), 500) as $batch) {
            $marks = implode(',', array_fill(0, count($batch), '?'));
            $rows = $db->execute(
                "SELECT id, question_id, version_no, predecessor_version_id, change_type, inherits_history,
                        status, score_invalidated_at
                 FROM question_versions WHERE question_id IN ($marks) ORDER BY question_id, id$lockClause",
                $batch,
            )->fetchAll('assoc');
            foreach ($rows as $row) {
                $versions[(int)$row['id']] = $row;
            }
        }
        $edgeVersions = array_filter(
            $versions,
            static fn(array $row): bool => $row['change_type'] === self::MINOR_CHANGE
                && (bool)$row['inherits_history'] && $row['status'] !== 'DRAFT',
        );
        $approved = $this->catalog->explanations->ready(array_keys($edgeVersions), $lock);

        $projected = [];
        foreach ($questions as $exam => $slots) {
            $projected[$exam] = [
                'questions' => $slots, 'answers' => self::resolve($slots, $answers[$exam] ?? [], $versions, $approved),
            ];
        }

        return $projected;
    }

    /**
     * @param non-empty-list<Answer> $answers Ordered answers for one question.
     */
    public static function latestCorrect(array $answers): bool
    {
        return (bool)$answers[array_key_last($answers)]['correct'];
    }

    /**
     * @param list<Slot> $questions Current questions.
     * @param list<Answer> $answers Accepted answers scoped to the actor and exam.
     * @param array<int,Answer> $versions Version metadata keyed by ID.
     * @param array<int,mixed> $approved Valid adopted reviews, keyed by version ID.
     * @return array<int,non-empty-list<Answer>>
     */
    public static function resolve(array $questions, array $answers, array $versions, array $approved): array
    {
        $compatible = [];
        foreach ($questions as $question) {
            $id = $question['question'];
            $current = $question['version'];
            while (isset($versions[$current])) {
                $version = $versions[$current];
                $compatible[$id][$current] = true;
                $previous = (int)$version['predecessor_version_id'];
                $parent = $versions[$previous] ?? null;
                if (
                    !isset($approved[$current]) || !$version['inherits_history']
                    || $version['change_type'] !== self::MINOR_CHANGE || $version['status'] === 'DRAFT'
                    || $parent === null || $parent['status'] === 'DRAFT' || (int)$parent['question_id'] !== $id
                ) {
                    break;
                }
                if (isset($compatible[$id][$previous])) {
                    $compatible[$id] = [$question['version'] => true];
                    break;
                }
                if ((int)$parent['version_no'] < 1 || (int)$parent['version_no'] >= (int)$version['version_no']) {
                    break;
                }
                $current = $previous;
            }
        }

        $unique = [];
        foreach ($answers as $answer) {
            $uuid = $answer['id'];
            if (!array_key_exists($uuid, $unique)) {
                $unique[$uuid] = $answer;
            } elseif ($unique[$uuid] !== $answer) {
                $unique[$uuid] = null;
            }
        }
        $result = [];
        foreach ($unique as $answer) {
            if ($answer === null || !$answer['valid']) {
                continue;
            }
            $question = (int)$answer['question_id'];
            $version = (int)$answer['version_id'];
            if (
                isset($compatible[$question][$version]) && (int)$versions[$version]['question_id'] === $question
                && $versions[$version]['score_invalidated_at'] === null
            ) {
                $result[$question][] = $answer;
            }
        }
        foreach ($result as &$ordered) {
            usort($ordered, self::compare(...));
        }

        return $result;
    }

    /**
     * @param Answer $left Accepted answer.
     * @param Answer $right Accepted answer.
     */
    private static function compare(array $left, array $right): int
    {
        return strcmp($left['answered_at'], $right['answered_at'])
            ?: self::compareSequence($left['guest_order'] ?? 0, $right['guest_order'] ?? 0)
            ?: self::compareSequence($left['sequence'], $right['sequence']);
    }

    /**
     * Compare unsigned BIGINT values without converting PDO decimal strings to floats.
     *
     * @param string|int $left Decimal sequence.
     * @param string|int $right Decimal sequence.
     */
    private static function compareSequence(int|string $left, int|string $right): int
    {
        $left = (string)$left;
        $right = (string)$right;

        return strlen($left) <=> strlen($right) ?: strcmp($left, $right);
    }

    /**
     * Guest iteration preserves the same legacy tie order as history migration.
     *
     * @param array<int,list<int>> $questions Requested question IDs by exam.
     * @param array<string,mixed> $data Owned guest state.
     * @return array<int,list<Answer>>
     */
    private function guestAnswers(array $questions, array $data): array
    {
        $answers = [];
        foreach ($data['sessions'] ?? [] as $session) {
            $exam = $session['exam_id'];
            if (
                !is_int($exam) || empty($questions[$exam]) || ($session['mode'] === Practice::MOCK_TEST
                && !isset($session['test_result']))
            ) {
                continue;
            }
            foreach ($session['answers'] as $position => $answer) {
                $slot = $session['slots'][$position] ?? null;
                if (
                    $slot === null || $answer['exam_id'] !== $exam || $answer['session_id'] !== $session['id']
                    || $answer['question_id'] !== $slot['question'] || $answer['version_id'] !== $slot['version']
                ) {
                    continue;
                }
                $answer['answered_at'] = (new DateTimeImmutable($answer['answered_at']))
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
                $answers[$exam][] = $answer;
            }
        }

        return $answers;
    }
}
