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
