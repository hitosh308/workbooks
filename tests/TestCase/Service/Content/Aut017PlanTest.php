<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Content;

use App\Service\Content\Queue\Aut017Plan;
use App\Service\Drive\DriveFailure;
use Opis\JsonSchema\Resolvers\SchemaResolver;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class Aut017PlanTest extends TestCase
{
    #[TestWith([1])]
    #[TestWith([500])]
    public function testPlanMatchesCountAndPrefersLessRepresentedKnowledge(int $count): void
    {
        $settings = [
            'formats' => [['code' => 'true-false', 'weight' => 3], ['code' => 'multi', 'weight' => 2]],
            'allocations' => [
                ['knowledge_code' => 'populated', 'weight' => 1, 'format_codes' => ['true-false']],
                ['knowledge_code' => 'empty', 'weight' => 1],
                ['knowledge_code' => 'only-multi', 'weight' => 3, 'format_codes' => ['multi']],
            ],
        ];
        $plan = Aut017Plan::generate($count, $settings, ['populated' => 5, 'empty' => 0, 'only-multi' => 10]);
        self::assertCount($count, $plan);
        self::assertSame(range(1, $count), array_column($plan, 'number'));
        self::assertSame(['number' => 1, 'format_code' => 'true-false', 'allocation' => 2], $plan[0]);
        if ($count === 500) {
            self::assertSame(['true-false' => 300, 'multi' => 200], array_count_values(array_column($plan, 'format_code')));
            self::assertCount(150, array_filter($plan, static fn(array $row): bool => $row['allocation'] === 3));
        }
    }

    #[TestWith([0])]
    #[TestWith([501])]
    public function testOutOfRangeCountsAreRejected(int $count): void
    {
        $this->expectException(DriveFailure::class);
        $this->expectExceptionMessage('aut017_limit');
        Aut017Plan::generate($count, [], []);
    }

    #[TestWith([2])]
    #[TestWith([3])]
    #[TestWith([4])]
    #[TestWith([5])]
    public function testCompleteGroupKeepsItsFormatAllocationAndOrder(int $size): void
    {
        $settings = [
            'question_groups' => ['percentage' => 100, 'sizes' => [$size]],
            'formats' => [['code' => 'single', 'weight' => 1]],
            'allocations' => [['knowledge_code' => 'one', 'weight' => 1], ['knowledge_code' => 'two', 'weight' => 1]],
        ];
        $plan = Aut017Plan::generate($size, $settings, ['one' => 9, 'two' => 0]);
        self::assertSame(range(1, $size), array_column(array_column($plan, 'group'), 'position'));
        self::assertSame(['g-1'], array_values(array_unique(array_column(array_column($plan, 'group'), 'id'))));
        self::assertSame([2], array_values(array_unique(array_column($plan, 'allocation'))));
        Aut017Plan::verifyGroups(['question_count' => $size, 'settings' => $settings, 'plan' => $plan]);
        $plan[0]['group']['position'] = 2;
        $this->expectExceptionMessage('aut017_group_plan');
        Aut017Plan::verifyGroups(['question_count' => $size, 'settings' => $settings, 'plan' => $plan]);
    }

    public function testClosestGroupShareAndReservationLimits(): void
    {
        $settings = ['formats' => [['code' => 'single']], 'question_groups' => ['percentage' => 60, 'sizes' => [2, 3]]];
        self::assertSame([3], Aut017Plan::groupSizes(5, $settings));
        self::assertSame([], Aut017Plan::groupSizes(1, $settings));
        self::assertSame('aut017_group_limit', Aut017Plan::reservationError(6, $settings));
        $settings['question_groups']['percentage'] = 100;
        $settings['question_groups']['sizes'] = [2];
        self::assertSame('aut017_group_count', Aut017Plan::reservationError(5, $settings));
        unset($settings['question_groups']);
        self::assertNull(Aut017Plan::reservationError(50, $settings));
        $settings['formats'][0]['media'] = 'PNG_REQUIRED';
        self::assertSame('aut017_media_limit', Aut017Plan::reservationError(6, $settings));
    }

    public function testExchangeSchemasAcceptExamplesAndRejectForeignFormats(): void
    {
        $uri = 'https://schemas.workbooks.invalid/';
        $resolver = new SchemaResolver();
        $formats = ['aut017-queue-1', 'aut017-day-1', 'aut017-request-1'];
        $files = array_map(static fn(string $format): string => 'content/' . $format . '.schema.json', $formats);
        foreach (
            [...$files, 'catalog/certification-catalog-2.schema.json',
            'catalog/certification-catalog-1.schema.json', 'content/import.schema.json'] as $file
        ) {
            $resolver->registerFile($uri . $file, ROOT . '/resources/' . $file);
        }
        $validator = (new Validator())->setResolver($resolver);
        foreach ($formats as $index => $format) {
            $doc = json_decode((string)file_get_contents(ROOT . '/resources/content/' . $format . '.example.json'));
            self::assertTrue($validator->validate($doc, $uri . $files[$index])->isValid());
            $doc->format = 'aut-drive-queue-3';
            self::assertFalse($validator->validate($doc, $uri . $files[$index])->isValid());
        }
    }
}
