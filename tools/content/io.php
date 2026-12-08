<?php
declare(strict_types=1);

namespace ContentToolkit;

use App\Service\Content\ImportPackage;
use DateTimeImmutable;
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

/** Read a local file and surface I/O errors. */
function bytes(string $path): string
{
    $data = file_get_contents(localPath($path));
    if ($data === false) {
        throw new RuntimeException("読込失敗 $path");
    }

    return $data;
}

/**
 * @return array<string, mixed>
 */
function document(string $path): array
{
    $json = bytes($path);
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
    if (file_exists($path)) {
        demand(bytes($path) === $data, "確定済みファイルと異なります $path");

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
    if (is_dir(localPath($path))) {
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
 * Return matching entries in filename order; a failed directory scan is an I/O error.
 *
 * @return list<string>
 */
function paths(string $pattern, int $flags = 0): array
{
    $entries = glob($pattern, $flags);
    if ($entries === false) {
        throw new RuntimeException("ディレクトリを読み取れません $pattern");
    }

    return $entries;
}
