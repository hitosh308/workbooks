<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Release;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WorkbooksPrivateJson;

final class PrivateConfigurationTest extends TestCase
{
    public function testStrictPrivateObject(): void
    {
        self::assertSame(
            ['APP_RELEASE_MODE' => 'guest', 'APP_ENV' => 'production', 'VALUE' => '"a":b'],
            WorkbooksPrivateJson::decode('{"APP_RELEASE_MODE":"guest","APP_ENV":"production","VALUE":"\\"a\\":b"}'),
        );
    }

    #[DataProvider('invalidRecords')]
    public function testRejectsAmbiguousOrTypedPrivateRecords(string $record): void
    {
        $this->expectException(RuntimeException::class);
        WorkbooksPrivateJson::decode($record);
    }

    /** @return iterable<string,array{string}> */
    public static function invalidRecords(): iterable
    {
        yield 'duplicate mode' => ['{"APP_RELEASE_MODE":"guest","APP_RELEASE_MODE":"member"}'];
        yield 'escaped duplicate' => ['{"APP_RELEASE_MODE":"guest","APP_RELEASE_MOD\\u0045":"member"}'];
        yield 'duplicate unrelated setting' => ['{"APP_ENV":"production","DEBUG":"false","DEBUG":"true"}'];
        yield 'boolean mode' => ['{"APP_RELEASE_MODE":false}'];
        yield 'null mode' => ['{"APP_RELEASE_MODE":null}'];
        yield 'array mode' => ['{"APP_RELEASE_MODE":["guest"]}'];
        yield 'numeric mode' => ['{"APP_RELEASE_MODE":1}'];
        yield 'array document' => ['[]'];
        yield 'nul byte' => ['{"APP_RELEASE_MODE":"guest\\u0000"}'];
    }
}
