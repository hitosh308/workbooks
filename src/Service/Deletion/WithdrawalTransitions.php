<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use Cake\Database\Connection;
use Throwable;

final class WithdrawalTransitions
{
    /** Use the writer clock and a verified ledger. The caller holds the member/session locks. */
    public function __construct(private readonly DeletionLedger $ledger, private readonly Connection $db)
    {
    }

    /**
     * Connect only to the callback of the operation that durably consumed the proof.
     *
     * @param array{operation:string,generation:string,authenticated:int,expires:int,purpose:string,member:int} $proof
     *   Internal handoff, never HTTP input.
     * @return bool Whether authorization is confirmed. False indicates a CAS conflict.
     */
    public function confirmConsumed(array $proof): bool
    {
        if (!$this->db->inTransaction() || $proof['purpose'] !== 'withdrawal-reauth' || $proof['member'] < 1) {
            throw new WithdrawalTransitionRejected('Invalid consumed withdrawal proof');
        }
        $identity = $this->db->execute(
            'SELECT incarnation_uuid, google_sub FROM members WHERE id = ? FOR UPDATE',
            [$proof['member']],
        )->fetch('assoc');
        if (
            ($identity['incarnation_uuid'] ?? null) !== $proof['generation']
            || !is_string($identity['google_sub'] ?? null)
        ) {
            throw new WithdrawalTransitionRejected('Invalid consumed withdrawal proof');
        }
        $generation = $proof['generation'];
        MemberAdmission::current()?->requireWithdrawal($generation, $identity['google_sub']);
        $operation = $proof['operation'];
        $snapshot = $this->ledger->inspect($generation);
        $record = $snapshot['record'];
        if ($record !== null) {
            // A retry may reconcile but cannot mint a fresh authorization request from pending.
            if ($record->operation !== $operation) {
                throw new WithdrawalTransitionRejected('Different withdrawal operation');
            }

            return $record->state === 'AUTHORIZED';
        }
        if (
            !$this->ledger->prepare(
                $snapshot['commit'],
                $generation,
                $operation,
                $proof['authenticated'],
                $proof['expires'],
                $this->db,
            )
        ) {
            return false;
        }
        $prepared = $this->ledger->inspect($generation);
        if (!$this->ledger->advance($prepared['commit'], $generation, $operation, 'pending', null, $this->db)) {
            return false;
        }
        $pending = $this->ledger->inspect($generation);
        if (
            $pending['pending'] === null || $pending['pending'] !== $prepared['commit']->generation + 1
            || $pending['commit']->generation !== $pending['pending']
        ) {
            return false;
        }

        return $this->ledger->advance(
            $pending['commit'],
            $generation,
            $operation,
            'authorize',
            $pending['pending'],
            $this->db,
        );
    }

    /** Resolve access eligibility from a fresh verified snapshot. */
    public function access(string $generation): string
    {
        try {
            $snapshot = $this->ledger->inspect($generation);
        } catch (Throwable) {
            return 'unavailable';
        }
        if ($snapshot['pending'] !== null) {
            return 'pending';
        }

        return match ($snapshot['record']?->state) {
            'PREPARED' => 'prepared',
            'AUTHORIZED' => 'authorized',
            'COMPLETED' => 'completed',
            null => 'absent',
            default => 'unavailable',
        };
    }
}
