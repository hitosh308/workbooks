<?php
declare(strict_types=1);

namespace App\Poc03;

use Closure;
use PDO;
use PDOStatement;
use Throwable;

final class Transfer
{
    private string $lock;
    private Closure $clock;

    /**
     * Set the connection and optional clock and fault checkpoints for tests.
     */
    public function __construct(private PDO $db, ?Closure $clock = null, private ?Closure $checkpoint = null)
    {
        $this->lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $this->clock = $clock ?? time(...);
    }

    /**
     * Store synthetic guest data and return its server-side identifier.
     *
     * @param array<string, array<string, mixed>> $records
     */
    public function createGuest(array $records, int $expires): string
    {
        Learning::validate($records);
        Learning::checkReferences($records);
        $guest = bin2hex(random_bytes(32));
        $this->query(
            'INSERT INTO poc03_guests (id, expires_at, records, row_revisions) VALUES (?, ?, ?, ?)',
            [$guest, $expires, Learning::encode($records), Learning::encode(array_fill_keys(array_keys($records), 0))],
        );

        return $guest;
    }

    /**
     * Capture a member-bound snapshot and count records before requesting consent.
     *
     * @param array{expires_at:int, revision:int, records:string, row_revisions:string}|null $sessionSource
     * @return array{id: string, digest: string, counts: array<string, int>}
     */
    public function preview(?string $member, string $guest, ?array $sessionSource = null): array
    {
        return $this->transaction(function () use ($member, $guest, $sessionSource): array {
            if ($sessionSource !== null) {
                $this->query(
                    "INSERT INTO poc03_guests (id, expires_at, records, row_revisions) VALUES (?, 0, '[]', '[]')
                     ON DUPLICATE KEY UPDATE id = id",
                    [$guest],
                );
            }
            $source = $this->source($guest, $member);
            $source = ($sessionSource ?? []) + $source;
            $this->checkExpiry($source);
            $records = Learning::decode($source['records']);
            Learning::validate($records);
            $manifest = Learning::encode($this->guestManifest($source, $records));
            $id = bin2hex(random_bytes(16));
            $digest = hash('sha256', $manifest);
            $this->query(
                'INSERT INTO poc03_transfers (id, guest_id, member_id, revision, manifest, digest)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [$id, $guest, $member, $source['revision'], $manifest, $digest],
            );
            $counts = [];
            foreach (array_keys($records) as $key) {
                $kind = explode(':', $key, 2)[0];
                $counts[$kind] = ($counts[$kind] ?? 0) + 1;
            }

            return ['id' => $id, 'digest' => $digest, 'counts' => $counts];
        });
    }

    /**
     * Apply a snapshot atomically and clean up only after commit.
     *
     * @param array{expires_at:int, revision:int, records:string, row_revisions:string}|null $sessionSource
     * @return array<string, mixed>
     */
    public function migrate(
        ?string $member,
        string $guest,
        string $id,
        string $digest,
        bool $consent,
        ?array $sessionSource = null,
        ?Closure $cleanupSession = null,
    ): array {
        if (!$consent) {
            throw new Rejected('consent-required', 422);
        }
        if (!preg_match('/\A[a-f0-9]{32}\z/', $id)) {
            throw new Rejected('invalid-transfer', 409);
        }
        if ($member === null) {
            throw new Rejected('authentication-required', 401);
        }
        $result = $this->transaction(function () use ($member, $guest, $id, $digest, $sessionSource): array {
            $source = ($sessionSource ?? []) + $this->source($guest, $member);
            $snapshot = $this->query(
                'SELECT * FROM poc03_transfers WHERE id = ?' . $this->lock,
                [$id],
            )->fetch(PDO::FETCH_ASSOC);
            if (
                !$snapshot || $snapshot['guest_id'] !== $guest || $snapshot['member_id'] !== $member ||
                !hash_equals($snapshot['digest'], $digest) ||
                !hash_equals($digest, hash('sha256', $snapshot['manifest']))
            ) {
                throw new Rejected('invalid-transfer', 409);
            }
            if ($snapshot['completed_at'] !== null) {
                return Learning::decode($snapshot['result']);
            }

            // A second preview of the same data can be recovered after cleanup or expiry.
            $previous = $this->query(
                'SELECT result FROM poc03_transfers
                 WHERE guest_id = ? AND member_id = ? AND revision = ? AND digest = ? AND completed_at IS NOT NULL',
                [$guest, $member, $snapshot['revision'], $digest],
            )->fetchColumn();
            if ($previous !== false) {
                if (!is_string($previous)) {
                    throw new Rejected('invalid-transfer', 409);
                }

                return $this->complete($id, Learning::decode($previous));
            }

            $this->checkExpiry($source);
            $incoming = Learning::decode($source['records']);
            Learning::validate($incoming);
            if (
                (int)$snapshot['revision'] !== (int)$source['revision'] ||
                Learning::encode($this->guestManifest($source, $incoming)) !== $snapshot['manifest']
            ) {
                throw new Rejected('stale-snapshot', 409);
            }

            $merged = $this->memberRecords($member);
            $existing = Learning::manifest($merged);
            $inserted = 0;
            foreach (Learning::manifest($incoming) as $key => $hash) {
                [$kind, $rowId] = explode(':', $key, 2);
                if (isset($existing[$key])) {
                    if ($kind !== 'setting' && $existing[$key] !== $hash) {
                        throw new Rejected('record-conflict', 409);
                    }
                    continue;
                }
                $this->query(
                    'INSERT INTO poc03_learning (member_id, kind, id, content) VALUES (?, ?, ?, ?)',
                    [$member, $kind, $rowId, Learning::encode($incoming[$key])],
                );
                $merged[$key] = $incoming[$key];
                $inserted++;
                $this->checkpoint?->__invoke('insert');
            }
            Learning::checkReferences($merged);
            $this->query('UPDATE poc03_guests SET member_id = ? WHERE id = ?', [$member, $guest]);

            return $this->complete($id, ['inserted' => $inserted, 'progress' => self::progress($merged)]);
        });

        $this->checkpoint?->__invoke('after-commit');
        if ($cleanupSession !== null && $sessionSource !== null) {
            $manifest = $this->query('SELECT manifest FROM poc03_transfers WHERE id = ?', [$id])->fetchColumn();
            if (!is_string($manifest)) {
                throw new Rejected('invalid-transfer', 409);
            }
            $current = Learning::decode($sessionSource['records']);
            $remaining = $this->remaining($sessionSource, $current, Learning::decode($manifest));
            if ($remaining !== $current) {
                $this->checkpoint?->__invoke('cleanup');
                $cleanupSession($remaining);
            }

            return $result;
        }
        $this->transaction(function () use ($id, $guest, $member): void {
            $source = $this->source($guest, $member);
            $snapshot = $this->query('SELECT * FROM poc03_transfers WHERE id = ?', [$id])->fetch(PDO::FETCH_ASSOC);
            if ($snapshot === false) {
                throw new Rejected('invalid-transfer', 409);
            }
            if (
                $this->query(
                    'SELECT id FROM poc03_transfers
                 WHERE guest_id = ? AND revision = ? AND digest = ? AND cleaned_at IS NOT NULL',
                    [$guest, $snapshot['revision'], $snapshot['digest']],
                )->fetchColumn()
            ) {
                return;
            }
            $manifest = Learning::decode($snapshot['manifest']);
            $current = Learning::decode($source['records']);
            Learning::validate($current);
            $remaining = $this->remaining($source, $current, $manifest);
            if (count($current) !== count($remaining)) {
                $this->saveGuest($source, $remaining);
                $this->checkpoint?->__invoke('cleanup');
            }
            $this->query('UPDATE poc03_transfers SET cleaned_at = ? WHERE id = ?', [($this->clock)(), $id]);
        });

        return $result;
    }

    /**
     * Preserve changed rows and parents required by answers outside the snapshot.
     *
     * @param array<string, mixed> $source
     * @param array<string, array<string, mixed>> $current
     * @param array<string, string> $manifest
     * @return array<string, array<string, mixed>>
     */
    private function remaining(array $source, array $current, array $manifest): array
    {
        $matching = array_intersect_assoc($this->guestManifest($source, $current), $manifest);
        $remaining = array_diff_key($current, $matching);
        // Keep any guest parent needed by an answer added after the transfer committed.
        foreach ($remaining as $key => $row) {
            if (str_starts_with($key, 'answer:')) {
                $parent = 'session:' . $row['session'];
                if (isset($current[$parent])) {
                    $remaining[$parent] = $current[$parent];
                }
            }
        }

        return $remaining;
    }

    /**
     * Apply a fixture update under the same guest lock as migration.
     *
     * @param array<string, array<string, mixed>> $records
     */
    public function replaceGuestRecords(string $guest, int $revision, array $records): void
    {
        Learning::validate($records);
        Learning::checkReferences($records);
        $this->transaction(function () use ($guest, $revision, $records): void {
            $source = $this->guest($guest);
            $this->checkExpiry($source);
            if ((int)$source['revision'] !== $revision) {
                throw new Rejected('stale-revision', 409);
            }
            $this->saveGuest($source, $records);
        });
    }

    /**
     * Read the member archive in the transaction opened by the caller, if any.
     *
     * @return array<string, array<string, mixed>>
     */
    public function memberRecords(string $member): array
    {
        $records = [];
        $rows = $this->query(
            'SELECT kind, id, content FROM poc03_learning WHERE member_id = ? ORDER BY kind, id',
            [$member],
        );
        foreach ($rows as $row) {
            $records[$row['kind'] . ':' . $row['id']] = Learning::decode($row['content']);
        }

        return $records;
    }

    /**
     * Count effective answers and project the bookmark union.
     *
     * @param array<string, array<string, mixed>> $records
     * @return array{answers: int, correct: int, bookmarks: list<int>}
     */
    private static function progress(array $records): array
    {
        $answers = $correct = 0;
        $bookmarks = [];
        foreach ($records as $key => $row) {
            if (str_starts_with($key, 'answer:') && !$row['stopped'] && !$row['void']) {
                $answers++;
                $correct += (int)$row['correct'];
            }
            if (str_starts_with($key, 'bookmark:')) {
                $bookmarks[$row['question']] = true;
            }
        }
        $questions = array_keys($bookmarks);
        sort($questions, SORT_NUMERIC);

        return ['answers' => $answers, 'correct' => $correct, 'bookmarks' => $questions];
    }

    /**
     * Lock the destination and source and verify ownership.
     *
     * @return array<string, mixed>
     */
    private function source(string $guest, ?string $member): array
    {
        if (
            $member === null || !$this->query(
                'SELECT id FROM poc03_members WHERE id = ?' . $this->lock,
                [$member],
            )->fetchColumn()
        ) {
            throw new Rejected('authentication-required', 401);
        }
        $source = $this->guest($guest);
        if ($source['member_id'] !== null && $source['member_id'] !== $member) {
            throw new Rejected('guest-already-bound', 403);
        }

        return $source;
    }

    /**
     * Lock and load the guest state.
     *
     * @return array<string, mixed>
     */
    private function guest(string $guest): array
    {
        $row = $this->query('SELECT * FROM poc03_guests WHERE id = ?' . $this->lock, [$guest])->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new Rejected('guest-not-found', 409);
        }

        return $row;
    }

    /**
     * Persist guest data and advance its revision while holding the source lock.
     *
     * @param array<string, array<string, mixed>> $records
     * @param array<string, mixed> $source
     */
    private function saveGuest(array $source, array $records): void
    {
        $revision = (int)$source['revision'] + 1;
        $rowRevisions = Learning::rowRevisions(
            Learning::decode($source['records']),
            Learning::decode($source['row_revisions']),
            $records,
            $revision,
        );
        $this->query(
            'UPDATE poc03_guests SET records = ?, row_revisions = ?, revision = ? WHERE id = ?',
            [Learning::encode($records), Learning::encode($rowRevisions), $revision, $source['id']],
        );
    }

    /**
     * An identical record recreated after the snapshot has a different revision.
     *
     * @param array<string, array<string, mixed>> $records
     * @param array<string, mixed> $source
     * @return array<string, string>
     */
    private function guestManifest(array $source, array $records): array
    {
        $revisions = Learning::decode($source['row_revisions']);
        $manifest = Learning::manifest($records);
        foreach ($manifest as $key => $hash) {
            if (!isset($revisions[$key]) || !is_int($revisions[$key])) {
                throw new Rejected('invalid-row-revision', 409);
            }
            $manifest[$key] = hash('sha256', $revisions[$key] . ':' . $hash);
        }

        return $manifest;
    }

    /**
     * Reject new work at or beyond the guest expiry.
     *
     * @param array<string, mixed> $source
     */
    private function checkExpiry(array $source): void
    {
        if (($this->clock)() >= (int)$source['expires_at']) {
            throw new Rejected('guest-expired', 409);
        }
    }

    /**
     * Record success within the same transaction as the member writes.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function complete(string $id, array $result): array
    {
        $this->query(
            'UPDATE poc03_transfers SET completed_at = ?, result = ? WHERE id = ?',
            [($this->clock)(), Learning::encode($result), $id],
        );
        $this->checkpoint?->__invoke('before-commit');

        return $result;
    }

    /**
     * Commit the operation or roll back its writes before propagating errors.
     */
    private function transaction(Closure $operation): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $operation();
            $this->db->commit();

            return $result;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    /**
     * Execute a prepared query with positional parameters.
     *
     * @param list<int|string|null> $arguments
     */
    private function query(string $sql, array $arguments): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($arguments);

        return $statement;
    }
}
