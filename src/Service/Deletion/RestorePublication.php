<?php
declare(strict_types=1);

namespace App\Service\Deletion;

/** The OPEN decision is authenticated as part of the deletion ledger root. */
final readonly class RestorePublication
{
    /** @param array{string,string,int,string,int} $ledger Fixed pre-OPEN witness. */
    public function __construct(
        public string $environment,
        public string $session,
        public string $asset,
        public string $target,
        public array $ledger,
        public int $fence,
        public string $epoch,
        public string $catalog,
        public string $schema,
        public string $database,
        public string $receiptKeys,
        public int $operator,
    ) {
    }

    /** @return list<mixed> Canonical approval contents, with no database rows or credentials. */
    public function fields(): array
    {
        return [
            'OPEN', $this->environment, $this->session, $this->asset, $this->target, $this->ledger,
            $this->fence, $this->epoch, $this->catalog, $this->schema, $this->database, $this->receiptKeys,
            $this->operator,
        ];
    }

    /** Bind explicit operator approval to every reviewed precondition. */
    public function approval(): string
    {
        return hash('sha256', json_encode($this->fields(), JSON_THROW_ON_ERROR));
    }

    /** Validate the versioned OPEN payload in an authenticated ledger root. */
    public static function read(mixed $fields): self
    {
        if (
            !is_array($fields) || !array_is_list($fields) || count($fields) !== 13 || $fields[0] !== 'OPEN'
            || !is_string($fields[1]) || !preg_match('/\A[a-zA-Z0-9_-]{1,80}\z/', $fields[1])
            || !is_string($fields[2]) || !preg_match('/\A[0-9a-f]{32}\z/', $fields[2])
            || !is_string($fields[3]) || !preg_match('/\A[a-z][a-z0-9_-]{0,79}\z/', $fields[3])
            || !is_string($fields[4])
            || !preg_match('~\A[0-9a-f-]{36}/dev004_sandbox/[0-9a-f]{64}\z~', $fields[4])
            || !is_int($fields[6]) || $fields[6] < 2
            || !is_int($fields[12]) || $fields[12] < 0
        ) {
            throw new WithdrawalTransitionRejected('Restore publication unavailable');
        }
        [$epoch, $catalog, $schema, $database, $receiptKeys] = array_slice($fields, 7, 5);
        if (
            !self::validDigest($epoch) || !self::validDigest($catalog) || !self::validDigest($schema)
            || !self::validDigest($database) || !self::validDigest($receiptKeys)
        ) {
            throw new WithdrawalTransitionRejected('Restore publication unavailable');
        }

        return new self(
            $fields[1],
            $fields[2],
            $fields[3],
            $fields[4],
            DeletionLedger::commit($fields[5])->fields(),
            $fields[6],
            $epoch,
            $catalog,
            $schema,
            $database,
            $receiptKeys,
            $fields[12],
        );
    }

    /** @phpstan-assert-if-true string $value */
    private static function validDigest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/', $value) === 1;
    }
}
