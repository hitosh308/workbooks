<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use App\Service\Account\MemberSessions;
use App\Service\Account\WithdrawalReauthentication;
use Cake\Database\Connection;
use Throwable;

final class WithdrawalRecovery
{
    /**
     * Process a bounded slice of the verified ledger. Each action rechecks the active root.
     *
     * @return list<array{operation:string,generation:string,state:string,authorizedAt:?int,action:string}>
     */
    public function run(
        Connection $db,
        int $limit,
        ?string $filter,
        bool $apply,
        ?string $after = null,
        bool $cleanup = false,
    ): array {
        if (
            !MemberAdmission::isolatedDatabase($db) || getenv('WITHDRAWAL_ADMISSION') !== 'isolated'
            || ($apply && getenv('WITHDRAWAL_RECOVERY') !== 'isolated') || $limit < 1 || $limit > 100
        ) {
            throw new WithdrawalTransitionRejected('Isolated recovery is unavailable');
        }
        $reauth = $apply && !$cleanup ? WithdrawalReauthentication::isolated($db, new MemberSessions($db)) : null;
        if ($apply && !$cleanup && $reauth === null) {
            throw new WithdrawalTransitionRejected('Isolated withdrawal state unavailable');
        }

        return MemberAdmission::run($db, function () use (
            $db,
            $limit,
            $filter,
            $after,
            $reauth,
            $apply,
            $cleanup,
        ): array {
            $scope = MemberAdmission::current() ?? throw new WithdrawalTransitionRejected('Admission required');
            $records = $scope->withdrawalRecords();
            if ($cleanup) {
                return $this->cleanup($db, $scope, $records, $limit, $filter, $after, $apply);
            }
            ksort($records);
            $results = [];
            foreach ($records as $generation => $record) {
                if (
                    ($filter !== null && $filter !== $record->operation && $filter !== $generation)
                    || ($after !== null && strcmp($generation, $after) <= 0)
                ) {
                    continue;
                }
                $state = $scope->withdrawalState($generation, $record->operation);
                $action = match ($state) {
                    'AUTHORIZED' => 'retry-available',
                    'pending' => 'reconcile-pending',
                    'PREPARED' => 'await-authorization',
                    'COMPLETED' => 'none',
                    default => 'verify-ledger',
                };
                if ($reauth !== null && in_array($state, ['AUTHORIZED', 'pending'], true)) {
                    [$state, $action] = $this->attempt($scope, $record, $reauth->deletionService());
                }
                $results[] = [
                    'operation' => $record->operation, 'generation' => $generation, 'state' => $state,
                    'authorizedAt' => $record->authorizedAt, 'action' => $action,
                ];
                if (count($results) === $limit) {
                    break;
                }
            }

            return $results;
        });
    }

    /**
     * Inspect only physical receipt candidates. A foreign or retired ledger record is never a cleanup permit.
     *
     * @param array<string,\App\Service\Deletion\DeletionRecord> $records Authenticated ledger snapshot.
     * @return list<array{operation:string,generation:string,state:string,authorizedAt:?int,action:string}>
     */
    private function cleanup(
        Connection $db,
        MemberAdmission $scope,
        array $records,
        int $limit,
        ?string $filter,
        ?string $after,
        bool $apply,
    ): array {
        $sql = 'SELECT operation_uuid, incarnation_uuid FROM withdrawal_deletion_receipts';
        $where = [];
        $params = [];
        if ($filter !== null) {
            $where[] = '(operation_uuid = ? OR incarnation_uuid = ?)';
            $params[] = $filter;
            $params[] = $filter;
        }
        if ($after !== null) {
            $where[] = 'incarnation_uuid > ?';
            $params[] = $after;
        }
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $candidates = $db->execute($sql . ' ORDER BY incarnation_uuid LIMIT ' . $limit, $params)->fetchAll('assoc');
        $results = [];
        foreach ($candidates as $row) {
            $operation = $row['operation_uuid'];
            $generation = $row['incarnation_uuid'];
            if (!is_string($operation) || !is_string($generation)) {
                throw new WithdrawalTransitionRejected('Invalid receipt candidate');
            }
            DeletionRecord::validateUuid($operation);
            DeletionRecord::validateUuid($generation);
            $state = $scope->withdrawalState($generation, $operation);
            $action = match ($state) {
                'COMPLETED' => 'inspect-completed-receipt',
                'AUTHORIZED' => 'receipt-held',
                default => 'verify-ledger',
            };
            if ($apply && $state === 'COMPLETED') {
                try {
                    $removed = $scope->withdrawalFinalization(
                        fn(): bool => $scope->cleanCompletedReceipt($generation, $operation),
                    );
                    $action = $removed ? 'receipt-absent' : 'receipt-cleanup-retry';
                } catch (Throwable) {
                    $action = 'receipt-cleanup-retry';
                }
            }
            $record = $records[$generation] ?? null;
            $results[] = [
                'operation' => $operation, 'generation' => $generation, 'state' => $state,
                'authorizedAt' => $record?->operation === $operation ? $record->authorizedAt : null,
                'action' => $action,
            ];
        }

        return $results;
    }

    /** @return array{string,string} */
    private function attempt(MemberAdmission $scope, DeletionRecord $record, MemberDeletion $deletion): array
    {
        $generation = $record->incarnation;
        $operation = $record->operation;
        try {
            $action = $scope->withdrawalFinalization(function () use ($scope, $generation, $operation, $deletion) {
                $scope->hold($generation);
                $state = $scope->withdrawalState($generation, $operation);
                if ($state === 'pending') {
                    return $scope->retirePending($generation, $operation) ? 'fenced' : 'pending-held';
                }
                if ($state !== 'AUTHORIZED') {
                    return 'unchanged';
                }
                $result = $deletion->deleteLocked($generation, $operation);

                return $result['database'] === 'verified' && $result['withdrawalProofs'] === 'verified'
                    ? 'verify-completion' : 'retry-required';
            });
            if ($action === 'verify-completion') {
                $action = $deletion->complete($generation, $operation) ? 'completed' : 'completion-evidence-required';
            }

            return [$scope->withdrawalState($generation, $operation), $action];
        } catch (Throwable) {
            try {
                return [$scope->withdrawalState($generation, $operation), 'verify-before-retrying'];
            } catch (Throwable) {
                return ['unknown', 'verify-before-retrying'];
            }
        }
    }
}
