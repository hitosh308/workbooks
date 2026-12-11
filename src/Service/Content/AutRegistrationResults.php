<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Poc07\AtomicFile;
use App\Service\Admin\AdminDenied;
use App\Service\Drive\DriveClient;
use App\Service\Drive\DriveFailure;
use Cake\Database\Connection;
use Psr\Http\Message\StreamInterface;
use Throwable;

final class AutRegistrationResults
{
    private const FORMAT = 'aut-registration-results-1';
    public const ACTOR = 'content-drive';

    /** @return array<string,mixed>|null */
    public static function previous(Connection $db, string $digest, bool $lock = false): ?array
    {
        $row = $db->execute(
            'SELECT id,result FROM aut_registration_results WHERE zip_sha256=UNHEX(?)
             ORDER BY id DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : ''),
            [$digest],
        )->fetch('assoc');

        if (!$row) {
            return null;
        }

        return ['result_id' => (string)$row['id']] + json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string,mixed> $result Log-safe public summary of this attempt.
     * @param list<array<string,mixed>> $reviews Registrations with locked post-insert hashes.
     * @return array<string,mixed>
     */
    public static function save(
        Connection $db,
        array $result,
        array $reviews,
        ?AutContentPackage $package,
        int $started,
    ): array {
        $processed = AutContentPackage::instant($result['processed_at'])->format('Y-m-d H:i:s.u');
        $db->execute(
            'INSERT INTO aut_registration_results
                (package_id,request_id,zip_sha256,status,actor,processed_at,duration_ms,result,reviews,evidence)
                VALUES (?,?,UNHEX(?),?,?,?,?,?,?,?)',
            [
                $package?->manifest['package_id'], $package?->manifest['request_id'], $result['zip_sha256'],
                $result['status'], self::ACTOR, $processed,
                (int)((hrtime(true) - $started) / 1000000), self::encode($result),
                $reviews ? $package?->evidenceBytes['reviews'] : null,
                $reviews ? $package?->evidenceBytes['evidence'] : null,
            ],
        );
        $id = (string)$db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
        foreach ($reviews as $review) {
            $db->execute(
                'INSERT INTO aut_preregistration_reviews (result_id,question_version_id,exam_question_id,production_id,
                 production_revision,registered_version_hash,registered_scope_hash)
                 VALUES (?,?,?,?,?,UNHEX(?),UNHEX(?))',
                [
                    $id, $review['version_id'], $review['inclusion_id'], $review['production_id'],
                    $review['production_revision'], $review['version_hash'], $review['scope_hash'],
                ],
            );
        }

        return self::previous($db, $result['zip_sha256'], lock: true)
            ?? throw new DriveFailure('database_retry', retryable: true);
    }

    /**
     * Rebuild the complete ledger in insertion order. A restore or a conflicting writer
     * must never replace remote results that the current database cannot account for.
     *
     * @return array<string,mixed>
     */
    public static function publish(
        Connection $db,
        DriveClient $drive,
        string $work,
        string $environment,
        int $limit,
    ): array {
        if ($db->inTransaction() || $db->getWriteDriver()->inTransaction()) {
            throw new DriveFailure('database_unconfirmed', retryable: true);
        }
        $document = self::encode(['format' => self::FORMAT, 'environment' => $environment]);
        $document = substr($document, 0, -1) . ',"results":[';
        $records = [];
        $statement = $db->execute('SELECT id,result FROM aut_registration_results ORDER BY id');
        try {
            while ($row = $statement->fetch('assoc')) {
                $record = json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR);
                if (($record['environment'] ?? null) !== $environment) {
                    throw new DriveFailure('environment');
                }
                $id = (string)$row['id'];
                $record = ['result_id' => $id] + $record;
                $document .= ($records ? ',' : '') . self::encode($record);
                $records[$id] = ImportPackage::digest($record);
                if (strlen($document) + 3 > $limit) {
                    throw new DriveFailure('results_capacity');
                }
            }
        } finally {
            $statement->closeCursor();
        }
        if (!$records) {
            throw new DriveFailure('results_empty');
        }
        $path = $work . '/registration-results.json';
        try {
            AtomicFile::replace($path, $document . "]}\n");
        } catch (Throwable) {
            throw new DriveFailure('local_io', retryable: true);
        }

        return $drive->update('results', localName: 'registration-results.json', checkCurrent: static function (
            StreamInterface $current,
        ) use (
            $environment,
            $records,
): void {
            $body = (string)$current;
            if (trim($body) === '{}') {
                return;
            }
            try {
                $previous = AutContentArchive::decode($body, associative: true);
            } catch (AdminDenied) {
                throw new DriveFailure('results_conflict');
            }
            if (
                !is_array($previous) || ($previous['format'] ?? null) !== self::FORMAT
                || count($previous) !== 3 || ($previous['environment'] ?? null) !== $environment
                || !is_array($previous['results'] ?? null) || !array_is_list($previous['results'])
            ) {
                throw new DriveFailure('results_conflict');
            }
            $seen = [];
            foreach ($previous['results'] as $record) {
                $id = $record['result_id'] ?? null;
                if (
                    !is_string($id) || isset($seen[$id])
                    || ($records[$id] ?? null) !== ImportPackage::digest($record)
                ) {
                    throw new DriveFailure('results_conflict');
                }
                $seen[$id] = true;
            }
        });
    }

    /** @param array<string,mixed> $document Single result or envelope. */
    private static function encode(array $document): string
    {
        return json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
