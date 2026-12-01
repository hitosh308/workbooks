<?php
declare(strict_types=1);

namespace App\Poc03;

use DateTimeImmutable;

final class Learning
{
    private const FIELDS = [
        'session' => ['state'],
        'answer' => ['session', 'question', 'version', 'correct', 'confidence', 'answered_at', 'stopped', 'void'],
        'bookmark' => ['question'],
        'test' => ['state', 'score', 'responses'],
        'setting' => ['value'],
    ];

    /**
     * Encode learning data without losing numeric types.
     *
     * @param array<array-key, mixed> $value
     */
    public static function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Read an array from the PoC database.
     *
     * @return array<array-key, mixed>
     */
    public static function decode(string $value): array
    {
        return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Reject unsupported record types, identifiers, and field values.
     *
     * @param array<string, mixed> $records
     */
    public static function validate(array $records): void
    {
        foreach ($records as $key => $row) {
            [$kind, $id] = array_pad(explode(':', (string)$key, 2), 2, '');
            $fields = self::FIELDS[$kind] ?? [];
            $uuid = preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $id);
            if (
                !$fields || !is_array($row) || array_diff($fields, array_keys($row)) ||
                array_diff(array_keys($row), $fields) ||
                ($kind === 'setting' ? !preg_match('/\A[a-z][a-z0-9_]{0,35}\z/', $id) : !$uuid)
            ) {
                throw new Rejected('invalid-record', 422);
            }
            $valid = match ($kind) {
                'session' => in_array($row['state'], ['interrupted', 'complete'], true),
                'test' => self::responses($row['responses']) && (
                    ($row['state'] === 'draft' && $row['score'] === null) ||
                    ($row['state'] === 'submitted' && is_int($row['score']) && $row['score'] >= 0)
                ),
                'bookmark' => self::positive($row['question']),
                'setting' => is_scalar($row['value']),
                'answer' => is_string($row['session']) && self::positive($row['question']) &&
                    self::positive($row['version']) && is_bool($row['correct']) && is_bool($row['stopped']) &&
                    is_bool($row['void']) && is_int($row['confidence']) && $row['confidence'] >= 1 &&
                    $row['confidence'] <= 5 && self::timestamp($row['answered_at']),
                default => false,
            };
            if (!$valid) {
                throw new Rejected('invalid-record', 422);
            }
        }
    }

    /**
     * Check that every answer has a session in the same learning collection.
     *
     * @param array<string, array<string, mixed>> $records
     */
    public static function checkReferences(array $records): void
    {
        foreach ($records as $key => $row) {
            if (str_starts_with($key, 'answer:') && !isset($records['session:' . $row['session']])) {
                throw new Rejected('missing-session', 409);
            }
        }
    }

    /**
     * Fingerprint each record independently of object field order.
     *
     * @param array<string, array<string, mixed>> $records
     * @return array<string, string>
     */
    public static function manifest(array $records): array
    {
        $manifest = [];
        foreach ($records as $key => $row) {
            ksort($row, SORT_STRING);
            $manifest[$key] = hash('sha256', self::encode($row));
        }
        ksort($manifest, SORT_STRING);

        return $manifest;
    }

    /**
     * Stamp changed and recreated entries with the revision of the current write.
     *
     * @param array<string, array<string, mixed>> $previous
     * @param array<string, int> $oldRevisions
     * @param array<string, array<string, mixed>> $records
     * @return array<string, int>
     */
    public static function rowRevisions(array $previous, array $oldRevisions, array $records, int $revision): array
    {
        $previous = self::manifest($previous);
        $revisions = [];
        foreach (self::manifest($records) as $key => $digest) {
            $revisions[$key] = ($previous[$key] ?? null) === $digest ? $oldRevisions[$key] : $revision;
        }

        return $revisions;
    }

    /**
     * Validate the list of question and selected choice pairs saved in a test.
     */
    private static function responses(mixed $responses): bool
    {
        if (!is_array($responses) || !array_is_list($responses)) {
            return false;
        }
        foreach ($responses as $response) {
            if (
                !is_array($response) || array_keys($response) !== [0, 1] ||
                !self::positive($response[0]) || !self::positive($response[1])
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Check fixture question and version numbering.
     */
    private static function positive(mixed $value): bool
    {
        return is_int($value) && $value > 0;
    }

    /**
     * Validate a UTC timestamp without changing the stored value.
     */
    private static function timestamp(mixed $value): bool
    {
        if (!is_string($value) || !preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $value)) {
            return false;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value);

        return $date !== false && $date->format('Y-m-d\TH:i:s\Z') === $value;
    }
}
