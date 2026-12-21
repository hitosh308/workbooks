<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use ZipArchive;

final class ImportPackage
{
    public const MAX_UPLOAD = 8388608;
    public const MAX_JSON = 2097152;
    public const SECTIONS = ['categories', 'certifications', 'sources', 'knowledge_items', 'exam_versions',
        'exam_domains', 'media_assets', 'questions', 'exam_questions', 'question_groups'];

    /**
     * @param array<string,mixed> $data Validated JSON.
     * @param array<string,string> $images Validated images.
     */
    private function __construct(public array $data, public array $images, public string $hash)
    {
    }

    /** Read a separate, bounded independent review document under its own schema. */
    public static function readReview(string $path): self
    {
        if (filesize($path) > self::MAX_JSON) {
            throw new AdminDenied('レビューJSONは2 MiB以下にしてください。', 413);
        }
        $json = file_get_contents($path) ?: '';
        $value = json_decode($json, false, 64);
        $schema = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/resources/content/review.schema.json'));
        $error = (new Validator())->validate($value, $schema)->error();
        if ($error !== null) {
            throw new AdminDenied('レビューSchemaに一致しません。' .
                mb_substr(implode(', ', array_keys((new ErrorFormatter())->format($error))), 0, 256), 422);
        }
        $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

        return new self($data, [], self::digest($value));
    }

    /** Read bounded entries directly without creating files from archive paths. */
    public static function read(string $path): self
    {
        if (filesize($path) > self::MAX_UPLOAD) {
            throw new AdminDenied('ファイルは8 MiB以下にしてください。', 413);
        }
        $files = [];
        if (file_get_contents($path, false, null, 0, 2) === 'PK') {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
                throw new AdminDenied('ZIP形式を確認してください。', 422);
            }
            try {
                if ($zip->numFiles > 101) {
                    throw new AdminDenied('ZIPは101ファイルまでです。', 413);
                }
                $total = 0;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entry = $zip->statIndex($i);
                    if (!$entry || !$zip->getExternalAttributesIndex($i, $os, $attributes)) {
                        throw new AdminDenied('ZIP項目を確認できません。', 422);
                    }
                    $name = $entry['name'];
                    if (
                        !preg_match('~\A(?:content\.json|images/[a-zA-Z0-9_-]{1,80}\.(?:png|jpe?g|webp))\z~', $name)
                        || isset($files[$name]) || $entry['encryption_method'] !== ZipArchive::EM_NONE
                        || ($os === ZipArchive::OPSYS_UNIX && !in_array(($attributes >> 16) & 0170000, [0, 0100000]))
                    ) {
                        throw new AdminDenied('ZIPのファイル名・形式・重複を確認してください。', 422);
                    }
                    $total += $entry['size'];
                    if (
                        $total > 16777216 || $entry['size'] > 2097152
                        || $entry['size'] > 200 * max(1, $entry['comp_size'])
                    ) {
                        throw new AdminDenied('展開容量または圧縮率が上限を超えています。', 413);
                    }
                    $bytes = $zip->getFromIndex($i, 2097153);
                    if ($bytes === false || strlen($bytes) !== $entry['size'] || crc32($bytes) !== $entry['crc']) {
                        throw new AdminDenied('ZIPの内容を読み取れません。', 422);
                    }
                    $files[$name] = $bytes;
                }
            } finally {
                $zip->close();
            }
        } else {
            return self::readJson(file_get_contents($path) ?: '');
        }

        return self::validateFiles($files, allowGroups: true);
    }

    /** Validate an ordinary S050 content.json already read from a bounded container. */
    public static function readJson(string $json): self
    {
        return self::validateFiles(['content.json' => $json], allowGroups: true);
    }

    /**
     * @param array<string,string> $files Archive member bytes.
     * @param bool $allowGroups Whether this is the manual S050 entry point.
     */
    public static function validateFiles(array $files, bool $allowGroups = false): self
    {
        $json = $files['content.json'] ?? '';
        if (strlen($json) > self::MAX_JSON) {
            throw new AdminDenied('JSONは2 MiB以下にしてください。', 413);
        }
        $value = json_decode($json, false, 64);
        if (!$allowGroups && ($value->manifest->schema_version ?? null) === '1.1') {
            throw new AdminDenied('この経路では大問を含む登録契約を使用できません。', 422);
        }
        $schemaJson = file_get_contents(dirname(__DIR__, 3) . '/resources/content/import.schema.json');
        $schema = json_decode($schemaJson ?: '', flags: JSON_THROW_ON_ERROR);
        $error = (new Validator())->validate($value, $schema)->error();
        if ($error !== null) {
            $paths = array_keys((new ErrorFormatter())->format($error));
            throw new AdminDenied('JSON Schemaに一致しません（' . mb_substr(implode(', ', $paths), 0, 256) . '）。', 422);
        }
        $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        $actual = array_keys($files);
        $expected = $data['manifest']['files'];
        sort($actual);
        sort($expected);
        if ($actual !== $expected) {
            throw new AdminDenied('manifestのファイル一覧が一致しません。', 422);
        }
        unset($files['content.json']);
        $counts = $data['manifest']['expected_counts'];
        $n = 0;
        foreach (self::SECTIONS as $section) {
            $count = count($data[$section] ?? []);
            if (($counts[$section] ?? 0) !== $count) {
                throw new AdminDenied("$section の期待件数が一致しません。", 422);
            }
            $n += $count;
        }
        $members = array_sum(array_map(
            static fn(array $group): int => count($group['members']),
            $data['question_groups'] ?? [],
        ));
        if (($counts['group_members'] ?? 0) !== $members) {
            throw new AdminDenied('小問の期待件数が一致しません。', 422);
        }
        if (!$n || $n + $members > 1000) {
            throw new AdminDenied('1パッケージは1〜1000件です。', 422);
        }
        $images = array_unique(array_column($data['media_assets'] ?? [], 'file'));
        if (array_diff($images, array_keys($files)) || array_diff(array_keys($files), $images)) {
            throw new AdminDenied('画像の一覧とメディア定義が一致しません。', 422);
        }
        foreach ($files as $name => $bytes) {
            self::checkImage($name, $bytes);
        }

        $digests = array_map(static fn($bytes) => hash('sha256', $bytes), $files);

        return new self($data, $files, self::digest([$value, $digests]));
    }

    /** Reject decoder warnings as well as unreadable or oversized images. */
    public static function checkImage(string $name, string $bytes): void
    {
        $type = match (pathinfo($name, PATHINFO_EXTENSION)) {
            'png' => IMAGETYPE_PNG,
            'jpg', 'jpeg' => IMAGETYPE_JPEG,
            'webp' => IMAGETYPE_WEBP,
            default => 0,
        };
        $invalid = new AdminDenied('画像の実形式・寸法・デコード結果を確認してください。', 422);
        set_error_handler(static fn() => throw $invalid, E_WARNING | E_NOTICE);
        try {
            $info = getimagesizefromstring($bytes);
            if (!$info || $info[2] !== $type || $info[0] * $info[1] > 8000000 || !imagecreatefromstring($bytes)) {
                throw $invalid;
            }
        } finally {
            restore_error_handler();
        }
    }

    /** Stable object-key order. Preserve JSON scalar types and array order. */
    public static function digest(mixed $value): string
    {
        return hash('sha256', json_encode(self::ordered($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Normalize recursively without converting JSON objects to arrays. */
    public static function ordered(mixed $value): mixed
    {
        if (is_object($value)) {
            $fields = get_object_vars($value);
            ksort($fields, SORT_STRING);

            return (object)array_map(self::ordered(...), $fields);
        }
        if (is_array($value)) {
            if (!array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            return array_map(self::ordered(...), $value);
        }

        return $value;
    }
}
