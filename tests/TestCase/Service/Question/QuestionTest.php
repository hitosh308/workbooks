<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Question;

use App\Service\Question\Question;
use DomainException;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuestionTest extends TestCase
{
    #[DataProvider('answers')]
    public function testExactSetGrading(string $type, ?int $required, array $selected, bool $correct): void
    {
        $question = $this->question($type, $required);
        foreach ([null, 'LOW', 'NORMAL', 'HIGH'] as $confidence) {
            $result = $question->grade($selected, $confidence);
            self::assertSame($correct, $result['correct']);
            self::assertSame($confidence, $result['confidence']);
            self::assertArrayNotHasKey('points', $result);
        }
    }

    public function testTrueFalseUsesSingleChoiceGrading(): void
    {
        $question = $this->question('SINGLE', 1, choiceCount: 2);
        self::assertTrue($question->grade([11])['correct']);
        self::assertFalse($question->grade([12])['correct']);
    }

    public static function answers(): array
    {
        return [
            'single correct' => ['SINGLE', null, [11], true],
            'single incorrect with five choices' => ['SINGLE', null, [15], false],
            'fixed in reverse' => ['MULTIPLE', 2, [13, 11], true],
            'fixed wrong' => ['MULTIPLE', 2, [11, 12], false],
            'unrestricted exact' => ['MULTIPLE', null, [11, 13], true],
            'unrestricted too few' => ['MULTIPLE', null, [11], false],
            'unrestricted too many' => ['MULTIPLE', null, [11, 13, 15], false],
        ];
    }

    public function testDraftSelectionValidatesWithoutReturningAGrade(): void
    {
        $question = $this->question('MULTIPLE', 2);
        self::assertSame([], $question->validateSelection([], 'HIGH', allowClear: true));
        self::assertSame([11, 13], $question->validateSelection([13, 11], 'LOW', allowClear: true));
        $unanswered = $question->review($question->newOrder(false));
        self::assertNull($unanswered['correct']);
        self::assertNotContains(true, array_column($unanswered['choices'], 'selected'));
    }

    #[DataProvider('invalidAnswers')]
    public function testInvalidAnswers(string $type, ?int $required, mixed $selected, mixed $confidence): void
    {
        $question = $this->question($type, $required);
        $this->expectException(InvalidArgumentException::class);
        $question->grade($selected, $confidence);
    }

    public static function invalidAnswers(): array
    {
        return [
            'empty' => ['MULTIPLE', null, [], null],
            'single too many' => ['SINGLE', null, [11, 12], null],
            'fixed wrong count' => ['MULTIPLE', 2, [11], null],
            'unknown choice' => ['MULTIPLE', null, [99999], null],
            'other version' => ['SINGLE', null, [21], null],
            'duplicates' => ['MULTIPLE', 2, [11, 11], null],
            'string ID' => ['SINGLE', null, ['11'], null],
            'float ID' => ['SINGLE', null, [11.0], null],
            'object-like input' => ['SINGLE', null, ['id' => 11], null],
            'bad confidence' => ['SINGLE', null, [11], 1],
            'unknown confidence' => ['SINGLE', null, [11], 'very high'],
        ];
    }

    #[DataProvider('invalidQuestions')]
    public function testInvalidQuestionIsContentError(string $type, ?int $required, bool $markCorrect): void
    {
        $this->expectException(DomainException::class);
        $this->question($type, $required, markCorrect: $markCorrect);
    }

    public static function invalidQuestions(): array
    {
        return [
            'unsupported type' => ['TEXT', null, true],
            'no correct choice' => ['SINGLE', null, false],
            'mismatched required count' => ['MULTIPLE', 3, true],
        ];
    }

    public function testOrderIsReusableAndHasNoEffectOnGrading(): void
    {
        $question = $this->question('MULTIPLE');
        $canonical = [11, 12, 13, 14, 15];
        self::assertSame($canonical, $question->newOrder(false));
        self::assertSame($canonical, $this->question('MULTIPLE', shuffle: false)->newOrder(true));

        $permutations = [];
        for ($i = 0; $i < 12; $i++) {
            $generated = $question->newOrder();
            self::assertEqualsCanonicalizing($canonical, $generated);
            $permutations[implode(',', $generated)] = true;
        }
        self::assertGreaterThan(1, count($permutations));

        $order = [13, 15, 11, 14, 12];
        $answer = $question->grade([13, 11]);
        $result = $question->afterAnswer(static fn(): array => $answer, $order);
        self::assertNotNull($result);
        self::assertTrue($result['correct']);
        self::assertSame($order, array_column($question->beforeAnswer($order)['choices'], 'id'));
        self::assertSame($order, array_column($result['choices'], 'id'));
    }

    public function testInconsistentSavedDisplayOrderIsRejected(): void
    {
        $this->expectException(LogicException::class);
        $this->question('SINGLE', 1, choiceCount: 2)->beforeAnswer([11, 11]);
    }

    public function testProjectionAndSavedAnswerBoundary(): void
    {
        $question = $this->question('SINGLE');
        $order = $question->newOrder(false);
        self::assertSame('{}', json_encode($question, JSON_THROW_ON_ERROR));
        $json = json_encode($question->beforeAnswer($order), JSON_THROW_ON_ERROR);
        foreach (['is_correct', 'explanation', 'INTERNAL_EXPLANATION', 'CHOICE_RATIONALE'] as $secret) {
            self::assertStringNotContainsString($secret, $json);
        }
        self::assertNull($question->afterAnswer(static fn(): ?array => null, $order));
        $answer = $question->grade([12], 'NORMAL');
        foreach (['exam_id', 'inclusion_id', 'version_id'] as $key) {
            $unrelated = [$key => 999] + $answer;
            self::assertNull($question->afterAnswer(static fn(): array => $unrelated, $order));
        }
        $result = $question->afterAnswer(static fn(): array => $answer, $order, verifiedDate: '2026-12-01');
        self::assertNotNull($result);
        self::assertFalse($result['correct']);
        self::assertTrue($result['choices'][1]['selected']);
        self::assertTrue($result['choices'][0]['is_correct']);
        self::assertSame('CHOICE_RATIONALE', $result['choices'][1]['explanation']);
        self::assertSame('2026-12-01', $result['verified_date']);
    }

    private function question(
        string $type,
        ?int $required = null,
        bool $shuffle = true,
        bool $markCorrect = true,
        int $choiceCount = 5,
    ): Question {
        $choices = [];
        foreach (range(11, 10 + $choiceCount) as $id) {
            $choices[] = [
                'id' => $id, 'body' => (string)$id, 'explanation' => 'CHOICE_RATIONALE',
                'is_correct' => $markCorrect && ($id === 11 || ($type === 'MULTIPLE' && $id === 13)),
            ];
        }

        return new Question([
            'id' => 1, 'version_id' => 2, 'version_no' => 1, 'exam_id' => 3, 'inclusion_id' => 4,
            'exam' => '架空試験', 'certification_id' => 5, 'certification' => '架空資格',
            'code' => 'demo', 'type' => $type, 'body' => '問題文', 'explanation' => 'INTERNAL_EXPLANATION',
            'difficulty' => 'BASIC', 'required' => $required, 'shuffle' => $shuffle, 'status' => 'PUBLISHED',
        ], $choices);
    }
}
