<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Content\AutContentArchive;
use App\Service\Content\AutQualityRule;
use App\Service\Content\ImportPackage;
use InvalidArgumentException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use stdClass;

final readonly class ProductionConfigInput
{
    public const LIMIT = 1048576;

    /** @param array<string,mixed> $data */
    private function __construct(public array $data, public string $sha)
    {
    }

    /** Validate syntax, duplicate keys and the repository schema before interpreting the candidate. */
    public static function parse(string $bytes): self
    {
        QueueDocument::check(strlen($bytes) <= self::LIMIT, 'config_capacity');
        $document = AutContentArchive::decode($bytes);
        $schema = file_get_contents(dirname(__DIR__, 4) . '/resources/content/aut-production-config-1.schema.json');
        QueueDocument::check(is_string($schema), 'config_schema');
        $error = (new Validator())->validate($document, $schema)->error();
        if ($error !== null) {
            $paths = array_keys((new ErrorFormatter())->format($error));
            throw new InvalidArgumentException(implode(', ', $paths));
        }
        QueueDocument::check($document instanceof stdClass, 'config_schema');
        $data = QueueDocument::decode($bytes);
        foreach ($data['allocations'] as $slot) {
            self::sheetText($slot['learning_goal']);
        }
        QueueDocument::check(
            $data['profile']['requested'] === 50 && $data['profile']['choice_count'] === 4,
            'config_schema',
        );

        return new self($data, hash('sha256', $bytes));
    }

    /** Reject formula prefixes and characters that can split a pasted row. */
    private static function sheetText(string $value): void
    {
        QueueDocument::check(
            trim($value) !== '' && preg_match('/(?:^[\s\p{Z}]*[=+@-]|[\p{Cc}\p{Cf}])/u', $value) === 0,
            'config_sheet_text',
        );
    }

    /** @return array{certification:string,exam:string} */
    public function pair(): array
    {
        return ['certification' => $this->data['certification'], 'exam' => $this->data['exam']];
    }

    /** @return array<string,mixed> */
    public function approval(string $allocationSha, string $reviewSha): array
    {
        return $this->pair() + $this->data['approval_candidate'] + [
            'enabled' => true,
            'production_input_sha256' => $allocationSha,
            'config_review_sha256' => $reviewSha,
            'rule_version' => AutQualityRule::BATCH,
            'required_checks' => AutQualityRule::REQUIRED,
            'media' => 'NONE',
            'masters' => 'EXISTING_ONLY',
            'official_mode' => $this->data['official']['mode'],
            'official_index_sha256' => $this->data['official']['sha256'],
        ];
    }

    /** @return array<string,mixed> */
    public function official(): array
    {
        $official = $this->data['official'];
        QueueDocument::check(
            is_array($official['index']) && QueueDocument::digest($official['sha256']),
            'official_review_required',
        );
        QueueDocument::check(ImportPackage::digest($official['index']) === $official['sha256'], 'official_index');

        return $official['index'];
    }
}
