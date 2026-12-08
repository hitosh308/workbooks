<?php
declare(strict_types=1);

namespace ContentToolkit;

use App\Service\Content\ImportPackage;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Exception;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use RuntimeException;
use stdClass;

/** Report an input or workflow validation failure. */
function demand(bool $ok, string $message): void
{
    if (!$ok) {
        throw new DomainException($message);
    }
}

/** Encode human-readable UTF-8 JSON artifacts. */
function encode(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
}

/** Permit local filesystem inputs only. */
function localPath(string $path): string
{
    demand($path !== '' && !str_contains($path, '://') && !str_contains($path, "\0"), 'ローカルパスが必要です');

    return $path;
}

const MIB = 1048576;
const CONFIG_LIMIT = MIB;
const SOURCE_LIMIT = 8 * MIB;
const EVIDENCE_LIMIT = 2 * MIB;
const ASSESSMENT_LIMIT = 4 * MIB;
const EXPORT_LIMIT = 32 * MIB;
const STATE_LIMIT = 16 * MIB;

/** Resolve an ordinary local path without traversing symbolic links. */
function safePath(string $path): string
{
    $path = localPath($path);
    if (!str_starts_with($path, '/')) {
        $path = getcwd() . '/' . $path;
    }
    $resolved = '';
    foreach (explode('/', $path) as $part) {
        if ($resolved !== '' && file_exists($resolved)) {
            demand(is_dir($resolved), "祖先がディレクトリではありません $resolved");
        }
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            $resolved = rtrim(dirname($resolved ?: '/'), '/');
            continue;
        }
        $resolved .= '/' . $part;
        demand(!is_link($resolved), "シンボリックリンクは使用できません $resolved");
    }

    return $resolved ?: '/';
}

/** Inspect a managed path before opening it, including dangling links. */
function exists(string $path): bool
{
    return file_exists(safePath($path));
}

/** Bound the read even if the file changes size after opening. */
function bytes(string $path, int $limit = EVIDENCE_LIMIT): string
{
    $path = safePath($path);
    if (!is_file($path)) {
        throw new RuntimeException("通常ファイルを読み込めません $path");
    }
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException("読込失敗 $path");
    }
    try {
        $stat = fstat($handle);
        if ($stat === false) {
            throw new RuntimeException("ファイル情報を読み込めません $path");
        }
        demand(($stat['mode'] & 0170000) === 0100000, "通常ファイルが必要です $path");
        demand($stat['size'] <= $limit, "入力ファイルの容量上限を超えています ($limit bytes) $path");
        $data = stream_get_contents($handle, $limit + 1);
        if ($data === false) {
            throw new RuntimeException("読込失敗 $path");
        }
        demand(strlen($data) <= $limit, "入力ファイルの容量上限を超えています ($limit bytes) $path");

        return $data;
    } finally {
        fclose($handle);
    }
}

/** @return array<string, mixed> */
function document(string $path, int $limit = EVIDENCE_LIMIT): array
{
    $json = bytes($path, $limit);
    demand(json_decode($json, false, 64, JSON_THROW_ON_ERROR) instanceof stdClass, "$path はJSONオブジェクトが必要です");

    return json_decode($json, true, 64, JSON_THROW_ON_ERROR);
}

/**
 * @return array<string, mixed>
 */
function schema(string $raw, string $name): array
{
    $definition = json_decode(bytes(__DIR__ . "/$name.schema.json"), false, 64, JSON_THROW_ON_ERROR);
    $registration = json_decode(
        bytes(ROOT . '/resources/content/import.schema.json'),
        false,
        64,
        JSON_THROW_ON_ERROR,
    );
    $definition->{'$defs'} = $registration->{'$defs'};
    $error = (new Validator())->validate(json_decode($raw, false, 64, JSON_THROW_ON_ERROR), $definition)->error();
    if ($error !== null) {
        throw new DomainException($name . ' ' . encode((new ErrorFormatter())->format($error)));
    }

    return json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
}

/** Require a portable management code. */
function code(mixed $value): string
{
    demand(is_string($value) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/', $value) === 1, 'コード形式エラー');

    return $value;
}

/** Parse a recorded instant, retaining its original precision and offset. */
function instant(mixed $value): DateTimeImmutable
{
    $pattern = '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?(?:Z|[+-]\d\d:\d\d)$/D';
    demand(is_string($value) && preg_match($pattern, $value) === 1, 'タイムゾーン付きの実日時が必要です');
    try {
        $parsed = new DateTimeImmutable($value);
    } catch (Exception $error) {
        throw new DomainException('日時を解釈できません', previous: $error);
    }
    demand(!DateTimeImmutable::getLastErrors() && $parsed <= new DateTimeImmutable(), '不正または未来の日時');

    return $parsed;
}

/**
 * @param array<array-key, mixed> $map
 */
function uniqueKey(array &$map, string $key, mixed $value): void
{
    demand(!array_key_exists($key, $map), "識別子重複 $key");
    $map[$key] = $value;
}

/** Publish a complete immutable file on the same filesystem. */
function freeze(string $path, string $data): void
{
    if (exists($path)) {
        demand(bytes($path, strlen($data)) === $data, "確定済みファイルと異なります $path");

        return;
    }
    $tmp = tempnam(dirname($path), '.part-');
    try {
        if ($tmp === false || file_put_contents($tmp, $data) !== strlen($data) || !link($tmp, $path)) {
            throw new RuntimeException("保存失敗 $path");
        }
    } finally {
        if ($tmp !== false) {
            unlink($tmp);
        }
    }
}

/** Create a private artifact directory if needed. */
function folder(string $path): void
{
    $path = safePath($path);
    if (is_dir($path)) {
        return;
    }
    try {
        if (!mkdir($path, 0700, true)) {
            throw new RuntimeException("ディレクトリ作成失敗 $path");
        }
    } catch (RuntimeException $error) {
        // A concurrent first build can create the store before either process takes its lock.
        if (!is_dir($path)) {
            throw $error;
        }
    }
}

/**
 * @param array<string, mixed> $package
 */
function verifyPackage(array $package): ImportPackage
{
    $tmp = tempnam(sys_get_temp_dir(), 'cnt104-');
    try {
        file_put_contents($tmp, encode($package));

        return ImportPackage::read($tmp);
    } finally {
        unlink($tmp);
    }
}

/**
 * List immediate children by name, without treating the directory as a pattern.
 *
 * @return list<string>
 */
function entries(string $dir, string $pattern): array
{
    if (!exists($dir)) {
        return [];
    }
    demand(is_dir($dir), "証跡ディレクトリが不正です $dir");
    $names = scandir($dir);
    if ($names === false) {
        throw new RuntimeException("ディレクトリを読み取れません $dir");
    }
    $paths = [];
    foreach ($names as $name) {
        if (preg_match($pattern, $name)) {
            $paths[] = safePath("$dir/$name");
        }
    }

    return $paths;
}

/** @param array<string, mixed> $record */
function writeRecord(string $dir, string $name, array $record, int $limit = EVIDENCE_LIMIT): void
{
    $json = encode($record);
    demand(strlen($json) <= $limit, "確定記録の容量上限を超えています $name");
    freeze("$dir/$name.json", $json);
    freeze("$dir/$name.sha256", ImportPackage::digest($record) . PHP_EOL);
}

/** @return array<string, mixed> */
function readRecord(string $dir, string $name, int $limit = EVIDENCE_LIMIT): array
{
    demand(
        exists("$dir/$name.json") && exists("$dir/$name.sha256"),
        "確定記録またはダイジェストが欠損しています $dir/$name",
    );
    $record = document("$dir/$name.json", $limit);
    demand(
        hash_equals(ImportPackage::digest($record) . PHP_EOL, bytes("$dir/$name.sha256", 65)),
        "確定記録のダイジェストが一致しません $dir/$name",
    );

    return $record;
}

/** Format a comparable UTC instant without losing fractional seconds. */
function utc(DateTimeImmutable $value): string
{
    return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
}
