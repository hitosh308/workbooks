<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use JsonException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use ZipArchive;

// Keep local filenames and archive diagnostics out of validation results.
// phpcs:disable Generic.PHP.NoSilencedErrors
/** Bounded reader for the four root members of an AUT-004 ZIP. */
final class AutContentArchive
{
    public const MAX_ZIP = ImportPackage::MAX_UPLOAD;
    private const MAX_EXPANDED = 16 * 1024 * 1024;
    private const MAX_JSON_TOKENS = 500000;
    private const LIMITS = [
        'manifest.json' => 8192,
        'content.json' => ImportPackage::MAX_JSON,
        'reviews.json' => ImportPackage::MAX_JSON,
        'evidence.json' => 12 * 1024 * 1024,
    ];

    /**
     * Open and identify the same private snapshot of the input bytes throughout validation.
     *
     * @return array{sha256: string, size: int, files: array<string,string>}
     */
    public static function read(string $path): array
    {
        if (str_contains($path, '://') || str_contains($path, "\0") || !is_file($path)) {
            throw new AdminDenied('読み取り可能なローカルZIPを指定してください。', 422);
        }
        $source = @fopen($path, 'rb');
        if ($source === false) {
            throw new AdminDenied('完成ZIPを開けません。', 422);
        }
        try {
            $stat = fstat($source);
            if (!$stat || ($stat['mode'] & 0170000) !== 0100000) {
                throw new AdminDenied('通常ファイルを指定してください。', 422);
            }
            if ($stat['size'] > self::MAX_ZIP) {
                throw new AdminDenied('完成ZIPは8 MiB以下にしてください。', 413);
            }
            $bytes = @stream_get_contents($source, self::MAX_ZIP + 1);
        } finally {
            fclose($source);
        }
        if ($bytes === false || !str_starts_with($bytes, "PK\x03\x04")) {
            throw new AdminDenied('完成ZIPの形式を確認してください。', 422);
        }
        if (strlen($bytes) > self::MAX_ZIP) {
            throw new AdminDenied('完成ZIPは8 MiB以下にしてください。', 413);
        }

        $snapshot = @tmpfile();
        if ($snapshot === false) {
            throw new AdminDenied('検証用作業ファイルを作成できません。', 500);
        }
        try {
            if (@fwrite($snapshot, $bytes) !== strlen($bytes) || !@fflush($snapshot)) {
                throw new AdminDenied('検証用作業ファイルに書き込めません。', 500);
            }
            $size = strlen($bytes);
            $digest = hash('sha256', $bytes);
            unset($bytes);
            $zip = new ZipArchive();
            $snapshotPath = stream_get_meta_data($snapshot)['uri'] ?? null;
            if (!is_string($snapshotPath)) {
                throw new AdminDenied('検証用作業ファイルを開けません。', 500);
            }
            if (@$zip->open($snapshotPath, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
                throw new AdminDenied('完成ZIPの形式を確認してください。', 422);
            }
            try {
                return ['sha256' => $digest, 'size' => $size, 'files' => self::members($zip)];
            } finally {
                $zip->close();
            }
        } finally {
            fclose($snapshot);
        }
    }

    /** @return array<string,string> */
    private static function members(ZipArchive $zip): array
    {
        if ($zip->numFiles !== count(self::LIMITS)) {
            throw new AdminDenied('完成ZIPには規定の4ファイルが必要です。', 422);
        }
        $total = 0;
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->statIndex($i);
            if (!$entry || !$zip->getExternalAttributesIndex($i, $os, $attributes)) {
                throw new AdminDenied('完成ZIPの項目を読み取れません。', 422);
            }
            $name = $entry['name'];
            if (
                !isset(self::LIMITS[$name]) || isset($entries[$name])
                || $entry['encryption_method'] !== ZipArchive::EM_NONE
                || !in_array($entry['comp_method'], [ZipArchive::CM_STORE, ZipArchive::CM_DEFLATE], true)
                || ($os === ZipArchive::OPSYS_UNIX && !in_array(($attributes >> 16) & 0170000, [0, 0100000], true))
                || ($os === ZipArchive::OPSYS_DOS && ($attributes & 0x18) !== 0)
            ) {
                throw new AdminDenied('完成ZIPのファイル名・重複・暗号化・項目形式を確認してください。', 422);
            }
            $total += $entry['size'];
            if ($entry['size'] > self::LIMITS[$name] || $total > self::MAX_EXPANDED) {
                throw new AdminDenied('完成ZIPのファイル別または展開総容量の上限を超えています。', 413);
            }
            $entries[$name] = $entry + ['index' => $i];
        }
        $files = [];
        foreach ($entries as $name => $entry) {
            $bytes = @$zip->getFromIndex($entry['index'], $entry['size'] + 1);
            if ($bytes === false || strlen($bytes) !== $entry['size'] || crc32($bytes) !== $entry['crc']) {
                throw new AdminDenied('完成ZIPの展開サイズまたはCRCが一致しません。', 422);
            }
            $files[$name] = $bytes;
        }

        return $files;
    }

    /**
     * Parse a new AUT-004 JSON document against its named contract.
     *
     * @return array<string,mixed>
     */
    public static function document(string $json, string $format): array
    {
        $value = self::decode($json);
        if (($value->format ?? null) !== $format) {
            throw new AdminDenied("$format の形式識別子が一致しません。", 422);
        }
        $schemaPath = dirname(__DIR__, 3) . '/resources/content/aut-content.schema.json';
        $schema = json_decode((string)file_get_contents($schemaPath));
        $error = (new Validator())->validate($value, $schema)->error();
        if ($error !== null) {
            $paths = array_keys((new ErrorFormatter())->format($error));
            throw new AdminDenied("$format のSchema不一致（" . mb_substr(implode(', ', $paths), 0, 256) . '）。', 422);
        }
        unset($value);

        return json_decode($json, true, 64, JSON_THROW_ON_ERROR);
    }

    /**
     * Reject ambiguous duplicate keys and excessive JSON tokens before standard decoding.
     * Strings are skipped as units so braces, commas and colons within values are ignored.
     *
     * @param (callable(int): void)|null $onDuplicate Optional diagnostic at the repeated key's byte offset.
     * @param (callable(string, int): void)|null $onObjectKey Optional observer of a key and the offset after its colon.
     */
    public static function decode(
        string $json,
        bool $associative = false,
        ?callable $onDuplicate = null,
        ?callable $onObjectKey = null,
    ): mixed {
        try {
            self::checkJsonTokens($json, $onDuplicate, $onObjectKey);

            return json_decode($json, $associative, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new AdminDenied('完成ZIPのJSONを読み取れません。', 422, $error);
        }
    }

    /**
     * Scan structural tokens and object keys before allocating the decoded document.
     *
     * @param (callable(int): void)|null $onDuplicate Optional diagnostic at the repeated key's byte offset.
     * @param (callable(string, int): void)|null $onObjectKey Optional observer of a key and the offset after its colon.
     */
    private static function checkJsonTokens(string $json, ?callable $onDuplicate, ?callable $onObjectKey): void
    {
        $objects = [];
        $tokens = 0;
        $length = strlen($json);
        $offset = 0;
        while ($offset < $length) {
            $offset += strcspn($json, '"{},[]:', $offset);
            if ($offset === $length) {
                break;
            }
            if (++$tokens > self::MAX_JSON_TOKENS || count($objects) > 64) {
                throw new AdminDenied('完成ZIPのJSON構造が上限を超えています。', 413);
            }
            $token = $json[$offset++];
            if ($token === '{') {
                $objects[] = [];
            } elseif ($token === '}') {
                array_pop($objects);
            } elseif ($token === '"') {
                $start = $offset - 1;
                while ($offset < $length) {
                    $offset += strcspn($json, '"\\', $offset);
                    if (($json[$offset++] ?? '') === '"') {
                        break;
                    }
                    $offset++;
                }
                if ($offset < $length && $objects) {
                    $next = $offset + strspn($json, " \t\r\n", $offset);
                    if (($json[$next] ?? '') === ':') {
                        $key = json_decode(substr($json, $start, $offset - $start), true, 64, JSON_THROW_ON_ERROR);
                        $current = array_key_last($objects);
                        if (isset($objects[$current][$key])) {
                            if ($onDuplicate !== null) {
                                $onDuplicate($start);
                            }
                            throw new AdminDenied('完成ZIPのJSONに重複するキーがあります。', 422);
                        }
                        $objects[$current][$key] = true;
                        if ($onObjectKey !== null) {
                            $onObjectKey($key, $next + 1);
                        }
                    }
                }
            }
        }
    }
}
