<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Practice;

use App\Service\Practice\EffectiveAnswers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EffectiveAnswersTest extends TestCase
{
    /**
     * @return iterable<string,array{array<int,array<string,mixed>>,array<int,bool>,list<string>}>
     */
    public static function lineages(): iterable
    {
        $versions = [
            1 => self::version(1, null),
            2 => self::version(2, 1),
            3 => self::version(3, 2, ['change_type' => 'SCORING', 'inherits_history' => false]),
            4 => self::version(4, 3),
        ];
        yield 'mixed lineage' => [$versions, [2 => true, 3 => true, 4 => true], ['a3', 'a4']];
        yield 'unapproved edge' => [$versions, [2 => true, 3 => true], ['a4']];
        yield 'missing predecessor' => [array_diff_key($versions, [3 => true]), [4 => true], ['a4']];
        yield 'self-reference' => [[4 => self::version(4, 4)] + $versions, [4 => true], ['a4']];
        yield 'cycle through predecessor' => [
            [3 => self::version(3, 4)] + $versions,
            [3 => true, 4 => true],
            ['a4'],
        ];
        yield 'invalid version number' => [[3 => self::version(4, 2)] + $versions, [4 => true], ['a4']];
        yield 'different question' => [
            [3 => self::version(3, 2, ['question_id' => 20])] + $versions,
            [4 => true],
            ['a4'],
        ];
        yield 'unpublished predecessor' => [
            [3 => self::version(3, 2, ['status' => 'DRAFT'])] + $versions,
            [4 => true],
            ['a4'],
        ];
        yield 'old scoring revoked' => [
            [3 => self::version(3, 2, ['score_invalidated_at' => '2026-12-04'])] + $versions,
            [4 => true],
            ['a4'],
        ];
        yield 'suspended old version retains its answer' => [
            [3 => self::version(3, 2, ['status' => 'SUSPENDED'])] + $versions,
            [4 => true],
            ['a3', 'a4'],
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $versions Version rows.
     * @param array<int,bool> $approved Approval evidence.
     * @param list<string> $expected Expected answer IDs.
     */
    #[DataProvider('lineages')]
    public function testLineage(array $versions, array $approved, array $expected): void
    {
        $records = [];
        foreach (range(1, 4) as $id) {
            $records[] = $this->answer('a' . $id, $id, (string)$id);
        }
        $result = EffectiveAnswers::resolve(
            [['question' => 10, 'inclusion' => 5, 'version' => 4]],
            $records,
            $versions,
            $approved,
        );
        self::assertSame($expected, array_column($result[10], 'id'));
    }

    public function testFilteringAndUnsignedOrderPrecedeFirstAndLatestClassification(): void
    {
        $first = $this->answer('first', 1, '9223372036854775808');
        $latest = $this->answer('latest', 1, '9223372036854775809', ['correct' => false]);
        $bad = $this->answer('invalid', 1, '18446744073709551615', ['valid' => false]);
        $collision = $this->answer('collision', 1, '18446744073709551614');
        $result = EffectiveAnswers::resolve(
            [['question' => 10, 'inclusion' => 5, 'version' => 1]],
            [$latest, $first, $first, $bad, $collision, ['correct' => false] + $collision],
            [1 => self::version(1, null)],
            [],
        );
        self::assertSame([$first, $latest], $result[10]);
    }

    public function testSameSecondLegacyGuestOrderUsesStableIterationForEqualSequence(): void
    {
        $first = $this->answer('legacy-first', 1, '1');
        $second = $this->answer('legacy-second', 1, '1');
        $latest = $this->answer('guest-latest', 1, '1', ['guest_order' => 3]);
        $result = EffectiveAnswers::resolve(
            [['question' => 10, 'inclusion' => 5, 'version' => 1]],
            [$latest, $first, $second],
            [1 => self::version(1, null)],
            [],
        );
        self::assertSame([$first, $second, $latest], $result[10]);
    }

    /**
     * @param int $number Version number.
     * @param int|null $predecessor Previous version.
     * @param array<string,mixed> $overrides Fixture overrides.
     * @return array<string,mixed>
     */
    private static function version(int $number, ?int $predecessor, array $overrides = []): array
    {
        return $overrides + [
            'question_id' => 10, 'version_no' => $number, 'predecessor_version_id' => $predecessor,
            'change_type' => EffectiveAnswers::MINOR_CHANGE, 'inherits_history' => true,
            'score_invalidated_at' => null, 'status' => 'PUBLISHED',
        ];
    }

    /**
     * @param string $id Answer UUID fixture.
     * @param int $version Answer version ID.
     * @param string $sequence Accepted sequence in decimal.
     * @param array<string,mixed> $overrides Fixture overrides.
     * @return array<string,mixed>
     */
    private function answer(string $id, int $version, string $sequence, array $overrides = []): array
    {
        return $overrides + [
            'id' => $id, 'question_id' => 10, 'version_id' => $version, 'sequence' => $sequence,
            'correct' => true, 'valid' => true, 'answered_at' => '2026-12-04 00:00:00.000000',
        ];
    }
}
