<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Admin;

use App\Service\Admin\AdminDenied;
use App\Service\Admin\CatalogImportInput;
use App\Service\Admin\CatalogImportInputError;
use App\Service\Admin\PresentationImport;
use App\Service\Admin\PresentationInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class CatalogImportInputTest extends TestCase
{
    private const ROOT_FIELDS = [
        'format' => CatalogImportInput::FORMAT,
        'request_id' => 'D7050D14-580D-4542-9899-834FDE419902',
        'certification_code' => 'example-cert',
    ];

    public function testCreateExampleUsesExistingPresentationConstraints(): void
    {
        $json = self::example(CatalogImportInput::FORMAT . '.create');
        $parsed = CatalogImportInput::parse($json);
        self::assertCount(2, $parsed->exam_versions);
        self::assertSame('example-sky-observation', $parsed->certification_code);
        self::assertFalse(property_exists($parsed, 'default_exam_version_code'));

        $full = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('PRIVATE', PresentationInput::profile($full['profile'])['category']);
        $versions = array_column($full['exam_versions'], null, 'exam_version_code');
        foreach ($full['exam_profiles'] as $profile) {
            self::assertSame($profile['fee_jpy'], PresentationInput::metrics($profile)['fee_jpy']);
        }
        foreach ($full['occurrences'] as $occurrence) {
            self::assertSame(
                $occurrence['kind'],
                PresentationInput::occurrence($occurrence, $versions[$occurrence['exam_version_code']])['kind'],
            );
        }
        $book = $full['materials'][0];
        self::assertSame($book['title'], PresentationInput::material(['material_type' => $book['type']] + $book)['title']);
        self::assertSame($book['offers'][0]['affiliate_url'], PresentationInput::offer($book['offers'][0])['affiliate_url']);
    }

    public function testProductionExamplesUseV2AndDescribeDifferentPublicationStates(): void
    {
        $document = CatalogImportInput::parse(self::example(CatalogImportInput::AUT_FORMAT . '.create'));
        self::assertCount(2, $document->exam_versions);
        self::assertCount(2, $document->aut_production);
        self::assertSame([2, 3, 4, 5, 5], array_column($document->aut_production[0]->formats, 'choice_count'));
        self::assertSame('NOT_PUBLISHED', $document->aut_production[0]->official_references[0]->status);
        self::assertSame('UNVERIFIED', $document->aut_production[1]->official_references[0]->status);
        $patch = CatalogImportInput::parse(self::example(CatalogImportInput::AUT_FORMAT . '.patch'));
        self::assertFalse(property_exists($patch, 'exam_versions'));
        self::assertSame(3, $patch->aut_production[0]->formats[2]->weight);
    }

    public function testProductionRejectsInvalidFormatsAndServerOwnedFields(): void
    {
        $format = [
            'code' => 'selection', 'question_type' => 'MULTIPLE', 'choice_count' => 5,
            'correct_count' => ['min' => 2, 'max' => 4], 'required_selection_count' => null, 'weight' => 1,
        ];
        $production = ['exam_version_code' => 'V1', 'formats' => [$format]];
        $doc = ['format' => CatalogImportInput::AUT_FORMAT, 'aut_production' => [$production]];
        self::assertSame(4, CatalogImportInput::parse(self::json($doc))->aut_production[0]->formats[0]->correct_count->max);
        $invalidFormats = [
            ['correct_count' => ['min' => 4, 'max' => 2]],
            ['correct_count' => ['min' => 2, 'max' => 6]],
            ['required_selection_count' => 2],
            ['question_type' => 'SINGLE'],
        ];
        foreach ($invalidFormats as $invalid) {
            $doc['aut_production'][0]['formats'] = [$invalid + $format];
            self::reject(self::json($doc), '/aut_production/0/formats/0', 'selection');
        }
        $doc['aut_production'][0]['formats'] = [['choice_count' => 21] + $format];
        self::reject(self::json($doc), '/aut_production/0/formats/0/choice_count', 'maximum');
        $doc['aut_production'][0]['formats'] = [$format, $format];
        self::reject(self::json($doc), '/aut_production/0/formats/1', 'duplicate_identity');
        $doc['aut_production'] = [$production, $production];
        self::reject(self::json($doc), '/aut_production/1', 'duplicate_identity');
        foreach (['approved_by', 'approved', 'skill_commit', 'active_revision_id', 'enabled'] as $key) {
            $doc['aut_production'] = [$production + [$key => 1]];
            self::reject(self::json($doc), "/aut_production/0/$key", 'additionalProperties');
        }
        foreach (['body', 'choices', 'original'] as $key) {
            $doc['aut_production'] = [$production + ['official_references' => [['status' => 'PUBLISHED', $key => 'x']]]];
            self::reject(self::json($doc), "/aut_production/0/official_references/0/$key", 'additionalProperties');
        }
        self::reject(self::json(['aut_production' => []]), '/aut_production', 'additionalProperties');
    }

    public function testPatchPreservesPropertyPresenceAndTypedValues(): void
    {
        $document = CatalogImportInput::parse(self::example(CatalogImportInput::FORMAT . '.patch'));
        self::assertSame('example-2027', $document->default_exam_version_code);
        self::assertTrue(property_exists($document->certification, 'organization'));
        self::assertNull($document->certification->organization);
        self::assertFalse(property_exists($document->certification, 'name'));
        self::assertFalse($document->exam_versions[0]->test_enabled);
        self::assertFalse(property_exists($document->exam_versions[0], 'default_test_count'));
        self::assertSame(0, $document->exam_profiles[0]->fee_jpy);
        self::assertFalse(property_exists($document->exam_profiles[0], 'fee_source_url'));
        self::assertSame(0, $document->materials[0]->editions[0]->sort_order);
        self::assertFalse(property_exists($document->materials[0], 'title'));

        $document = CatalogImportInput::parse(self::json([
            'certification' => new stdClass(),
            'categories' => [],
            'materials' => [
                ['code' => 'A', 'offers' => [], 'editions' => [], 'publisher' => null],
                ['code' => 'B', 'offers' => [
                    ['provider' => 'shop', 'previous_url' => 'https://shop.example.invalid/book', 'sort_order' => 0],
                ]],
            ],
        ]));
        self::assertInstanceOf(stdClass::class, $document->certification);
        self::assertSame([], $document->categories);
        self::assertSame([], $document->materials[0]->editions);
        self::assertSame([], $document->materials[0]->offers);
        self::assertTrue(property_exists($document->materials[0], 'publisher'));
        self::assertNull($document->materials[0]->publisher);
        self::assertFalse(property_exists($document->materials[1], 'editions'));
        self::assertSame(0, $document->materials[1]->offers[0]->sort_order);
        self::assertFalse(property_exists($document->materials[1]->offers[0], 'affiliate_url'));
        self::assertSame(self::ROOT_FIELDS['request_id'], $document->request_id);
    }

    /**
     * @param array<string,mixed> $fields Overrides for the minimal document.
     */
    #[DataProvider('invalidFields')]
    public function testRejectsInvalidFields(array $fields, string $path, string $rule): void
    {
        self::reject(self::json($fields), $path, $rule);
    }

    /** @return iterable<string,array{array<string,mixed>, string, string}> */
    public static function invalidFields(): iterable
    {
        yield 'wrong format' => [['format' => PresentationImport::PRESENTATION], '/format', 'const'];
        yield 'malformed UUID' => [['request_id' => 'bad-uuid'], '/request_id', 'format'];
        yield 'numeric certification ID' => [['certification_code' => 42], '/certification_code', 'type'];
        yield 'reserved code' => [['certification_code' => 'search'], '/certification_code', 'not'];
        yield 'publication state' => [['certification' => ['status' => 'PUBLISHED']], '/certification/status', 'additionalProperties'];
        yield 'section must be a list' => [['exam_versions' => new stdClass()], '/exam_versions', 'type'];
        yield 'certification must be an object' => [['certification' => []], '/certification', 'type'];
        yield 'S050 keys' => [['questions' => []], '/questions', 'additionalProperties'];
        yield 'generation keys' => [['generation_profile' => []], '/generation_profile', 'additionalProperties'];
        yield 'path segments' => [['x/~' => 0], '/x~1~0', 'additionalProperties'];
        yield 'repeated root code field' => [
            ['certification' => ['certification_code' => 'X']], '/certification/certification_code', 'additionalProperties',
        ];
        yield 'legacy version key' => [
            ['exam_versions' => [['code' => 'X']]], '/exam_versions/0/code', 'additionalProperties',
        ];
        yield 'version ID' => [
            ['exam_domains' => [['exam_version_code' => 'V', 'code' => 'D', 'exam_version_id' => 1]]],
            '/exam_domains/0/exam_version_id', 'additionalProperties',
        ];
        yield 'required identifier' => [['sources' => [['title' => '変更']]], '/sources/0/code', 'required'];
        yield 'required text cannot be cleared' => [['categories' => [['code' => 'X', 'name' => null]]], '/categories/0/name', 'type'];
        yield 'empty text' => [['certification' => ['description' => '']], '/certification/description', 'minLength'];
        yield 'oversized text' => [
            ['knowledge_items' => [['code' => 'K', 'name' => str_repeat('知', 256)]]], '/knowledge_items/0/name', 'maxLength',
        ];
        yield 'code punctuation' => [['exam_versions' => [['exam_version_code' => 'A.B']]], '/exam_versions/0/exam_version_code', 'pattern'];
        yield 'explicit null is forbidden for default version' => [['default_exam_version_code' => null], '/default_exam_version_code', 'type'];
        yield 'test enabled is boolean' => [
            ['exam_versions' => [['exam_version_code' => 'V', 'test_enabled' => 0]]], '/exam_versions/0/test_enabled', 'type',
        ];
        yield 'test count allowed values' => [
            ['exam_versions' => [['exam_version_code' => 'V', 'default_test_count' => 0]]],
            '/exam_versions/0/default_test_count', 'enum',
        ];
        yield 'category enum' => [['profile' => ['category' => 'UNKNOWN']], '/profile/category', 'enum'];
        yield 'date validity' => [['sources' => [['code' => 'S', 'published_at' => '2026-02-30']]], '/sources/0/published_at', 'format'];
        yield 'JST timestamp' => [
            ['occurrences' => [['exam_version_code' => 'V', 'code' => 'O', 'exam_starts' => ['at' => '2026-12-01T10:00:00Z']]]],
            '/occurrences/0/exam_starts/at', 'pattern',
        ];
        yield 'future checked date' => [['profile' => ['category_checked_on' => '9999-12-31']], '/profile/category_checked_on', 'checked_on'];
        yield 'HTTPS URL' => [['sources' => [['code' => 'S', 'url' => 'http://example.invalid']]], '/sources/0/url', 'pattern'];
        yield 'URL credentials' => [
            ['certification' => ['official_url' => 'https://user:pass@example.invalid/']], '/certification/official_url', 'url',
        ];
        yield 'evidence identity complete' => [
            ['exam_versions' => [['exam_version_code' => 'V', 'sources' => [['code' => 'S', 'purpose' => 'SYLLABUS']]]]],
            '/exam_versions/0/sources/0/reference_location', 'required',
        ];
        yield 'offer needs an identity' => [
            ['materials' => [['code' => 'M', 'offers' => [['provider' => 'shop', 'sort_order' => 1]]]]],
            '/materials/0/offers/0/previous_url', 'required',
        ];
        yield 'offer selector cannot be cleared' => [
            ['materials' => [['code' => 'M', 'offers' => [[
                'provider' => 'shop', 'previous_url' => null, 'affiliate_url' => 'https://shop.example.invalid/book',
            ]]]]],
            '/materials/0/offers/0/previous_url', 'type',
        ];
        yield 'only one offer link representation' => [
            ['materials' => [['code' => 'M', 'offers' => [[
                'provider' => 'shop', 'affiliate_url' => 'https://shop.example.invalid/book', 'affiliate_html' => '<a>book</a>',
            ]]]]],
            '/materials/0/offers/0', 'not',
        ];
        yield 'invalid affiliate HTML' => [
            ['materials' => [['code' => 'M', 'offers' => [['provider' => 'rakuten', 'affiliate_html' => '<b>book</b>']]]]],
            '/materials/0/offers/0/affiliate_html', 'offer_html',
        ];
    }

    public function testRejectsInvalidJsonAndReportsRepeatedKeyOffset(): void
    {
        self::reject('[]', '', 'type');
        self::reject('{"format": ', '', 'syntax');
        self::reject('{"name":"' . "\xff" . '"}', '', 'encoding');

        $json = '{"materials":[{"code":"M","editions":[{"exam_version_code":"V","sort_order":0,"sort_\\u006frder":1}]}]}';
        $issue = self::reject($json, '', 'duplicate_key');
        self::assertSame(strpos($json, '"sort_\\u006frder"'), $issue['byte_offset']);

        $valid = CatalogImportInput::parse(self::json([
            'certification' => ['description' => '{"code":"a","code":"b"}'],
            'categories' => [['code' => 'a'], ['code' => 'b']],
        ]));
        self::assertCount(2, $valid->categories);
    }

    public function testReportsMissingRootKeysAndBoundsDiagnostics(): void
    {
        foreach (array_keys(self::ROOT_FIELDS) as $required) {
            $fields = array_diff_key(self::ROOT_FIELDS, [$required => true]);
            self::reject(json_encode($fields, JSON_THROW_ON_ERROR), "/$required", 'required');
        }

        try {
            CatalogImportInput::parse(self::json(array_fill_keys(range(1, 30), null)));
            self::fail('Expected unknown keys to be rejected.');
        } catch (CatalogImportInputError $error) {
            self::assertCount(12, $error->issues);
            self::assertSame('/1', $error->issues[0]['path']);
        }
    }

    #[DataProvider('validPassRates')]
    public function testPassRatePreservesValidNumbers(string $token, ?string $expected): void
    {
        $document = CatalogImportInput::parse(self::passRateJson($token));
        $rate = $document->exam_profiles[0]->pass_rate_pct;
        self::assertSame(json_decode($token, flags: JSON_THROW_ON_ERROR), $rate);

        $evidence = $rate === null ? [] : [
            'pass_exam_year' => 2026,
            'pass_source_url' => 'https://exam.example.invalid/results',
            'pass_checked_on' => '2026-12-01',
        ];
        self::assertSame($expected, PresentationInput::metrics(['pass_rate_pct' => $rate] + $evidence)['pass_rate_pct']);
    }

    /** @return iterable<string,array{string, ?string}> */
    public static function validPassRates(): iterable
    {
        yield 'integer zero' => ['0', '0.00'];
        yield 'one hundredth' => ['0.01', '0.01'];
        yield '29 hundredths' => ['0.29', '0.29'];
        yield '12.34 percent' => ['12.34', '12.34'];
        yield 'create example' => ['67.25', '67.25'];
        yield 'just below 100' => ['99.99', '99.99'];
        yield 'upper limit' => ['100', '100.00'];
        yield 'explicit null' => ['null', null];
        yield 'trailing zeroes' => ['67.2500', '67.25'];
        yield 'positive exponent' => ['6.725E+1', '67.25'];
        yield 'negative exponent' => ['29e-2', '0.29'];
    }

    #[DataProvider('invalidPassRates')]
    public function testPassRateRejectsInvalidNumbers(string $token, string $rule): void
    {
        self::reject(self::passRateJson($token), '/exam_profiles/0/pass_rate_pct', $rule);
    }

    /** @return iterable<string,array{string,string}> */
    public static function invalidPassRates(): iterable
    {
        yield 'below zero' => ['-0.01', 'minimum'];
        yield 'above 100' => ['100.01', 'maximum'];
        yield '67.251 percent' => ['67.251', 'pass_rate_precision'];
        yield '1.023 percent' => ['1.023', 'pass_rate_precision'];
        yield 'invalid string' => ['"不正"', 'type'];
        yield 'numeric string' => ['"67.25"', 'type'];
        yield 'precision hidden by float rounding' => ['67.25000000000000001', 'pass_rate_precision'];
        yield 'upper bound hidden by float rounding' => ['100.00000000000000001', 'pass_rate_precision'];
        yield 'underflow to zero' => ['1e-400', 'pass_rate_precision'];
    }

    public function testPassRateErrorPointsToTheCorrectProfile(): void
    {
        $json = self::json([
            'certification' => ['description' => '"pass_rate_pct": 1.023'],
            'exam_profiles' => [
                ['exam_version_code' => 'V1', 'fee_jpy' => 0],
                ['exam_version_code' => 'V2', 'pass_rate_pct' => null],
                ['exam_version_code' => 'V3', 'pass_rate_pct' => 67.251],
            ],
        ]);
        $json = str_replace('"pass_rate_pct":67.251', '"pass_rate_\\u0070ct": 67.251', $json);
        self::reject($json, '/exam_profiles/2/pass_rate_pct', 'pass_rate_precision');
    }

    /** Build JSON with the supplied number token so float conversion cannot alter the test input. */
    private static function passRateJson(string $token): string
    {
        $json = self::json(['exam_profiles' => [['exam_version_code' => 'V', 'pass_rate_pct' => null]]]);

        return str_replace('"pass_rate_pct":null', '"pass_rate_pct":' . $token, $json);
    }

    public function testRejectsRepeatedIdentitiesWithinTheirScope(): void
    {
        $ref = ['code' => 'S', 'purpose' => 'SYLLABUS', 'reference_location' => '第1章'];
        $offer = ['provider' => 'shop', 'affiliate_url' => 'https://shop.example.invalid/book'];
        foreach (
            [
            ['categories' => [['code' => 'C'], ['code' => 'C', 'name' => '別名']]],
            ['exam_versions' => [['exam_version_code' => 'V'], ['exam_version_code' => 'V', 'test_enabled' => true]]],
            ['knowledge_items' => [['code' => 'K'], ['code' => 'K', 'name' => '別名']]],
            ['sources' => [['code' => 'S'], ['code' => 'S', 'title' => '別名']]],
            ['exam_domains' => [
                ['exam_version_code' => 'V', 'code' => 'D'], ['exam_version_code' => 'V', 'code' => 'D', 'sort_order' => 1],
            ]],
            ['exam_profiles' => [
                ['exam_version_code' => 'V', 'fee_jpy' => 0], ['exam_version_code' => 'V', 'difficulty_level' => 1],
            ]],
            ['occurrences' => [
                ['exam_version_code' => 'V', 'code' => 'O'], ['exam_version_code' => 'V', 'code' => 'O', 'rolling' => 0],
            ]],
            ['materials' => [['code' => 'M'], ['code' => 'M', 'title' => '別名']]],
            ] as $fields
        ) {
            self::reject(self::json($fields), '/' . array_key_first($fields) . '/1', 'duplicate_identity');
        }
        self::reject(self::json(['certification' => ['aliases' => [' Ｔｅｓｔ ', 'test']]]), '/certification/aliases/1', 'duplicate_identity');
        self::reject(self::json(['exam_versions' => [['exam_version_code' => 'V', 'sources' => [$ref, $ref]]]]), '/exam_versions/0/sources', 'uniqueItems');
        self::reject(self::json(['exam_domains' => [['exam_version_code' => 'V', 'code' => 'D', 'knowledge' => ['K', 'K']]]]), '/exam_domains/0/knowledge', 'uniqueItems');
        self::reject(self::json(['materials' => [['code' => 'M', 'editions' => [
            ['exam_version_code' => 'V'], ['exam_version_code' => 'V', 'sort_order' => 10],
        ]]]]), '/materials/0/editions/1', 'duplicate_identity');
        self::reject(self::json(['materials' => [['code' => 'M', 'offers' => [
            $offer, ['provider' => 'shop', 'previous_url' => $offer['affiliate_url'], 'sort_order' => 1],
        ]]]]), '/materials/0/offers/1', 'duplicate_identity');
        self::reject(self::json(['materials' => [
            ['code' => 'M', 'type' => 'UDEMY', 'provider_item_key' => 'course'],
            ['code' => 'N', 'type' => 'UDEMY', 'provider_item_key' => 'course'],
        ]]), '/materials/1/provider_item_key', 'duplicate_identity');

        $parsed = CatalogImportInput::parse(self::json(['occurrences' => [
            ['exam_version_code' => 'V1', 'code' => 'O'], ['exam_version_code' => 'V2', 'code' => 'O'],
        ]]));
        self::assertCount(2, $parsed->occurrences);
    }

    public function testLimitsAcceptBoundariesAndRejectOverflow(): void
    {
        $json = self::json([]);
        $padded = str_pad($json, CatalogImportInput::MAX_BYTES);
        self::assertSame('example-cert', CatalogImportInput::parse($padded)->certification_code);
        self::reject($padded . ' ', '', 'size', 413);
        self::reject(str_repeat('[', 65) . '0' . str_repeat(']', 65), '', 'depth', 413);
        self::reject('[' . str_repeat('[],', 166667) . '[]]', '', 'structure', 413);

        $rows = array_map(static fn(int $i): array => ['code' => 'R' . $i], range(1, 501));
        $masters = ['categories' => array_slice($rows, 0, 500), 'sources' => array_slice($rows, 0, 500)];
        self::assertCount(500, CatalogImportInput::parse(self::json($masters))->sources);
        self::reject(self::json(['sources' => $rows]), '/sources', 'maxItems');
        self::reject(self::json($masters + ['certification' => new stdClass()]), '', 'total_rows', 413);

        $display = ['profile' => ['category' => null], 'materials' => array_slice($rows, 0, 99)];
        self::assertCount(99, CatalogImportInput::parse(self::json($display))->materials);
        $display['materials'][] = $rows[99];
        self::reject(self::json($display), '', 'total_rows', 413);
        self::reject(self::json(['materials' => array_slice($rows, 0, 101)]), '/materials', 'maxItems');

        $editions = array_map(static fn(int $i): array => ['exam_version_code' => 'V' . $i], range(1, 101));
        $offers = array_map(static fn(int $i): array => [
            'provider' => 'shop', 'affiliate_url' => "https://shop.example.invalid/book/$i",
        ], range(1, 21));
        $material = ['code' => 'M', 'editions' => array_slice($editions, 0, 100), 'offers' => array_slice($offers, 0, 20)];
        self::assertCount(20, CatalogImportInput::parse(self::json(['materials' => [$material]]))->materials[0]->offers);
        self::reject(self::json(['materials' => [['editions' => $editions] + $material]]), '/materials/0/editions', 'maxItems');
        self::reject(self::json(['materials' => [['offers' => $offers] + $material]]), '/materials/0/offers', 'maxItems');
    }

    public function testLegacyPresentationFormatsKeepTheirContracts(): void
    {
        foreach ([PresentationImport::PRESENTATION, PresentationImport::MATERIALS] as $format) {
            $json = self::example($format);
            self::assertSame($format, PresentationImport::parse($json)['format']);
            try {
                PresentationImport::parse(str_pad($json, PresentationImport::MAX_BYTES + 1));
                self::fail('Legacy formats must still reject inputs over 1 MiB.');
            } catch (AdminDenied $error) {
                self::assertSame(413, $error->getCode());
            }
        }
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('一括登録のJSONに重複するキーがあります。');
        PresentationImport::parse('{"profile":{"category":"PUBLIC","category":null}}');
    }

    private static function example(string $name): string
    {
        $json = file_get_contents(ROOT . "/resources/catalog/$name.example.json");
        self::assertIsString($json);

        return $json;
    }

    /** @param array<string,mixed> $fields Overrides for the minimal document. */
    private static function json(array $fields): string
    {
        return json_encode($fields + self::ROOT_FIELDS, JSON_THROW_ON_ERROR);
    }

    /** @return array{path: string, rule: string, reason: string, byte_offset?: int} */
    private static function reject(string $json, string $path, string $rule, int $status = 422): array
    {
        try {
            CatalogImportInput::parse($json);
            self::fail("Expected $rule at $path.");
        } catch (CatalogImportInputError $error) {
            self::assertSame($status, $error->getCode());
            foreach ($error->issues as $issue) {
                if ($issue['path'] === $path && $issue['rule'] === $rule) {
                    self::assertNotSame('', $issue['reason']);

                    return $issue;
                }
            }

            self::fail("Expected $rule at $path. " . json_encode($error->issues, JSON_UNESCAPED_UNICODE));
        }
    }
}
