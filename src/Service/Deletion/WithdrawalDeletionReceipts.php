<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use App\Service\Account\MemberSessions;
use Cake\Database\Connection;
use DateTimeImmutable;
use DateTimeZone;

final class WithdrawalDeletionReceipts
{
    /** @param non-empty-list<string> $keys Current key followed by at most one previous key. */
    private function __construct(
        private readonly string $environment,
        private readonly string $boundary,
        private readonly array $keys,
        private readonly ?int $generation = null,
        private readonly ?IsolatedRestoreTarget $restoreTarget = null,
    ) {
    }

    /** Use deployment-provisioned isolated configuration outside the restored database. */
    public static function isolated(Connection $db): self
    {
        $managed = MemberAdmission::current()?->receiptKeys();
        if ($managed !== null) {
            if (!MemberAdmission::isolatedDatabase($db)) {
                throw self::invalid();
            }

            return $managed->forWorker();
        }
        $environment = getenv('WITHDRAWAL_RECEIPT_ENVIRONMENT');
        $boundary = getenv('WITHDRAWAL_RECEIPT_BOUNDARY');
        $current = getenv('WITHDRAWAL_RECEIPT_KEY');
        $previous = getenv('WITHDRAWAL_RECEIPT_PREVIOUS_KEY');
        if (
            !MemberAdmission::isolatedDatabase($db) || getenv('WITHDRAWAL_ADMISSION') !== 'isolated'
            || !is_string($environment) || !preg_match('/\A[a-zA-Z0-9_-]{1,80}\z/', $environment)
            || !is_string($boundary) || !preg_match('/\A[0-9a-f]{32,128}\z/', $boundary)
            || !is_string($current) || !preg_match('/\A[0-9a-f]{64}\z/', $current)
            || ($previous !== false && (!preg_match('/\A[0-9a-f]{64}\z/', $previous) || $previous === $current))
        ) {
            throw self::invalid();
        }
        $keys = [$current];
        if ($previous !== false) {
            $keys[] = $previous;
        }

        return new self($environment, $boundary, $keys);
    }

    /**
     * Use the admitted worker configuration.
     *
     * @param array{environment:string,boundary:string,generation:int,current:string,previous:?string} $state Key ring.
     */
    public static function managedWorker(array $state): self
    {
        return new self($state['environment'], $state['boundary'], self::orderedKeys($state), $state['generation']);
    }

    /**
     * Use the new restore epoch with the authenticated current key ring and leased target.
     *
     * @param array{environment:string,boundary:string,generation:int,current:string,previous:?string} $state Key ring.
     */
    public static function forRestoreReplay(IsolatedRestoreTarget $target, array $state): self
    {
        $target->connection();

        return new self(
            $state['environment'],
            IsolatedRestoreEpoch::effective(''),
            self::orderedKeys($state),
            $state['generation'],
            $target,
        );
    }

    /**
     * Identify the necessary key generations without treating old rows as current deletion evidence.
     *
     * @param array{environment:string,boundary:string,generation:int,current:string,previous:?string} $state Key ring.
     * @return list<int>
     */
    public static function requiredGenerations(Connection $db, array $state): array
    {
        if (!MemberAdmission::isolatedDatabase($db) || !$db->inTransaction()) {
            throw self::invalid();
        }

        return self::inspectRows($db, $state, null)['keyGenerations'];
    }

    /**
     * Authenticate TB47 rows while the acquisition caller holds MySQL READ locks.
     *
     * @param array{environment:string,boundary:string,generation:int,current:string,previous:?string} $state Key ring.
     * @param array<string, \App\Service\Deletion\DeletionRecord> $records Fixed acquisition ledger records.
     * @return array{keyGenerations:list<int>,digest:string}
     */
    public static function acquisitionEvidence(Connection $db, array $state, array $records): array
    {
        if (!MemberAdmission::isolatedDatabase($db)) {
            throw self::invalid();
        }

        return self::inspectRows($db, $state, $records);
    }

    /**
     * Compare old receipts with the fixed acquisition ledger for provenance only.
     *
     * @param array{environment:string,boundary:string,generation:int,current:string,previous:?string} $state Key ring.
     * @param array<string, \App\Service\Deletion\DeletionRecord> $records Fixed acquisition ledger records.
     * @return array{keyGenerations:list<int>,digest:string}
     */
    public static function restoreEvidence(IsolatedRestoreTarget $target, array $state, array $records): array
    {
        return self::inspectRows($target->connection(), $state, $records);
    }

    /**
     * @param array{environment:string,boundary:string,generation:int,current:string,previous:?string} $state Key ring.
     * @param array<string, \App\Service\Deletion\DeletionRecord>|null $records Ledger, or null for key management.
     * @return array{keyGenerations:list<int>,digest:string}
     */
    private static function inspectRows(Connection $db, array $state, ?array $records): array
    {
        $receipts = self::managedWorker($state);
        $rows = $db->execute(
            'SELECT operation_uuid, incarnation_uuid, verified_at, verification_version, HEX(verification_mac) AS mac
            FROM withdrawal_deletion_receipts ORDER BY operation_uuid' . ($records === null ? ' FOR UPDATE' : ''),
        );
        $now = $receipts->now($db);
        $required = [];
        $digest = hash_init('sha256');
        while (($row = $rows->fetch('assoc')) !== false) {
            $verifiedAt = $row['verified_at'];
            if (
                !is_string($row['operation_uuid']) || !is_string($row['incarnation_uuid'])
                || !in_array($row['verification_version'], [1, '1'], true)
                || !MemberSessions::validDate($verifiedAt) || $verifiedAt > $now
                || !is_string($row['mac']) || !preg_match('/\A[0-9A-F]{64}\z/', $row['mac'])
            ) {
                throw self::invalid();
            }
            if ($records === null) {
                $record = new DeletionRecord($row['operation_uuid'], $row['incarnation_uuid'], 'AUTHORIZED', 1, 1);
            } else {
                $record = $records[$row['incarnation_uuid']] ?? null;
                if (
                    $record === null || $record->operation !== $row['operation_uuid']
                    || !in_array($record->state, ['AUTHORIZED', 'COMPLETED'], true)
                ) {
                    throw self::invalid();
                }
                $receipts->validateTime($db, $record, $verifiedAt);
            }
            foreach ($receipts->keys as $offset => $key) {
                if (hash_equals($receipts->mac($record, $verifiedAt, $key), strtolower($row['mac']))) {
                    $required[$state['generation'] - $offset] = true;
                    hash_update($digest, json_encode($row, JSON_THROW_ON_ERROR) . "\n");
                    continue 2;
                }
            }
            throw self::invalid();
        }

        $generations = array_keys($required);
        sort($generations);

        return ['keyGenerations' => $generations, 'digest' => hash_final($digest)];
    }

    /**
     * @param array{current:string,previous:?string} $state Key ring.
     * @return non-empty-list<string>
     */
    private static function orderedKeys(array $state): array
    {
        return $state['previous'] === null ? [$state['current']] : [$state['current'], $state['previous']];
    }

    /** A cached signer cannot outlive its permit or use a different boundary. */
    private function requireWriter(Connection $db): void
    {
        if ($this->restoreTarget !== null) {
            if (
                $db !== $this->restoreTarget->connection() || !$db->inTransaction()
                || $this->boundary !== IsolatedRestoreEpoch::effective('')
            ) {
                throw self::invalid();
            }

            return;
        }
        $managed = MemberAdmission::current()?->receiptKeys();
        if ($managed === null && $this->generation === null) {
            return;
        }
        $current = $managed?->forWorker();
        if (
            $current === null || $current->generation !== $this->generation || $current->keys !== $this->keys
            || $current->environment !== $this->environment || $current->boundary !== $this->boundary
        ) {
            throw self::invalid();
        }
    }

    /** Lock and authenticate both uniqueness axes before treating a record as evidence. */
    public function verifiedRow(Connection $db, DeletionRecord $record): ?string
    {
        $this->requireWriter($db);
        $rows = $db->execute(
            'SELECT operation_uuid, incarnation_uuid, verified_at, verification_version, HEX(verification_mac) AS mac
            FROM withdrawal_deletion_receipts WHERE operation_uuid = ? OR incarnation_uuid = ? FOR UPDATE',
            [$record->operation, $record->incarnation],
        )->fetchAll('assoc');
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];
        $verifiedAt = $row['verified_at'];
        if (
            count($rows) !== 1 || $row['operation_uuid'] !== $record->operation
            || $row['incarnation_uuid'] !== $record->incarnation
            || !in_array($row['verification_version'], [1, '1'], true) || !MemberSessions::validDate($verifiedAt)
            || !is_string($row['mac']) || !preg_match('/\A[0-9A-F]{64}\z/', $row['mac'])
        ) {
            throw self::invalid();
        }
        $this->validateTime($db, $record, $verifiedAt);
        foreach ($this->keys as $key) {
            if (hash_equals($this->mac($record, $verifiedAt, $key), strtolower($row['mac']))) {
                return $row['mac'];
            }
        }
        throw self::invalid();
    }

    /** Insert only within the deletion transaction, after the caller verifies deletion. */
    public function insert(Connection $db, DeletionRecord $record): void
    {
        $this->requireWriter($db);
        if (!$db->inTransaction() || $record->state !== 'AUTHORIZED') {
            throw self::invalid();
        }
        $now = $this->now($db);
        $this->validateTime($db, $record, $now);
        $db->execute(
            'INSERT INTO withdrawal_deletion_receipts
            (operation_uuid, incarnation_uuid, verified_at, verification_version, verification_mac)
            VALUES (?, ?, ?, 1, UNHEX(?))',
            [$record->operation, $record->incarnation, $now, $this->mac($record, $now, $this->keys[0])],
        );
    }

    /** Return the authoritative UTC microsecond clock. */
    private function now(Connection $db): string
    {
        $now = $db->execute('SELECT UTC_TIMESTAMP(6)')->fetchColumn(0);
        if (!MemberSessions::validDate($now)) {
            throw self::invalid();
        }

        return $now;
    }

    /** Reject future evidence or evidence predating the independently authorized operation. */
    private function validateTime(Connection $db, DeletionRecord $record, string $verifiedAt): void
    {
        $date = new DateTimeImmutable($verifiedAt, new DateTimeZone('UTC'));
        if (
            $record->authorizedAt === null || $date->getTimestamp() < $record->authorizedAt
            || $verifiedAt > $this->now($db)
        ) {
            throw self::invalid();
        }
    }

    /** Length-prefix the approved fields, with a dedicated domain and key. */
    private function mac(DeletionRecord $record, string $verifiedAt, string $hexKey): string
    {
        $encoded = '';
        foreach (
            [
            'withdrawal-db-verification', $this->environment, $this->boundary,
            $record->operation, $record->incarnation, $verifiedAt, '1',
            ] as $field
        ) {
            $encoded .= pack('N', strlen($field)) . $field;
        }

        return hash_hmac('sha256', $encoded, (string)hex2bin($hexKey));
    }

    /** Avoid exposing verification metadata. */
    private static function invalid(): WithdrawalTransitionRejected
    {
        return new WithdrawalTransitionRejected('Deletion receipt could not be verified');
    }
}
