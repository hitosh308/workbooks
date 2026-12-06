<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use App\Service\Account\MemberSessions;
use Cake\Database\Connection;
use RuntimeException;
use Throwable;

final class WithdrawalMaintenance
{
    /** Process a bounded window of expired receipts or migrations under the publication permit. */
    public function purge(Connection $db, bool $migrations, bool $apply): int
    {
        if (
            !MemberAdmission::isolatedDatabase($db) || getenv('WITHDRAWAL_ADMISSION') !== 'isolated'
            || getenv('WITHDRAWAL_MAINTENANCE') !== 'isolated'
        ) {
            throw new RuntimeException('Isolated maintenance is unavailable');
        }
        $table = $migrations ? 'history_migrations' : 'operation_receipts';
        $cutoff = $migrations ? 'UTC_TIMESTAMP(6)' : 'UTC_TIMESTAMP(6) - INTERVAL 5 MINUTE';

        return MemberAdmission::run($db, static function () use ($db, $table, $cutoff, $migrations, $apply): int {
            $scope = MemberAdmission::current() ?? throw new RuntimeException('Maintenance admission required');

            return MemberAdmission::oauthFinalization(static function () use (
                $scope,
                $db,
                $table,
                $cutoff,
                $migrations,
                $apply,
            ): int {
                foreach ($scope->withdrawalRecords() as $record) {
                    if ($migrations && $record->state === 'AUTHORIZED') {
                        // Detached TB26 rows no longer identify their former generation.
                        throw new RuntimeException('Migration evidence may still be required');
                    }
                }
                $candidates = $db->execute(
                    "SELECT r.id, r.member_id, m.incarnation_uuid FROM $table r LEFT JOIN members m
                     ON m.id = r.member_id WHERE r.expires_at <= $cutoff ORDER BY r.id LIMIT 250",
                )->fetchAll('assoc');
                $count = 0;
                foreach ($candidates as $candidate) {
                    $count += $scope->phase(static function () use (
                        $scope,
                        $db,
                        $table,
                        $cutoff,
                        $migrations,
                        $apply,
                        $candidate,
                    ): int {
                        $generation = $candidate['incarnation_uuid'];
                        if (!$migrations && $candidate['member_id'] === null) {
                            $generation = self::managementGeneration($db, (int)$candidate['id']);
                        }
                        if ($generation !== null || $candidate['member_id'] !== null) {
                            if (!is_string($generation)) {
                                throw new RuntimeException('Maintenance owner unavailable');
                            }
                            if (!$scope->permitsPurge($generation)) {
                                return 0;
                            }
                        }

                        $db->begin();
                        try {
                            $count = self::purgeCandidate($db, $table, $cutoff, $candidate, $migrations, $apply);
                            if (!$db->commit()) {
                                $db->getWriteDriver()->disconnect();
                                throw new RuntimeException('Maintenance commit unconfirmed');
                            }

                            return $count;
                        } catch (Throwable $error) {
                            if ($db->inTransaction()) {
                                $db->rollback(true);
                            }
                            throw $error;
                        }
                    });
                }

                return $count;
            });
        });
    }

    /** Resolve the member subject of an administrator receipt before taking row locks. */
    private static function managementGeneration(Connection $db, int $id): ?string
    {
        $receipt = $db->execute("SELECT operation_type,CAST(JSON_EXTRACT(result_reference,'$.target') AS UNSIGNED)
            AS target FROM operation_receipts WHERE id=? AND admin_id IS NOT NULL", [$id])->fetch('assoc');
        if (!$receipt) {
            return null;
        }
        $query = match ($receipt['operation_type']) {
            'MEMBER_MANAGEMENT' => 'SELECT incarnation_uuid FROM members WHERE id=?',
            'REPORT_MANAGEMENT' => 'SELECT m.incarnation_uuid FROM question_reports r
                JOIN members m ON m.id=r.member_id WHERE r.id=?',
            default => null,
        };
        if ($query === null) {
            return null;
        }
        $generation = $db->execute($query, [$receipt['target']])->fetchColumn(0);

        return is_string($generation) ? $generation : null;
    }

    /** @param array<string,mixed> $candidate Previously resolved target and owner. */
    private static function purgeCandidate(
        Connection $db,
        string $table,
        string $cutoff,
        array $candidate,
        bool $migrations,
        bool $apply,
    ): int {
        $owner = $candidate['member_id'];
        if (
            $owner !== null && $db->execute(
                'SELECT incarnation_uuid FROM members WHERE id = ? FOR UPDATE',
                [$owner],
            )->fetchColumn(0) !== $candidate['incarnation_uuid']
        ) {
            return 0;
        }
        $row = $db->execute(
            "SELECT *, $cutoff AS cutoff FROM $table WHERE id = ? AND expires_at <= $cutoff FOR UPDATE",
            [$candidate['id']],
        )->fetch('assoc');
        if (!$row || $row['member_id'] !== $owner) {
            return 0;
        }
        if (!MemberSessions::validDate($row['expires_at']) || !MemberSessions::validDate($row['cutoff'])) {
            throw new RuntimeException('Unverifiable maintenance expiry');
        }
        if ($migrations) {
            if ($owner === null) {
                if (
                    $row['migrated_counts'] !== '{}' || $row['snapshot_hash'] !== str_repeat("\0", 32)
                    || !MemberSessions::validDate($row['completed_at']) || $row['expires_at'] <= $row['completed_at']
                ) {
                    throw new RuntimeException('Unverifiable detached migration expiry');
                }
            } elseif (MemberDeletion::originalGuestExpiry($row, $candidate['incarnation_uuid']) > $row['cutoff']) {
                return 0;
            }
        } elseif (
            ($owner === null && ($row['admin_id'] === null
                || !in_array($row['operation_type'], ['MEMBER_MANAGEMENT', 'REPORT_MANAGEMENT'], true)))
            || !MemberSessions::validDate($row['created']) || !$db->execute(
                'SELECT ? >= DATE_ADD(?, INTERVAL 30 DAY)',
                [$row['expires_at'], $row['created']],
            )->fetchColumn(0)
        ) {
            throw new RuntimeException('Unverifiable receipt expiry');
        }

        return $apply ? $db->execute("DELETE FROM $table WHERE id = ?", [$row['id']])->rowCount() : 1;
    }
}
