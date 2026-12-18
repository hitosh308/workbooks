<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Poc07\AtomicFile;
use App\Service\Admin\AdminDenied;
use App\Service\Drive\DriveClient;
use App\Service\Drive\DriveFailure;
use Cake\Database\Connection;
use Psr\Http\Message\StreamInterface;
use stdClass;
use Throwable;

final class AutRegistrationResults
{
    private const FORMAT = 'aut-registration-results-1';
    public const ACTOR = 'content-drive';

    /** @return array<string,mixed>|null */
    public static function previous(Connection $db, string $digest, bool $lock = false): ?array
    {
        $row = $db->execute(
            "SELECT id,result FROM aut_registration_results WHERE zip_sha256=UNHEX(?)
             AND NOT JSON_CONTAINS_PATH(result,'one','$.aut017')
             ORDER BY id DESC LIMIT 1" . ($lock ? ' FOR UPDATE' : ''),
            [$digest],
        )->fetch('assoc');

        if (!$row) {
            return null;
        }

        return ['result_id' => (string)$row['id']] + json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string,mixed>|null The exact prior receipt, even when the same ZIP was retried. */
    public static function byId(Connection $db, string $id): ?array
    {
        $row = $db->execute('SELECT result FROM aut_registration_results WHERE id=?', [$id])->fetch('assoc');

        return $row ? ['result_id' => $id] + json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR) : null;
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
        return self::store(
            $db,
            $result,
            $reviews,
            $started,
            $package?->manifest['package_id'],
            $package?->manifest['request_id'],
            $reviews ? $package?->evidenceBytes['reviews'] : null,
            $reviews ? $package?->evidenceBytes['evidence'] : null,
        );
    }

    /**
     * @param array<string,mixed> $result
     * @param list<array<string,mixed>> $reviews
     * @return array<string,mixed>
     */
    public static function store(
        Connection $db,
        array $result,
        array $reviews,
        int $started,
        ?string $packageId,
        ?string $requestId,
        ?string $reviewBytes,
        ?string $evidenceBytes,
    ): array {
        $processed = AutContentPackage::instant($result['processed_at'])->format('Y-m-d H:i:s.u');
        $db->execute(
            'INSERT INTO aut_registration_results
                (package_id,request_id,zip_sha256,status,actor,processed_at,duration_ms,result,reviews,evidence)
                VALUES (?,?,UNHEX(?),?,?,?,?,?,?,?)',
            [
                $packageId, $requestId, $result['zip_sha256'],
                $result['status'], self::ACTOR, $processed,
                (int)((hrtime(true) - $started) / 1000000), self::encode($result),
                $reviewBytes, $evidenceBytes,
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

        return self::byId($db, $id) ?? throw new DriveFailure('database_retry', retryable: true);
    }

    /** Require the verified Drive ledger to be a subset of the current DB before registration. */
    public static function requireCompatible(Connection $db, DriveClient $drive, string $environment, int $limit): void
    {
        [, $records] = self::ledger($db, $environment, $limit);
        $drive->inspectFixed(
            'results',
            static fn(StreamInterface $current) => self::requireSubset($current, $environment, $records),
        );
    }

    /**
     * Rebuild the complete ledger in insertion order and check Drive again before updating it.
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
        [$document, $records] = self::ledger($db, $environment, $limit);
        if (!$records) {
            throw new DriveFailure('results_empty');
        }
        try {
            AtomicFile::replace($work . '/registration-results.json', $document);
        } catch (Throwable) {
            throw new DriveFailure('local_io', retryable: true);
        }

        return $drive->update(
            'results',
            localName: 'registration-results.json',
            checkCurrent: static fn(StreamInterface $current) => self::requireSubset($current, $environment, $records),
        );
    }

    /**
     * Snapshot the DB receipts and close the cursor before either Drive readback.
     *
     * @return array{string,array<int|string,string>}
     */
    private static function ledger(Connection $db, string $environment, int $limit): array
    {
        if ($db->inTransaction() || $db->getWriteDriver()->inTransaction()) {
            throw new DriveFailure('database_unconfirmed', retryable: true);
        }
        $document = self::encode(['format' => self::FORMAT, 'environment' => $environment]);
        $document = substr($document, 0, -1) . ',"results":[';
        $records = [];
        $statement = $db->execute(
            "SELECT id,result FROM aut_registration_results
             WHERE NOT JSON_CONTAINS_PATH(result,'one','$.aut017') ORDER BY id",
        );
        try {
            while ($row = $statement->fetch('assoc')) {
                $record = json_decode($row['result'], false, flags: JSON_THROW_ON_ERROR);
                if (!$record instanceof stdClass || ($record->environment ?? null) !== $environment) {
                    throw new DriveFailure('environment');
                }
                $id = (string)$row['id'];
                $record = (object)(['result_id' => $id] + get_object_vars($record));
                $document .= ($records ? ',' : '') . self::encode($record);
                $records[$id] = ImportPackage::digest($record);
                if (strlen($document) + 3 > $limit) {
                    throw new DriveFailure('results_capacity');
                }
            }
        } finally {
            $statement->closeCursor();
        }

        return [$document . "]}\n", $records];
    }

    /** @param array<int|string,string> $records DB result digests indexed by result ID. */
    private static function requireSubset(StreamInterface $current, string $environment, array $records): void
    {
        $body = (string)$current;
        if (trim($body) === '{}') {
            return;
        }
        try {
            $previous = AutContentArchive::decode($body);
        } catch (AdminDenied) {
            throw new DriveFailure('results_conflict');
        }
        if (
            !$previous instanceof stdClass || ($previous->format ?? null) !== self::FORMAT
            || count(get_object_vars($previous)) !== 3 || ($previous->environment ?? null) !== $environment
            || !is_array($previous->results ?? null)
        ) {
            throw new DriveFailure('results_conflict');
        }
        foreach ($previous->results as $record) {
            $id = $record->result_id ?? null;
            if (!is_string($id) || ($records[$id] ?? null) !== ImportPackage::digest($record)) {
                throw new DriveFailure('results_conflict');
            }
            unset($records[$id]);
        }
    }

    /** @param \stdClass|array<string, mixed> $document Single result or envelope. */
    private static function encode(array|stdClass $document): string
    {
        return json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
