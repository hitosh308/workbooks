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
    ) {
    }

    /** Use deployment-provisioned isolated configuration outside the restored database. */
    public static function isolated(Connection $db): self
    {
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

    /** Lock and authenticate both uniqueness axes before treating a record as evidence. */
    public function verifiedRow(Connection $db, DeletionRecord $record): ?string
    {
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
