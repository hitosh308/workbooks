<?php
declare(strict_types=1);

namespace App\Service\Drive;

use Cake\Log\Log;

final class Aut017DriveCheck
{
    /**
     * Compare records after the configured Drive identity and actual bytes have been checked,
     * or use an exact version check when deciding whether to write.
     *
     * @param array<string,mixed> $expected Pinned observation.
     * @param array<string,mixed> $observed Current observation.
     */
    public static function requireMatch(
        string $stage,
        string $role,
        array $expected,
        array $observed,
        string $category = 'changed',
        bool $retryable = false,
        bool $exactVersion = false,
    ): void {
        $base = self::version($expected['version'] ?? null);
        $version = self::version($observed['version'] ?? null);
        if (
            $version !== null && DriveClient::matches($expected, $observed)
            && (!$exactVersion || $base === $version)
        ) {
            return;
        }
        $fields = [];
        if (
            $version === null || ($base === null && isset($expected['version']))
            || ($base !== null && ($exactVersion ? $base !== $version : QueuePublication::newer($base, $version)))
        ) {
            $fields[] = 'version';
        }
        foreach (['id', 'mimeType', 'size', 'sha256Checksum', 'name', 'parent', 'principal'] as $field) {
            if (array_key_exists($field, $expected) && $expected[$field] !== ($observed[$field] ?? null)) {
                $fields[] = $field;
            }
        }
        self::reject($stage, $role, $base, $version, $fields ?: ['original'], $category, $retryable);
    }

    /**
     * @param list<string> $fields Field names only.
     */
    public static function reject(
        string $stage,
        string $role,
        mixed $expectedVersion,
        mixed $observedVersion,
        array $fields,
        string $category = 'changed',
        bool $retryable = false,
    ): never {
        Log::warning('aut017_drive_changed ' . json_encode([
            'stage' => $stage, 'role' => $role, 'expected_version' => self::version($expectedVersion),
            'observed_version' => self::version($observedVersion), 'mismatches' => $fields,
        ], JSON_THROW_ON_ERROR));
        throw new DriveFailure($category, $retryable);
    }

    /** Return a printable Drive version, omitting malformed values. */
    private static function version(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,19}\z/', $value) === 1 ? $value : null;
    }
}
