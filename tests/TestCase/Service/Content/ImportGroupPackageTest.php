<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Content;

use App\Service\Admin\AdminDenied;
use App\Service\Content\ImportPackage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportGroupPackageTest extends TestCase
{
    public function testManualGroupContractAndLegacyPackage(): void
    {
        $package = ImportPackage::readJson(self::package(2, 2, '1.1'));
        self::assertCount(2, $package->data['question_groups'][0]['members']);
        $legacy = (string)file_get_contents(RESOURCES . 'content' . DS . 'genai-example.json');
        self::assertSame('1.0', ImportPackage::readJson($legacy)->data['manifest']['schema_version']);
    }

    /** @return array<string,array{int,int,string}> */
    public static function invalidContracts(): array
    {
        return [
            'legacy package containing a group' => [2, 2, '1.0'],
            'too few members' => [1, 1, '1.1'],
            'too many members' => [6, 6, '1.1'],
            'declared member count mismatch' => [2, 3, '1.1'],
        ];
    }

    #[DataProvider('invalidContracts')]
    public function testRejectsInvalidGroupContract(int $members, int $declared, string $version): void
    {
        $this->expectException(AdminDenied::class);
        ImportPackage::readJson(self::package($members, $declared, $version));
    }

    public function testAutomaticRegistrationKeepsLegacyContract(): void
    {
        $this->expectException(AdminDenied::class);
        ImportPackage::validateFiles(['content.json' => self::package(2, 2, '1.1')]);
    }

    /** Build a schema fixture before the plan resolves its database references. */
    private static function package(int $members, int $declared, string $version): string
    {
        $definition = [
            'manifest' => [
                'schema_version' => $version,
                'package_id' => '72794459-1feb-42bf-bf8d-1167fe7fcd78',
                'created_by' => 'group-fixture',
                'created_at' => '2026-12-21T00:00:00Z',
                'files' => ['content.json'],
                'expected_counts' => ['question_groups' => 1, 'group_members' => $declared],
            ],
            'question_groups' => [[
                'certification' => 'fixture-cert',
                'exam' => 'fixture-exam',
                'code' => 'group-a',
                'version_no' => 1,
                'body' => '共通資料です。',
                'media' => [],
                'members' => array_map(static fn(int $position): array => [
                    'question' => 'fixture-' . $position, 'version_no' => 1, 'position' => $position,
                ], range(1, $members)),
            ]],
        ];

        return json_encode($definition, JSON_THROW_ON_ERROR);
    }
}
