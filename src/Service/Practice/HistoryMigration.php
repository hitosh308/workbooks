<?php
declare(strict_types=1);

namespace App\Service\Practice;

use App\Service\Account\MemberSessions;
use App\Service\Deletion\MemberAdmission;
use App\Service\Release\ReleaseMode;
use Cake\Database\Connection;
use Cake\Database\Exception\MissingConnectionException;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\GoneException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Exception\ServiceUnavailableException;
use Cake\Http\ServerRequest;
use Cake\Utility\Text;
use PDOException;
use Throwable;

final class HistoryMigration
{
    private const RETENTION = 604800;
    private const KINDS = ['sessions', 'bookmarks', 'preferences'];
    private GuestStore $guest;
    private OperationContext $operations;
    private MemberSessions $members;
    private int $member;
    private string $generation;
    private mixed $token;

    /** Resolve the authenticated destination before opening the independent guest Session. */
    public function __construct(private Connection $db, ServerRequest $request)
    {
        ReleaseMode::requireMember();
        $this->guest = new GuestStore($request);
        $this->operations = new OperationContext($db);
        $this->members = new MemberSessions($db);
        $this->token = $request->getCookie(MemberSessions::COOKIE);
        if (!MemberAdmission::required()) {
            $this->bindMember();
        }
    }

    /** Resolve again with admission after the guest source lock is acquired. */
    private function bindMember(): void
    {
        $auth = $this->members->authenticate($this->token);
        $this->member = $auth->requireMember();
        $this->generation = $auth->incarnationUuid ?? throw new ForbiddenException();
    }

    /** @return array<string,mixed> Snapshot reference and counts for S020 and API15. */
    public function preview(): array
    {
        try {
            $data = $this->guest->open(expire: false, scope: ['migration' => true]);
            $this->bindMember();
            if ($data === null) {
                throw new NotFoundException('引き継ぐゲスト履歴がありません。');
            }
            $meta = $this->guest->migrationMetadata();
            $source = $data['source_id'] ?? $meta['source_id'] ?? bin2hex(random_bytes(32));
            $expires = $data['created_at'] + self::RETENTION;
            $items = self::items($data);
            $revision = $data['snapshot_id'] ?? 'legacy';
            $digest = hash('sha256', serialize([
                $source, $this->member, $this->generation, $expires, $revision, $items,
            ]));
            $answers = 0;
            $paused = 0;
            $tests = 0;
            foreach ($data['sessions'] as $session) {
                $answers += count($session['answers']);
                $paused += (int)($session['status'] === 'PAUSED');
                $tests += (int)($session['mode'] === 'MOCK_TEST');
            }
            $counts = [
                'sessions' => count($items['sessions']), 'answers' => $answers,
                'bookmarks' => count($items['bookmarks']), 'tests' => $tests,
            ];
            $preferences = count($items['preferences']);
            $used = $this->sourceRecord($source) !== false;
            $eligible = !$used && ($preferences > 0 || array_sum($counts) > 0);
            $snapshots = $meta['snapshots'] ?? [];
            $existing = [];
            foreach ($snapshots as $candidate) {
                if ($candidate['digest'] === $digest) {
                    $existing = $candidate;
                    break;
                }
            }
            if ($eligible && !$existing) {
                // A committed source is never eligible here, so its cleanup reference cannot be evicted.
                if (count($snapshots) >= 32) {
                    $stale = array_filter(
                        $snapshots,
                        static fn(array $entry): bool => $entry['revision'] !== $revision,
                    );
                    unset($snapshots[array_key_first($stale ?: $snapshots)]);
                }
                $existing = [
                    'id' => Text::uuid(), 'source' => $source, 'member' => $this->member,
                    'generation' => $this->generation, 'revision' => $revision,
                    'items' => $items, 'digest' => $digest, 'expires' => $expires, 'counts' => $counts,
                ];
                $snapshots[$existing['id']] = $existing;
                $this->guest->saveMigration([
                    'source_id' => $source, 'snapshots' => $snapshots,
                ]);
            }

            return [
                'snapshot_id' => $existing['id'] ?? Text::uuid(),
                'expires_at' => self::timestamp($expires),
                'counts' => $counts, 'eligible' => $eligible, 'paused' => $paused, 'preferences' => $preferences,
            ];
        } finally {
            $this->guest->abort();
        }
    }

    /** @return array{operation_id:string,operation_context:string,expires_at:string} Signed S020 action. */
    public function issue(string $snapshot): array
    {
        return $this->operations->issue($this->subject(), 'history-migration', [
            $snapshot, MemberSessions::actorContext($this->token),
        ]);
    }

    /** @return array<string,mixed> Confirmed result for a new operation or an authenticated replay. */
    public function execute(string $snapshot, string $operation, mixed $context): array
    {
        try {
            $expired = false;
            try {
                $data = $this->guest->open(expire: false, scope: ['migration' => true]);
            } catch (GoneException) {
                $data = null;
                $expired = true;
            }
            $this->bindMember();
            $this->operations->authorize(
                $context,
                $operation,
                $this->subject(),
                'history-migration',
                [$snapshot, MemberSessions::actorContext($this->token)],
            );
            $hash = hash('sha256', serialize(['history-migration', $snapshot, true, $this->generation]));
            $meta = $this->guest->migrationMetadata();
            $this->db->begin();
            $auth = $this->members->authenticate($this->token, lock: true, knownMember: $this->member);
            if ($auth->requireMember() !== $this->member || $auth->incarnationUuid !== $this->generation) {
                throw new ForbiddenException();
            }
            $this->operations->checkWrite($operation, $this->generation);
            $record = $this->receipt($operation, $snapshot, $hash);
            if ($record === false) {
                if ($expired || $data === null) {
                    throw new GoneException('ゲスト履歴の期限が切れました。');
                }
                $record = $this->transfer($data, $meta, $snapshot, $operation, $hash);
            }
            try {
                $committed = $this->db->commit();
            } catch (Throwable) {
                $committed = false;
            }
            if (!$committed) {
                $this->db->getWriteDriver()->disconnect();
                // Reconnect and consult the durable receipt before touching the guest payload.
                $this->verifyReadActor();
                $record = $this->receipt($operation, $snapshot, $hash);
                if ($record === false) {
                    throw new ServiceUnavailableException('確定結果を確認できません。同じ操作を再送してください。');
                }
            }

            return $this->cleanup($record, $data, $meta);
        } catch (PDOException | MissingConnectionException $exception) {
            $cause = $exception->getPrevious();
            $driverError = $cause instanceof PDOException ? $cause : $exception;
            $number = $driverError instanceof PDOException ? ($driverError->errorInfo[1] ?? null) : null;
            if ($number === 1062) {
                throw new DuplicateConflict('同じ識別子の学習履歴がすでに存在します。');
            }
            throw new ServiceUnavailableException('移行結果を確認できません。同じ操作を再送してください。');
        } finally {
            try {
                if ($this->db->inTransaction()) {
                    try {
                        $this->db->rollback(true);
                    } catch (PDOException | MissingConnectionException) {
                        $this->db->getWriteDriver()->disconnect();
                    }
                }
            } finally {
                $this->guest->abort();
            }
        }
    }

    /** @return array<string,mixed> Current member's retained success result. */
    public function result(string $id): array
    {
        $this->bindMember();

        return $this->response($this->owned($id));
    }

    /** @return array{string,string,string} Signed operation subject. */
    private function subject(): array
    {
        return ['member', (string)$this->member, $this->generation];
    }

    /** Revalidate the current member and registration after reconnecting. */
    private function verifyReadActor(): void
    {
        $auth = $this->members->authenticate($this->token);
        if ($auth->requireMember() !== $this->member || $auth->incarnationUuid !== $this->generation) {
            throw new ForbiddenException();
        }
    }

    /** @return array<string,mixed>|false Durable successful migration for this exact receipt. */
    private function receipt(string $operation, string $snapshot, string $hash): array|false
    {
        $receipt = $this->db->execute(
            'SELECT operation_type, HEX(request_hash) AS digest, result_reference,
             expires_at > UTC_TIMESTAMP(6) AS unexpired
             FROM operation_receipts WHERE member_id = ? AND operation_uuid = ?',
            [$this->member, $operation],
        )->fetch('assoc');
        if ($receipt === false) {
            return false;
        }
        if (
            !$receipt['unexpired'] || $receipt['operation_type'] !== 'HISTORY_MIGRATION'
            || !hash_equals($hash, strtolower($receipt['digest']))
        ) {
            throw new ConflictException('操作受付とリクエストが一致しません。');
        }

        $row = $this->owned(json_decode($receipt['result_reference'], true, 8, JSON_THROW_ON_ERROR));
        if ($row['source_snapshot_uuid'] !== $snapshot) {
            throw new ConflictException('操作受付と移行結果が一致しません。');
        }

        return $row;
    }

    /** @return array<string,mixed> Valid owned success row. */
    private function owned(string $id): array
    {
        $row = $this->db->execute(
            'SELECT *, HEX(source_guest_hash) AS source_hash, HEX(snapshot_hash) AS digest
             FROM history_migrations WHERE migration_uuid = ? AND member_id = ?
             AND expires_at > UTC_TIMESTAMP(6) AND completed_at + INTERVAL 7 DAY > UTC_TIMESTAMP(6)',
            [$id, $this->member],
        )->fetch('assoc');
        if ($row === false) {
            throw new NotFoundException('移行結果が見つかりません。');
        }
        $row['metadata'] = json_decode($row['migrated_counts'], true, 16, JSON_THROW_ON_ERROR);
        if (($row['metadata']['member_incarnation_uuid'] ?? null) !== $this->generation) {
            throw new NotFoundException('移行結果が見つかりません。');
        }

        return $row;
    }

    /** @return array<string,mixed>|false Existing record, including anonymized refusal records. */
    private function sourceRecord(string $source): array|false
    {
        return $this->db->execute(
            'SELECT id FROM history_migrations WHERE source_guest_hash = UNHEX(?) LIMIT 1',
            [hash('sha256', $source)],
        )->fetch('assoc');
    }

    /**
     * @param array<string,mixed> $data Guest learning state under native lock.
     * @param array<string,mixed> $meta Guest migration metadata.
     * @return array<string,mixed>
     */
    private function transfer(array $data, array $meta, string $snapshot, string $op, string $hash): array
    {
        $fixed = $meta['snapshots'][$snapshot] ?? [];
        $source = $data['source_id'] ?? $meta['source_id'] ?? null;
        if (
            $source === null || ($fixed['id'] ?? null) !== $snapshot || $fixed['source'] !== $source
            || $fixed['member'] !== $this->member || $fixed['generation'] !== $this->generation
            || $fixed['revision'] !== ($data['snapshot_id'] ?? 'legacy') || $fixed['items'] !== self::items($data)
        ) {
            throw new ConflictException('ゲスト履歴が変更されました。最新の内容を確認してください。');
        }
        if ($this->sourceRecord($source) !== false) {
            throw new DuplicateConflict('このゲスト履歴はすでに引き継がれています。');
        }
        $completed = OperationContext::now($this->db);
        if ($completed >= $fixed['expires'] || $completed >= $data['activity_at'] + 86400) {
            throw new GoneException('ゲスト履歴の期限が切れました。');
        }
        $store = new MemberStore($this->db, $this->member, (string)$this->token, $this->operations);
        $counts = $store->importGuest($data);
        $id = Text::uuid();
        $metadata = [
            'counts' => $counts, 'member_incarnation_uuid' => $this->generation,
            'guest_absolute_expires_at' => self::timestamp($fixed['expires']), 'cleanup_pending' => true,
        ];
        $this->db->execute(
            'INSERT INTO history_migrations (migration_uuid,source_snapshot_uuid,member_id,snapshot_hash,
                source_guest_hash,migrated_counts,completed_at,expires_at,created)
             VALUES (?,?,?,UNHEX(?),UNHEX(?),?,?,?,?)',
            [$id, $snapshot, $this->member, $fixed['digest'], hash('sha256', $source),
                json_encode($metadata, JSON_THROW_ON_ERROR), self::sqlDate($completed),
                self::sqlDate(max($fixed['expires'], $completed + self::RETENTION)), self::sqlDate($completed)],
        );
        $this->db->execute(
            "INSERT INTO operation_receipts (operation_uuid,member_id,operation_type,request_hash,result_reference,
                expires_at,created,modified) VALUES (?,?,'HISTORY_MIGRATION',UNHEX(?),?,
                UTC_TIMESTAMP(6) + INTERVAL 30 DAY,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
            [$op, $this->member, $hash, json_encode($id, JSON_THROW_ON_ERROR)],
        );
        $this->operations->checkDeadline();
        if (time() >= min($fixed['expires'], $data['activity_at'] + 86400)) {
            throw new GoneException('ゲスト履歴の期限が切れました。');
        }

        return $this->owned($id);
    }

    /**
     * @param array<string,mixed> $row Confirmed success record.
     * @param array<string,mixed>|null $data Current guest state.
     * @param array<string,mixed> $meta Current guest metadata.
     * @return array<string,mixed>
     */
    private function cleanup(array $row, ?array $data, array $meta): array
    {
        if (!$row['metadata']['cleanup_pending']) {
            return $this->response($row);
        }
        try {
            $finished = time() >= strtotime($row['metadata']['guest_absolute_expires_at']);
            $source = $data['source_id'] ?? $meta['source_id'] ?? null;
            $fixed = $meta['snapshots'][$row['source_snapshot_uuid']] ?? [];
            if (
                $data !== null && $source !== null
                && hash_equals(strtolower($row['source_hash']), hash('sha256', $source))
                && ($fixed['id'] ?? null) === $row['source_snapshot_uuid']
                && hash_equals(strtolower($row['digest']), $fixed['digest'])
            ) {
                $current = self::items($data);
                foreach ($fixed['items'] as $kind => $items) {
                    foreach ($items as $id => $revision) {
                        if (($current[$kind][$id] ?? null) === $revision) {
                            unset($data[$kind][$id], $data['item_revisions'][$kind][$id]);
                        }
                    }
                }
                $this->guest->saveMigration($meta, $data);
                $finished = true;
            }
            if ($finished) {
                $this->db->execute(
                    "UPDATE history_migrations
                     SET migrated_counts = JSON_SET(migrated_counts, '$.cleanup_pending', CAST('false' AS JSON))
                     WHERE id = ? AND member_id = ?
                     AND JSON_UNQUOTE(JSON_EXTRACT(migrated_counts, '$.member_incarnation_uuid')) = ?",
                    [$row['id'], $this->member, $this->generation],
                );
                $row = $this->owned($row['migration_uuid']);
            }
        } catch (Throwable) {
            // The confirmed success remains readable while cleanup is pending.
        }

        return $this->response($row);
    }

    /**
     * @param array<string,mixed> $data Server-owned guest data.
     * @return array<string,array<int|string,string>>
     */
    private static function items(array $data): array
    {
        $items = [];
        foreach (self::KINDS as $kind) {
            $items[$kind] = [];
            foreach ($data[$kind] as $id => $value) {
                $items[$kind][$id] = hash('sha256', serialize([$value, $data['item_revisions'][$kind][$id] ?? null]));
            }
        }

        return $items;
    }

    /**
     * @param array<string,mixed> $row Confirmed success.
     * @return array<string,mixed>
     */
    private function response(array $row): array
    {
        return [
            'migration_id' => $row['migration_uuid'], 'status' => 'COMPLETED',
            'migrated_counts' => $row['metadata']['counts'],
            'completed_at' => self::timestamp((int)strtotime($row['completed_at'] . ' UTC')),
            'guest_cleanup_pending' => $row['metadata']['cleanup_pending'],
        ];
    }

    /** Format an API timestamp in UTC. */
    private static function timestamp(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $time);
    }

    /** Format a UTC MySQL timestamp. */
    private static function sqlDate(int $time): string
    {
        return gmdate('Y-m-d H:i:s', $time);
    }
}
