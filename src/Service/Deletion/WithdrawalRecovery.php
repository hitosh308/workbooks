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
    ): array {
        if (
            !MemberAdmission::isolatedDatabase($db) || getenv('WITHDRAWAL_ADMISSION') !== 'isolated'
            || ($apply && getenv('WITHDRAWAL_RECOVERY') !== 'isolated') || $limit < 1 || $limit > 100
        ) {
            throw new WithdrawalTransitionRejected('Isolated recovery is unavailable');
        }
        $reauth = $apply ? WithdrawalReauthentication::isolated($db, new MemberSessions($db)) : null;
        if ($apply && $reauth === null) {
            throw new WithdrawalTransitionRejected('Isolated withdrawal state unavailable');
        }

        return MemberAdmission::run($db, function () use ($limit, $filter, $after, $reauth): array {
            $scope = MemberAdmission::current() ?? throw new WithdrawalTransitionRejected('Admission required');
            $records = $scope->withdrawalRecords();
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
            return ['unknown', 'verify-before-retrying'];
        }
    }
}
