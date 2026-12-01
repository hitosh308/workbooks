<?php
declare(strict_types=1);

namespace App\Service\Question;

use App\Service\PublicQuestions;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;
use DateTimeImmutable;
use DateTimeZone;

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
     * @return \App\Service\Question\Question|null
     */
    public function forNewExercise(int $examId, string $code): ?Question
    {
        return $this->read($this->publicQuestions->forVersions([$examId])->where(['q.code' => $code], [
            'q.code' => 'string',
        ]));
    }

    /**
     * @param int $examId Fixed exam version.
     * @param int $inclusionId Fixed inclusion.
     * @param int $versionId Fixed question version.
     * @return \App\Service\Question\Question|null
     */
    public function forStartedSlot(int $examId, int $inclusionId, int $versionId): ?Question
    {
        return $this->read($this->publicQuestions->forStartedSlot($examId, $inclusionId, $versionId));
    }

    /**
     * @param \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface> $query Scoped catalog lookup.
     * @return \App\Service\Question\Question|null
     */
    private function read(SelectQuery $query): ?Question
    {
        $row = $query->select([
            'inclusion_id' => 'ExamQuestions.id', 'question_id' => 'q.id', 'code' => 'q.code',
            'exam_id' => 'ev.id', 'exam' => 'ev.name',
            'certification_id' => 'c.id', 'certification' => 'c.name', 'version_id' => 'qv.id',
            'version_no' => 'qv.version_no', 'type' => 'qv.question_type', 'body' => 'qv.body',
            'explanation' => 'qv.explanation', 'difficulty' => 'qv.difficulty', 'status' => 'qv.status',
            'required' => 'qv.required_selection_count', 'shuffle' => 'qv.shuffle_enabled',
            'verified_at' => 'ExamQuestions.suitability_verified_at',
        ])->first();
        if ($row === null) {
            return null;
        }
        $choiceRows = $this->tables->get('QuestionChoices', ['allowFallbackClass' => true])->find()
            ->select(['id', 'body', 'is_correct', 'explanation'])
            ->where(['question_version_id' => $row->get('version_id')])
            ->orderByAsc('sort_order')
            ->all();
        $choices = [];
        foreach ($choiceRows as $choice) {
            $choices[] = [
                'id' => (int)$choice->get('id'),
                'body' => (string)$choice->get('body'),
                'is_correct' => (bool)$choice->get('is_correct'),
                'explanation' => (string)$choice->get('explanation'),
            ];
        }

        $verified = $row->get('verified_at');
        $verifiedAt = $verified === null ? null
            : (new DateTimeImmutable((string)$verified, new DateTimeZone('UTC')))->format(DATE_ATOM);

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
            'verified_at' => $verifiedAt,
        ], $choices);
    }
}
