<?php
declare(strict_types=1);

namespace App\Service\Admin;

use App\Service\Content\AutContentArchive;
use App\Service\Question\Question;
use App\Service\Question\QuestionMarkdown;
use App\Service\RakutenTextLink;
use App\Service\SearchText;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\JsonPointer;
use Opis\JsonSchema\Resolvers\SchemaResolver;
use Opis\JsonSchema\Validator;
use stdClass;

final class CatalogImportInput
{
    public const FORMAT = 'certification-catalog-1';
    public const AUT_FORMAT = 'certification-catalog-2';
    public const MAX_BYTES = 2 * 1024 * 1024;
    private const MAX_MASTER_ROWS = 1000;
    private const MAX_PRESENTATION_ROWS = 100;
    private const MAX_SCHEMA_ERRORS = 12;

    private const MASTER_ROWS = [
        'categories' => ['code'],
        'exam_versions' => ['exam_version_code'],
        'exam_domains' => ['exam_version_code', 'code'],
        'knowledge_items' => ['code'],
        'sources' => ['code'],
    ];
    private const PRESENTATION_ROWS = [
        'exam_profiles' => ['exam_version_code'],
        'occurrences' => ['exam_version_code', 'code'],
        'materials' => ['code'],
    ];

    /**
     * Validate a catalog JSON document and retain the original property presence and JSON value types.
     *
     * @throws \App\Service\Admin\CatalogImportInputError
     */
    public static function parse(string $json): stdClass
    {
        if (strlen($json) > self::MAX_BYTES) {
            self::invalid('', 'size', 'JSONは2 MiBまでです。', 413);
        }
        $passRateOffsets = [];
        try {
            $document = AutContentArchive::decode(
                $json,
                onDuplicate: static function (int $offset): never {
                    throw new CatalogImportInputError([[
                        'path' => '', 'rule' => 'duplicate_key', 'reason' => 'JSONキーが重複しています。',
                        'byte_offset' => $offset,
                    ]]);
                },
                onObjectKey: static function (string $key, int $offset) use (&$passRateOffsets): void {
                    if ($key === 'pass_rate_pct' && count($passRateOffsets) < self::MAX_PRESENTATION_ROWS) {
                        $passRateOffsets[] = $offset;
                    }
                },
            );
        } catch (AdminDenied $error) {
            match ($error->getPrevious()?->getCode()) {
                JSON_ERROR_UTF8 => self::invalid('', 'encoding', 'UTF-8のJSONを指定してください。'),
                JSON_ERROR_DEPTH => self::invalid('', 'depth', 'JSONのネストが上限を超えています。', 413),
                default => $error->getCode() === 413
                    ? self::invalid('', 'structure', 'JSON構造が上限を超えています。', 413)
                    : self::invalid('', 'syntax', 'JSONの構文を確認してください。'),
            };
        }
        if (!$document instanceof stdClass) {
            self::invalid('', 'type', 'ルートはJSONオブジェクトで指定してください。');
        }

        self::validateSchema($document);
        self::checkTotal($document, 'certification', self::MASTER_ROWS, self::MAX_MASTER_ROWS, 'マスター');
        self::checkTotal($document, 'profile', self::PRESENTATION_ROWS, self::MAX_PRESENTATION_ROWS, '表示情報');
        self::validatePassRates($document->exam_profiles ?? [], $json, $passRateOffsets);

        foreach (['certification', 'profile'] as $section) {
            if (isset($document->$section)) {
                self::validateValues($document->$section, '/' . $section, $section === 'profile');
            }
        }
        $aliases = [];
        foreach ($document->certification->aliases ?? [] as $i => $alias) {
            if (str_contains($alias, "\0")) {
                self::invalid("/certification/aliases/$i", 'text', '文字列にNULを含めることはできません。');
            }
            self::remember($aliases, SearchText::normalize($alias), "/certification/aliases/$i");
        }

        foreach (self::MASTER_ROWS + self::PRESENTATION_ROWS as $section => $identity) {
            $rows = $document->$section ?? [];
            self::checkIdentities($rows, $identity, '/' . $section);
            foreach ($rows as $i => $row) {
                $path = "/$section/$i";
                self::validateValues($row, $path, isset(self::PRESENTATION_ROWS[$section]));
                foreach ($row->sources ?? [] as $j => $reference) {
                    self::validateValues($reference, "$path/sources/$j", false);
                }
            }
        }
        self::validateMaterials($document->materials ?? []);
        self::validateProduction($document->aut_production ?? []);

        return $document;
    }

    /**
     * Validate the decimal tokens in profile order. Only exam_profiles can contain this key after schema validation.
     *
     * @param list<\stdClass> $profiles Validated exam profiles.
     * @param list<int> $offsets Value offsets, including explicit nulls.
     */
    private static function validatePassRates(array $profiles, string $json, array $offsets): void
    {
        $position = 0;
        foreach ($profiles as $index => $profile) {
            if (!property_exists($profile, 'pass_rate_pct')) {
                continue;
            }
            $offset = $offsets[$position++];
            if ($profile->pass_rate_pct !== null && !self::isPassRate($json, $offset)) {
                self::invalid("/exam_profiles/$index/pass_rate_pct", 'pass_rate_precision', '合格率は0〜100%、小数第2位までです。');
            }
        }
    }

    /** Check the exact decimal value before float rounding, including JSON exponent notation. */
    private static function isPassRate(string $json, int $offset): bool
    {
        if (!preg_match('/\G[ \t\r\n]*(-?)([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?/', $json, $parts, 0, $offset)) {
            return false;
        }
        $fraction = $parts[3] ?? '';
        $digits = ltrim($parts[2] . $fraction, '0');
        if ($digits === '') {
            return true;
        }

        // Trailing zeroes change the decimal scale without changing the value.
        $significant = rtrim($digits, '0');
        $places = strlen($fraction) - (strlen($digits) - strlen($significant));
        $exponent = (int)($parts[4] ?? 0);
        // Bound the shift before subtracting so even a huge exponent cannot overflow.
        if ($parts[1] === '-' || $exponent < $places - 2 || $exponent > $places + 2) {
            return false;
        }

        $integerDigits = strlen($significant) - ($places - $exponent);

        // With three integer digits, only 100 is allowed.
        return $integerDigits < 3 || ($integerDigits === 3 && $significant === '1');
    }

    /** Use the repository's Draft 2020-12 schemas without any network resolution. */
    private static function validateSchema(stdClass $document): void
    {
        $base = 'https://schemas.workbooks.invalid/';
        $directory = dirname(__DIR__, 3) . '/resources/';
        $format = ($document->format ?? null) === self::AUT_FORMAT ? self::AUT_FORMAT : self::FORMAT;
        $schema = 'catalog/' . $format . '.schema.json';
        $resolver = new SchemaResolver();
        $schemas = [
            'catalog/' . self::FORMAT . '.schema.json',
            'catalog/' . self::AUT_FORMAT . '.schema.json',
            'content/import.schema.json',
            'catalog/certification-presentation-1.schema.json',
            'catalog/certification-materials-1.schema.json',
        ];
        foreach ($schemas as $file) {
            $resolver->registerFile($base . $file, $directory . $file);
        }
        $validator = (new Validator())->setResolver($resolver)
            ->setMaxErrors(self::MAX_SCHEMA_ERRORS)->setStopAtFirstError(false);
        $error = $validator->validate($document, $base . $schema)->error();
        if ($error === null) {
            return;
        }

        $issues = [];
        foreach (self::schemaIssues($error, new ErrorFormatter()) as $issue) {
            $issues[] = $issue;
            if (count($issues) === self::MAX_SCHEMA_ERRORS) {
                break;
            }
        }

        throw new CatalogImportInputError($issues);
    }

    /**
     * Resolve leaf errors to instance paths, including the names of missing or unknown properties.
     *
     * @return iterable<array{path: string, rule: string, reason: string}>
     */
    private static function schemaIssues(ValidationError $error, ErrorFormatter $formatter): iterable
    {
        $children = $error->subErrors();
        if ($children) {
            foreach ($children as $child) {
                yield from self::schemaIssues($child, $formatter);
            }

            return;
        }
        $path = $error->data()->fullPath();
        $rule = $error->keyword();
        $locations = match ($rule) {
            'required' => $error->args()['missing'],
            'additionalProperties' => $error->args()['properties'],
            default => [],
        };
        if (!$locations) {
            yield [
                'path' => self::pointer($path),
                'rule' => $rule,
                'reason' => $formatter->formatErrorMessage($error),
            ];

            return;
        }
        $reason = $rule === 'required' ? '必須キーがありません。' : '未知のキーです。';
        foreach ($locations as $key) {
            yield ['path' => self::pointer([...$path, $key]), 'rule' => $rule, 'reason' => $reason];
        }
    }

    /** @param array<string,list<string>> $sections Counted root arrays. */
    private static function checkTotal(
        stdClass $document,
        string $singleton,
        array $sections,
        int $max,
        string $label,
    ): void {
        $count = (int)isset($document->$singleton);
        foreach (array_keys($sections) as $section) {
            $count += count($document->$section ?? []);
        }
        if ($count > $max) {
            self::invalid('', 'total_rows', $label . "の明細は合計{$max}件までです。", 413);
        }
    }

    /**
     * @param list<\stdClass> $rows The section's schema-validated objects.
     * @param list<string> $fields Identity fields in each object.
     */
    private static function checkIdentities(array $rows, array $fields, string $path): void
    {
        $seen = [];
        foreach ($rows as $i => $row) {
            $key = array_map(static fn(string $field): string => $row->$field, $fields);
            self::remember($seen, json_encode($key, JSON_THROW_ON_ERROR), "$path/$i");
        }
    }

    /** Check individual supplied field values independently of the existing record. */
    private static function validateValues(
        stdClass $row,
        string $path,
        bool $presentation,
        bool $timestamp = false,
    ): void {
        foreach (get_object_vars($row) as $field => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_contains($value, "\0")) {
                self::invalid("$path/$field", 'text', '文字列にNULを含めることはできません。');
            }
            if ($field === 'url' || str_ends_with($field, '_url')) {
                if (
                    !QuestionMarkdown::isAllowedLink($value)
                    || ($presentation && parse_url($value, PHP_URL_PORT) !== null)
                ) {
                    self::invalid("$path/$field", 'url', '許可されたHTTPS URLを指定してください。');
                }
            }
            if (($field === 'checked_at' && !$timestamp) || str_ends_with($field, 'checked_on')) {
                try {
                    PresentationInput::checkedOn($value);
                } catch (AdminDenied $error) {
                    self::invalid("$path/$field", 'checked_on', $error->getMessage());
                }
            }
        }
    }

    /** @param list<\stdClass> $profiles Validated production settings. */
    private static function validateProduction(array $profiles): void
    {
        self::checkIdentities($profiles, ['exam_version_code'], '/aut_production');
        foreach ($profiles as $i => $profile) {
            $path = "/aut_production/$i";
            $formats = $profile->formats ?? [];
            self::checkIdentities($formats, ['code'], "$path/formats");
            foreach ($formats as $j => $format) {
                $min = (int)$format->correct_count->min;
                $max = (int)$format->correct_count->max;
                $required = $format->required_selection_count === null ? null : (int)$format->required_selection_count;
                if (
                    $min > $max || $max > $format->choice_count
                    || !Question::validSelection($format->question_type, $min, $required)
                    || !Question::validSelection($format->question_type, $max, $required)
                ) {
                    self::invalid("$path/formats/$j", 'selection', '選択肢数・正解数の範囲・指定選択数が一致しません。');
                }
            }
            foreach ($profile->allocations ?? [] as $j => $allocation) {
                $allocationPath = "$path/allocations/$j";
                self::validateValues($allocation, $allocationPath, false);
                foreach ($allocation->evidence ?? [] as $k => $evidence) {
                    self::validateValues($evidence, "$allocationPath/evidence/$k", false);
                }
                foreach ($allocation->syllabus_ids ?? [] as $k => $id) {
                    if (str_contains($id, "\0")) {
                        self::invalid("$allocationPath/syllabus_ids/$k", 'text', '文字列にNULを含めることはできません。');
                    }
                }
            }
            foreach ($profile->official_references ?? [] as $j => $official) {
                self::validateValues($official, "$path/official_references/$j", false, timestamp: true);
            }
        }
    }

    /** @param list<\stdClass> $materials Schema-validated material rows. */
    private static function validateMaterials(array $materials): void
    {
        $providers = [];
        foreach ($materials as $i => $material) {
            $path = "/materials/$i";
            if (in_array($material->type ?? null, ['UDEMY', 'YOUTUBE'], true) && isset($material->provider_item_key)) {
                $item = $material->type . ':' . $material->provider_item_key;
                self::remember($providers, $item, "$path/provider_item_key");
            }
            $editions = $material->editions ?? [];
            self::checkIdentities($editions, ['exam_version_code'], "$path/editions");
            foreach ($editions as $j => $edition) {
                self::validateValues($edition, "$path/editions/$j", true);
            }

            $seen = [];
            foreach ($material->offers ?? [] as $j => $offer) {
                $offerPath = "$path/offers/$j";
                self::validateValues($offer, $offerPath, true);
                $provider = $offer->provider;
                $url = $offer->affiliate_url ?? null;
                if (isset($offer->affiliate_html)) {
                    $url = RakutenTextLink::href($offer->affiliate_html);
                    if ($provider !== RakutenTextLink::PROVIDER || $url === null) {
                        self::invalid("$offerPath/affiliate_html", 'offer_html', '楽天の公式テキストリンクHTMLを指定してください。');
                    }
                } elseif ($url !== null && RakutenTextLink::requiresHtml($provider, $url)) {
                    self::invalid("$offerPath/affiliate_url", 'offer_html', '楽天の販売先には公式テキストリンクHTMLが必要です。');
                }
                $previous = $offer->previous_url ?? null;
                // A replacement selects the old URL and reserves the new one within this input.
                foreach (array_unique(array_filter([$previous, $url])) as $identity) {
                    self::remember($seen, $identity, $offerPath);
                }
            }
        }
    }

    /** @param array<string,true> $seen Identities already supplied for this scope. */
    private static function remember(array &$seen, string $key, string $path): void
    {
        if (isset($seen[$key])) {
            self::invalid($path, 'duplicate_identity', '同じ登録対象が入力内に重複しています。');
        }
        $seen[$key] = true;
    }

    /** @param array<string|int> $path Instance path segments. */
    private static function pointer(array $path): string
    {
        return $path === [] ? '' : JsonPointer::pathToString($path);
    }

    /** Report one input error without including the submitted value. */
    private static function invalid(string $path, string $rule, string $reason, int $status = 422): never
    {
        throw new CatalogImportInputError([compact('path', 'rule', 'reason')], $status);
    }
}
