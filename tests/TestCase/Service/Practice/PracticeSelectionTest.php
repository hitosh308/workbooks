<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Practice;

use App\Service\Practice\PracticeSelection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PracticeSelectionTest extends TestCase
{
    /** @return array<string,array{list<int>,int,int}> */
    public static function capacities(): array
    {
        return [
            'skip incompatible larger first group' => [[4, 3, 2], 5, 5],
            'using singles does not prevent an exact fit' => [[1, 5, 3, 5], 10, 10],
            'maximize an unavoidable shortage' => [[4, 4, 4, 4, 3, 3], 20, 19],
            'full-size request' => [array_fill(0, 13, 4), 50, 48],
            'single-question candidates' => [array_fill(0, 6, 1), 5, 5],
            'no eligible unit' => [[], 5, 0],
        ];
    }

    /** @param list<int> $sizes Group sizes, with 1 denoting an independent question. */
    #[DataProvider('capacities')]
    public function testFullGroupsInBothOrders(array $sizes, int $limit, int $expected): void
    {
        $rows = $byGroup = [];
        foreach ($sizes as $index => $size) {
            $group = $index + 1;
            foreach (array_reverse(range(1, $size)) as $position) {
                $id = count($rows) + 1;
                $row = ['question' => $id, 'inclusion' => $id, 'version' => $id];
                if ($size > 1) {
                    $row += ['group_id' => $group, 'group_size' => $size, 'group_position' => $position];
                }
                $rows[] = $row;
                $byGroup[$group][$position] = $id;
            }
        }

        foreach ([false, true] as $random) {
            $chosen = PracticeSelection::select($rows, $limit, $random);
            self::assertCount($expected, $chosen);
            self::assertCount($expected, array_unique(array_column($chosen, 'question')));
            foreach ($chosen as $index => $row) {
                if (($row['group_position'] ?? null) !== 1) {
                    continue;
                }
                $members = $byGroup[$row['group_id']];
                ksort($members);
                self::assertSame(array_values($members), array_column(
                    array_slice($chosen, $index, $row['group_size']),
                    'question',
                ));
            }
        }
    }

    public function testIncompleteGroupIsExcludedAndRegisteredOrderIsStable(): void
    {
        $rows = [
            ['question' => 1, 'inclusion' => 1, 'version' => 1, 'group_id' => 3, 'group_size' => 2, 'group_position' => 2],
            ['question' => 2, 'inclusion' => 2, 'version' => 2],
            ['question' => 3, 'inclusion' => 3, 'version' => 3, 'group_id' => 4, 'group_size' => 2, 'group_position' => 1],
            ['question' => 4, 'inclusion' => 4, 'version' => 4],
            ['question' => 5, 'inclusion' => 5, 'version' => 5, 'group_id' => 4, 'group_size' => 2, 'group_position' => 2],
        ];

        self::assertSame([2, 3, 5, 4], array_column(PracticeSelection::select($rows, 5, false), 'question'));
    }

    public function testSelectedMembersStayTogetherInGroupOrder(): void
    {
        $rows = [
            ['question' => 1, 'group_id' => 3, 'group_size' => 5, 'group_position' => 5],
            ['question' => 2],
            ['question' => 3, 'group_id' => 4, 'group_size' => 2, 'group_position' => 2],
            ['question' => 4, 'group_id' => 3, 'group_size' => 5, 'group_position' => 2],
            ['question' => 5, 'group_id' => 4, 'group_size' => 2, 'group_position' => 1],
        ];
        foreach ($rows as &$row) {
            $row += ['inclusion' => $row['question'], 'version' => $row['question']];
        }
        unset($row);

        self::assertSame([4, 1, 2, 5, 3], array_column(PracticeSelection::orderSelected($rows), 'question'));
    }
}
