<?php
declare(strict_types=1);

namespace App\Service\Question;

use App\Service\PublicQuestions;
use Cake\Database\Driver\Mysql;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;

/**
 * Reads DEV-006 catalog content at the requested scope and version.
 */
final class QuestionReader
{
    private PublicQuestions $publicQuestions;

    /**
     * @param \Cake\ORM\Locator\LocatorInterface $tables Application tables.
     */
    public function __construct(private LocatorInterface $tables)
    {
        $this->publicQuestions = new PublicQuestions($tables);
    }

    /**
     * @param int $examId Requested exam version.
     * @param string $code Public question code.
     * @param int|null $versionId Selected eligible question version, if already resolved.
     * @return \App\Service\Question\Question|null
     */
    public function forNewExercise(int $examId, string $code, ?int $versionId = null): ?Question
    {
        $query = $this->publicQuestions->forVersions([$examId])->where(['q.code' => $code], ['q.code' => 'string']);
        if ($versionId !== null) {
            $query->where([
                'ExamQuestions.question_version_id' => $versionId, 'qv.score_invalidated_at IS' => null,
            ]);
        }

        return $this->read($query);
    }

    /**
     * @param int $examId Fixed exam version.
     * @param int $inclusionId Fixed inclusion.
     * @param int $versionId Fixed question version.
     * @param bool $lock Use a current read under the publication transaction.
     * @return \App\Service\Question\Question|null
     */
    public function forStartedSlot(int $examId, int $inclusionId, int $versionId, bool $lock = false): ?Question
    {
        return $this->read($this->publicQuestions->forStartedSlot($examId, $inclusionId, $versionId), $lock);
    }

    /**
     * @param \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface> $query Scoped catalog lookup.
     * @param bool $lock Use a current read under the publication transaction.
     * @return \App\Service\Question\Question|null
     */
    private function read(SelectQuery $query, bool $lock = false): ?Question
    {
        $lock = $lock && $query->getConnection()->getDriver() instanceof Mysql;
        if ($lock) {
            $query->epilog('FOR SHARE');
        }
        $row = $query->select([
            'inclusion_id' => 'ExamQuestions.id', 'question_id' => 'q.id', 'code' => 'q.code',
            'exam_id' => 'ev.id', 'exam' => 'ev.name',
            'certification_id' => 'c.id', 'certification' => 'c.name', 'version_id' => 'qv.id',
            'version_no' => 'qv.version_no', 'type' => 'qv.question_type', 'body' => 'qv.body',
            'explanation' => 'qv.explanation', 'difficulty' => 'qv.difficulty', 'status' => 'qv.status',
            'required' => 'qv.required_selection_count', 'shuffle' => 'qv.shuffle_enabled',
        ])->first();
        if ($row === null) {
            return null;
        }
        $choiceRows = $this->tables->get('QuestionChoices', ['allowFallbackClass' => true])->find()
            ->select(['id', 'body', 'is_correct', 'explanation'])
            ->where(['question_version_id' => $row->get('version_id')])
            ->orderByAsc('sort_order');
        if ($lock) {
            $choiceRows->epilog('FOR SHARE');
        }
        $choices = [];
        foreach ($choiceRows as $choice) {
            $choices[] = [
                'id' => (int)$choice->get('id'),
                'body' => (string)$choice->get('body'),
                'is_correct' => (bool)$choice->get('is_correct'),
                'explanation' => (string)$choice->get('explanation'),
            ];
        }

        $db = $query->getConnection();
        $group = QuestionGroups::forVersion($db, (int)$row->get('version_id'), $lock);
        if ($group !== null && QuestionGroups::brokenMedia($db, [(int)$group['id']])) {
            return null;
        }

        return new Question([
            'id' => (int)$row->get('question_id'),
            'version_id' => (int)$row->get('version_id'),
            'version_no' => (int)$row->get('version_no'),
            'exam_id' => (int)$row->get('exam_id'),
            'inclusion_id' => (int)$row->get('inclusion_id'),
            'exam' => (string)$row->get('exam'),
            'certification_id' => (int)$row->get('certification_id'),
            'certification' => (string)$row->get('certification'),
            'code' => (string)$row->get('code'),
            'type' => (string)$row->get('type'),
            'body' => (string)$row->get('body'),
            'explanation' => (string)$row->get('explanation'),
            'difficulty' => (string)$row->get('difficulty'),
            'required' => $row->get('required') === null ? null : (int)$row->get('required'),
            'shuffle' => (bool)$row->get('shuffle'),
            'status' => (string)$row->get('status'),
        ], $choices, $group === null ? null : QuestionGroups::prompt($group));
    }
}
