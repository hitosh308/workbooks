<?php
declare(strict_types=1);

namespace App\Service\Question;

use DomainException;
use InvalidArgumentException;
use LogicException;

/**
 * Server-only question snapshot. Use beforeAnswer() for learner-facing data.
 *
 * @phpstan-type GroupPrompt array{code:string,version_no:int,body:string,position:int,total:int}
 * @phpstan-type Choice array{id:int, body:string, is_correct:bool, explanation:string}
 * @phpstan-type QuestionData array{id:int, version_id:int, version_no:int, exam_id:int, inclusion_id:int, exam:string,
 *     certification_id:int, certification:string, code:string, type:string, body:string, explanation:string,
 *     difficulty:string, required:?int, shuffle:bool, status:string}
 * @phpstan-type ResultChoice array{id:int, body:string, is_correct:bool, explanation:string, selected:bool}
 * @phpstan-type Grade array{exam_id:int, inclusion_id:int, version_id:int, selected:list<int>, correct:bool, confidence:?string}
 * @phpstan-type Source array{title:string, url:?string, reference:string}
 */
final class Question
{
    /**
     * @var list<int>
     */
    private array $correctIds;

    /**
     * @param QuestionData $data Version metadata.
     * @param list<Choice> $choices Choices in canonical order.
     * @param GroupPrompt|null $group Shared material for this fixed version.
     */
    public function __construct(
        private readonly array $data,
        private readonly array $choices,
        private readonly ?array $group = null,
    ) {
        $ids = array_column($choices, 'id');
        $correctChoices = array_filter($choices, fn(array $choice): bool => $choice['is_correct']);
        $this->correctIds = array_column($correctChoices, 'id');
        $count = count($ids);
        $correct = count($this->correctIds);
        $required = $data['required'];
        $valid = self::validSelection($data['type'], $correct, $required);
        if (!$valid || $count < 2 || count(array_unique($ids)) !== $count || min($ids) < 1) {
            throw new DomainException('問題データに不整合があります。');
        }
    }

    /** Check the grading shape both when reading practice content and when saving a draft. */
    public static function validSelection(string $type, int $correct, ?int $required): bool
    {
        return match ($type) {
            'SINGLE' => $correct === 1 && ($required === null || $required === 1),
            'MULTIPLE' => $correct > 0 && ($required === null || $required === $correct),
            default => false,
        };
    }

    /**
     * @param bool $shuffleEnabled Learner setting.
     * @return list<int>
     */
    public function newOrder(bool $shuffleEnabled = true): array
    {
        $ids = array_column($this->choices, 'id');
        if ($shuffleEnabled && $this->data['shuffle']) {
            shuffle($ids);
        }

        return $ids;
    }

    /**
     * @param list<int> $order Server-held choice order.
     * @return list<Choice>
     */
    private function ordered(array $order): array
    {
        $choices = array_column($this->choices, null, 'id');
        $expected = array_keys($choices);
        $actual = $order;
        sort($expected);
        sort($actual);
        if ($actual !== $expected) {
            throw new LogicException('保存済みの選択肢順序に不整合があります。');
        }

        return array_map(fn(int $id): array => $choices[$id], $order);
    }

    /**
     * @param list<int> $order Server-held choice order.
     * @return array{id:int, version_id:int, version_no:int, exam_id:int, inclusion_id:int, exam:string, certification_id:int, certification:string,
     *     code:string, type:string, body:string, difficulty:string, required:?int, shuffle:bool, status:string,
     *     choices:list<array{id:int, body:string}>,group?:GroupPrompt}
     */
    public function beforeAnswer(array $order): array
    {
        return [
            'id' => $this->data['id'],
            'version_id' => $this->data['version_id'],
            'version_no' => $this->data['version_no'],
            'exam_id' => $this->data['exam_id'],
            'inclusion_id' => $this->data['inclusion_id'],
            'exam' => $this->data['exam'],
            'certification_id' => $this->data['certification_id'],
            'certification' => $this->data['certification'],
            'code' => $this->data['code'],
            'type' => $this->data['type'],
            'body' => $this->data['body'],
            'difficulty' => $this->data['difficulty'],
            'required' => $this->data['type'] === 'MULTIPLE' ? $this->data['required'] : 1,
            'shuffle' => $this->data['shuffle'],
            'status' => $this->data['status'],
            'choices' => array_map(
                fn(array $choice): array => ['id' => $choice['id'], 'body' => $choice['body']],
                $this->ordered($order),
            ),
        ] + ($this->group === null ? [] : ['group' => $this->group]);
    }

    /**
     * @param mixed $selected Strict integer IDs. HTML adapters convert decimal strings before calling.
     * @param mixed $confidence Optional confidence.
     * @param callable():void|null $beforeGrading Gate checked after validation and before evaluating correctness.
     * @return Grade
     */
    public function grade(mixed $selected, mixed $confidence = null, ?callable $beforeGrading = null): array
    {
        $selected = $this->validateSelection($selected, $confidence);
        if ($beforeGrading !== null) {
            $beforeGrading();
        }
        $correct = $this->correctIds;
        sort($correct);

        return [
            'exam_id' => $this->data['exam_id'],
            'inclusion_id' => $this->data['inclusion_id'],
            'version_id' => $this->data['version_id'],
            'selected' => $selected,
            'correct' => $selected === $correct,
            'confidence' => $confidence,
        ];
    }

    /**
     * Normalize a selection without computing correctness.
     *
     * @param mixed $selected Selected choice IDs.
     * @param mixed $confidence Optional confidence.
     * @param bool $allowClear Whether an empty selection clears a draft.
     * @return list<int>
     */
    public function validateSelection(mixed $selected, mixed $confidence, bool $allowClear = false): array
    {
        if (!is_array($selected) || !array_is_list($selected) || (!$selected && !$allowClear)) {
            throw new InvalidArgumentException('回答を選択してください。');
        }
        $required = $this->data['type'] === 'MULTIPLE' ? $this->data['required'] : 1;
        if ($selected && $required !== null && count($selected) !== $required) {
            throw new InvalidArgumentException(sprintf('選択肢を%d件選んでください。', $required));
        }
        $available = array_fill_keys(array_column($this->choices, 'id'), true);
        $seen = [];
        foreach ($selected as $id) {
            if (!is_int($id) || !isset($available[$id]) || isset($seen[$id])) {
                throw new InvalidArgumentException('選択肢が無効です。');
            }
            $seen[$id] = true;
        }
        if ($confidence !== null && !in_array($confidence, ['LOW', 'NORMAL', 'HIGH'], true)) {
            throw new InvalidArgumentException('自信度が無効です。');
        }
        sort($selected);

        return $selected;
    }

    /**
     * The lookup must read the committed answer for the authorized learner and slot.
     * It must return null when access is denied, persistence failed, or a test is unsubmitted.
     * Obtain this question again through the current publication gate before calling.
     *
     * @param callable(int, int, int):?Grade $findVisibleSavedAnswer Trusted lookup keyed by exam, inclusion and version.
     * @param list<int> $order Server-held choice order.
     * @param list<Source> $sources Published sources for this version.
     * @param string|null $verifiedDate Actual verified date in display format.
     * @return array{correct:?bool, confidence:?string, choices:list<ResultChoice>,
     *     explanation:string, sources:list<Source>, verified_date:?string, version_no:int}|null
     */
    public function afterAnswer(
        callable $findVisibleSavedAnswer,
        array $order,
        array $sources = [],
        ?string $verifiedDate = null,
    ): ?array {
        $answer = $findVisibleSavedAnswer(
            $this->data['exam_id'],
            $this->data['inclusion_id'],
            $this->data['version_id'],
        );
        if (
            $answer === null || $answer['exam_id'] !== $this->data['exam_id']
            || $answer['inclusion_id'] !== $this->data['inclusion_id']
            || $answer['version_id'] !== $this->data['version_id']
        ) {
            return null;
        }

        return $this->review($order, $answer['selected'], $answer['correct'], $answer['confidence']) + [
            'sources' => $sources, 'verified_date' => $verifiedDate,
        ];
    }

    /**
     * Project a committed test slot after the caller checks ownership and present publication.
     *
     * @param list<int> $order Fixed choice order.
     * @param list<int> $selected Committed choices, or an empty list for an unanswered slot.
     * @param bool|null $correct Committed grade, if the slot was answered.
     * @param string|null $confidence Committed confidence.
     * @return array{correct:?bool,confidence:?string,choices:list<ResultChoice>,explanation:string,version_no:int}
     */
    public function review(array $order, array $selected = [], ?bool $correct = null, ?string $confidence = null): array
    {
        return [
            'correct' => $correct,
            'confidence' => $confidence,
            'choices' => array_map(
                fn(array $choice): array => $choice + [
                    'selected' => in_array($choice['id'], $selected, true),
                ],
                $this->ordered($order),
            ),
            'explanation' => $this->data['explanation'],
            'version_no' => $this->data['version_no'],
        ];
    }
}
