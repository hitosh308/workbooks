<?php
declare(strict_types=1);

namespace App\Service;

use App\Service\Question\ExplanationService;
use App\Service\Question\QuestionGroups;
use Cake\Database\Driver\Mysql;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;
use InvalidArgumentException;

final class PublicQuestions
{
    /**
     * Use the application table locator.
     *
     * @param \Cake\ORM\Locator\LocatorInterface $tables Application table locator.
     */
    public function __construct(private LocatorInterface $tables)
    {
    }

    /**
     * The active, published question identities eligible for a new exercise.
     *
     * @param list<int> $versionIds Selected exam version IDs.
     * @return \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface>
     */
    public function forVersions(array $versionIds): SelectQuery
    {
        return $this->published($versionIds)->where(['ExamQuestions.status' => 'ACTIVE']);
    }

    /**
     * Resolve active inclusions across published exams for a bounded set of question identities.
     *
     * @param list<int> $questionIds Question IDs.
     * @return \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface>
     */
    public function forQuestions(array $questionIds): SelectQuery
    {
        return $this->published()->where([
            'ExamQuestions.question_id IN' => $questionIds, 'ExamQuestions.status' => 'ACTIVE',
        ]);
    }

    /**
     * @param int $examId Exam version ID from the saved slot.
     * @param int $inclusionId Exact inclusion ID from the saved slot.
     * @param int $questionVersionId Exact question version ID from the saved slot.
     * @return \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface>
     */
    public function forStartedSlot(int $examId, int $inclusionId, int $questionVersionId): SelectQuery
    {
        return $this->forStartedSlots($examId, [$inclusionId])->where([
            'ExamQuestions.question_version_id' => $questionVersionId,
        ]);
    }

    /**
     * Check pinned inclusions with one publication query.
     *
     * @param int $examId Exam version ID from the saved slots.
     * @param list<int> $inclusionIds Exact inclusion IDs from the saved slots.
     * @return \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface>
     */
    public function forStartedSlots(int $examId, array $inclusionIds): SelectQuery
    {
        return $this->forStartedExams([$examId], $inclusionIds);
    }

    /**
     * @param list<int> $examIds Exam versions represented in saved sessions.
     * @param list<int> $inclusionIds Saved inclusion IDs.
     * @return \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface>
     */
    public function forStartedExams(array $examIds, array $inclusionIds): SelectQuery
    {
        return $this->published($examIds, started: true)->where([
            'ExamQuestions.id IN' => $inclusionIds,
            'ExamQuestions.status IN' => ['ACTIVE', 'SUPERSEDED'],
            'qv.score_invalidated_at IS' => null,
        ]);
    }

    /**
     * @param list<int>|null $versionIds Selected exam version IDs, or null for a question-scoped query.
     * @param bool $started Allow an older group for fixed inclusions.
     * @return \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface>
     */
    private function published(?array $versionIds = null, bool $started = false): SelectQuery
    {
        if ($versionIds === []) {
            throw new InvalidArgumentException('At least one exam version is required.');
        }

        $query = $this->tables->get('ExamQuestions', ['allowFallbackClass' => true])->find()
            ->innerJoin(['ev' => 'exam_versions'], 'ev.id = ExamQuestions.exam_version_id')
            ->innerJoin(['c' => 'certifications'], 'c.id = ev.certification_id')
            ->innerJoin(['q' => 'questions'], 'q.id = ExamQuestions.question_id AND q.certification_id = c.id')
            ->innerJoin(
                ['qv' => 'question_versions'],
                'qv.id = ExamQuestions.question_version_id AND qv.question_id = q.id',
            )
            ->where([
                'ev.status' => 'PUBLISHED',
                'c.status' => 'PUBLISHED',
                'q.status' => 'PUBLISHED',
                'qv.status' => 'PUBLISHED',
                'qv.content_hidden' => 0,
            ]);

        QuestionGroups::constrain($query, $started);

        return $versionIds === null ? $query : $query->where(['ExamQuestions.exam_version_id IN' => $versionIds]);
    }

    /**
     * Return distinct eligible question counts keyed by version.
     *
     * @param list<int> $versionIds Selected exam version IDs.
     * @return array<int, int>
     */
    public function counts(array $versionIds): array
    {
        if (!$versionIds) {
            return [];
        }

        $rows = $this->forVersions($versionIds)->select([
            'exam' => 'ExamQuestions.exam_version_id', 'question' => 'ExamQuestions.question_id',
            'version' => 'ExamQuestions.question_version_id',
        ]);
        $questions = [];
        foreach ($this->readyRows($rows) as $row) {
            $questions[(int)$row['exam']][(int)$row['question']] = true;
        }

        return array_map('count', $questions);
    }

    /**
     * Apply the same version quality gate to catalog counts and practice candidates.
     *
     * @param \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface> $query Selects the version alias.
     * @param bool $lock Hold shared publication locks.
     * @return list<array<string,mixed>>
     */
    public function readyRows(SelectQuery $query, bool $lock = false): array
    {
        if ($lock && $query->getConnection()->getDriver() instanceof Mysql) {
            $query->epilog('FOR SHARE');
        }
        $db = $query->getConnection();
        if (QuestionGroups::installed($db)) {
            $query->select(['visibility_group' => 'qgv.id']);
        }
        $rows = $query->where(['qv.score_invalidated_at IS' => null])->disableHydration()->all()->toList();
        $broken = QuestionGroups::brokenMedia($db, array_map('intval', array_filter(
            array_column($rows, 'visibility_group'),
        )));
        $ready = (new ExplanationService($query->getConnection()))
            ->ready(array_map('intval', array_column($rows, 'version')), $lock);

        return array_values(array_filter($rows, static fn(array $row): bool => isset($ready[(int)$row['version']])
            && !isset($broken[(int)($row['visibility_group'] ?? 0)])));
    }
}
