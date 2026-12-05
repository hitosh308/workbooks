<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use App\Poc07\AtomicFile;

// Missing or mismatched external state blocks use.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class IsolatedReceiptKeys
{
    public const PUBLICATION = 'ready:managed-receipts';

    /** Keep key state and its integrity witness in separate private directories. */
    public function __construct(
        private readonly string $directory,
        private readonly string $witness,
        private readonly ?string $restoreBoundary = null,
    ) {
    }

    /** @return array{environment:string,boundary:string,generation:int,current:string,previous:?string} */
    public function read(): array
    {
        $bytes = @file_get_contents($this->directory . '/receipt-keys', false, null, 0, 4097);
        $digest = @file_get_contents($this->witness . '/receipt-keys.sha256', false, null, 0, 65);
        if (
            $bytes === false || strlen($bytes) > 4096 || $digest === false
            || !hash_equals($digest, hash('sha256', $bytes))
        ) {
            throw self::unavailable();
        }
        $state = json_decode($bytes, true);
        if (
            !is_array($state) || array_keys($state) !== ['environment', 'boundary', 'generation', 'current', 'previous']
            || !is_string($state['environment']) || !preg_match('/\A[a-zA-Z0-9_-]{1,80}\z/', $state['environment'])
            || !is_string($state['boundary']) || !preg_match('/\A[0-9a-f]{32,128}\z/', $state['boundary'])
            || !is_int($state['generation']) || $state['generation'] < 1
            || !self::validKey($state['current'])
            || ($state['previous'] !== null && (
                $state['generation'] < 2 || !self::validKey($state['previous'])
                || $state['previous'] === $state['current']
            ))
        ) {
            throw self::unavailable();
        }

        return $state;
    }

    /** Confirm that this worker was deployed for the current key configuration. */
    public function forWorker(): WithdrawalDeletionReceipts
    {
        $state = $this->read();
        $state['boundary'] = $this->restoreBoundary ?? $state['boundary'];
        if (
            getenv('WITHDRAWAL_RECEIPT_GENERATION') !== (string)$state['generation']
            || getenv('WITHDRAWAL_RECEIPT_ENVIRONMENT') !== $state['environment']
            || getenv('WITHDRAWAL_RECEIPT_BOUNDARY') !== $state['boundary']
        ) {
            throw self::unavailable();
        }

        return WithdrawalDeletionReceipts::managedWorker($state);
    }

    /**
     * Commit an already checked key transition under the current management fence.
     *
     * @param array{environment:string,boundary:string,generation:int,current:string,previous:?string} $state Checked state.
     */
    public function publish(IsolatedRestoreFence $fence, int $generation, array $state): void
    {
        $fence->requireCurrent($generation);
        $bytes = json_encode($state, JSON_THROW_ON_ERROR);
        AtomicFile::replace($this->directory . '/receipt-keys', $bytes);
        AtomicFile::replace($this->witness . '/receipt-keys.sha256', hash('sha256', $bytes));
        $this->read();
    }

    /** @phpstan-assert-if-true string $key */
    private static function validKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/\A[0-9a-f]{64}\z/', $key) === 1;
    }

    /** Report a missing, invalid, or superseded configuration without exposing keys. */
    private static function unavailable(): WithdrawalTransitionRejected
    {
        return new WithdrawalTransitionRejected('Managed receipt keys unavailable');
    }
}
