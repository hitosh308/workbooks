<?php
declare(strict_types=1);

namespace App\Service\Account;

use App\Poc\GoogleOidc;
use App\Service\Deletion\IsolatedRestoreFence;
use App\Service\Deletion\MemberAdmission;
use App\Service\Deletion\MemberDeletion;
use App\Service\Practice\OperationContext;
use App\Service\Release\ReleaseMode;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\ServiceUnavailableException;
use Cake\Http\Exception\TooManyRequestsException;
use Cake\Utility\Security;
use Closure;
use Throwable;

final class WithdrawalReauthentication
{
    private const PURPOSE = 'withdrawal-reauth';

    /** Bind the short-lived store to the isolated identity and operation epochs. */
    public function __construct(
        private readonly Connection $db,
        private readonly MemberSessions $members,
        private readonly WithdrawalRecordStore $store,
        private readonly string $epoch,
    ) {
        ReleaseMode::requireMember();
    }

    /** Enable the formal route only on the socket-only synthetic integration database. */
    public static function isolated(Connection $db, MemberSessions $members): ?self
    {
        $config = $db->config();
        if (
            getenv('APP_ENV') !== 'dev004-isolated' || !$db->getDriver() instanceof Mysql
            || ($config['database'] ?? null) !== 'dev004_sandbox'
            || ($config['unix_socket'] ?? null) !== getenv('DEV004_MYSQL_SOCKET')
            || !is_string($config['unix_socket'] ?? null) || $config['unix_socket'] === ''
        ) {
            return null;
        }
        $state = getenv('WITHDRAWAL_TEST_STATE');
        $witness = getenv('WITHDRAWAL_TEST_WITNESS');
        $authEpoch = getenv('WITHDRAWAL_TEST_AUTH_EPOCH');
        $state = is_string($state) ? realpath($state) : false;
        $witness = is_string($witness) ? realpath($witness) : false;
        if (
            !is_string($state) || !is_string($witness) || !is_string($authEpoch)
            || !preg_match('/\A[0-9a-f]{32,128}\z/', $authEpoch)
            || $state === $witness || str_starts_with($state . '/', $witness . '/')
            || str_starts_with($witness . '/', $state . '/')
        ) {
            return null;
        }
        $stateDevice = stat($state);
        $witnessDevice = stat($witness);
        if (
            $stateDevice === false || $witnessDevice === false || $stateDevice['dev'] === $witnessDevice['dev']
            || ($stateDevice['mode'] & 0077) !== 0 || ($witnessDevice['mode'] & 0077) !== 0
        ) {
            return null;
        }
        [, $operationEpoch] = (new OperationContext($db))->configuration();

        return new self($db, $members, new WithdrawalRecordStore($state, $witness), $authEpoch . ':' . $operationEpoch);
    }

    /** Opt in only within the already isolated admission environment. */
    public static function finalizationEnabled(Connection $db): bool
    {
        return getenv('WITHDRAWAL_FINALIZATION') === 'isolated'
            && getenv('WITHDRAWAL_ADMISSION') === 'isolated'
            && MemberAdmission::isolatedDatabase($db);
    }

    /** Reuse the verified short-lived store in the isolated recovery worker. */
    public function deletionService(): MemberDeletion
    {
        return new MemberDeletion($this->db, $this->store);
    }

    /** Physically erase every short-lived reauthentication proof under the closed restore fence. */
    public function eraseAllForRestore(string $session, IsolatedRestoreFence $fence, int $generation): bool
    {
        return $this->store->eraseAllForRestore($session, $fence, $generation);
    }

    /** Recheck the authenticated short-lived state without changing it. */
    public function restoreIsEmpty(IsolatedRestoreFence $fence, int $generation): bool
    {
        MemberAdmission::requireClosedRestore($fence, $generation);

        return $this->store->read()['records'] === [];
    }

    /** Verify and consume the proof, then hand the locked generation to a separate deletion TX. */
    public function finalize(mixed $token, string $browser, mixed $operation, mixed $context): string
    {
        $scope = MemberAdmission::current();
        if ($scope === null || !self::finalizationEnabled($this->db)) {
            throw new ServiceUnavailableException();
        }
        $deletion = $this->deletionService();
        $generation = null;
        $accepted = null;
        $result = $scope->withdrawalFinalization(function () use (
            $scope,
            $token,
            $browser,
            $operation,
            $context,
            $deletion,
            &$generation,
            &$accepted,
        ): string {
            $this->members->protectWithdrawal($token);
            $error = null;
            try {
                $this->confirm($token, $browser, $operation, $context, static function (array $proof) use (
                    $scope,
                    &$generation,
                    &$accepted,
                ): void {
                    $generation = $proof['generation'];
                    $accepted = $proof['operation'];
                    $scope->confirmWithdrawal($proof);
                });
            } catch (Throwable $failure) {
                if ($accepted === null) {
                    throw $failure;
                }
                $error = $failure;
            }
            if ($generation === null || $accepted === null) {
                return 'unknown';
            }
            try {
                $state = $scope->withdrawalState($generation, $accepted);
            } catch (Throwable) {
                return 'unknown';
            }
            if ($state !== 'AUTHORIZED') {
                return $state === 'PREPARED' ? 'unconfirmed' : 'unknown';
            }
            if ($error === null) {
                try {
                    $deletion->deleteLocked($generation, $accepted);
                } catch (Throwable) {
                    // The independent authorization remains effective.
                }
            }

            return 'processing';
        });
        if ($result === 'processing' && $generation !== null && $accepted !== null) {
            try {
                if ($deletion->complete($generation, $accepted)) {
                    return 'completed';
                }
            } catch (Throwable) {
                // A verified authorization still warrants the processing response.
            }
        }

        return $result;
    }

    /** Start or cancel the current session's challenge. */
    public function start(mixed $token, string $browser, GoogleOidc $google, bool $cancel): ?string
    {
        return $this->withMember($token, $browser, function (array $binding) use ($google, $cancel): ?string {
            $snapshot = $this->store->read();
            $records = $snapshot['records'];
            $now = OperationContext::now($this->db);
            $key = 'session:' . $binding['session'];
            if ($cancel) {
                unset($records[$key]);
                $this->save($snapshot['version'], $records);

                return null;
            }
            $rate = 'rate:' . $binding['generation'];
            $attempts = $records[$rate]['attempts'] ?? [];
            if (!is_array($attempts)) {
                throw new ServiceUnavailableException();
            }
            $attempts = array_values(array_filter($attempts, static function (mixed $at) use ($now): bool {
                if (!is_int($at) || $at > $now) {
                    throw new ServiceUnavailableException();
                }

                return $now - $at < 60;
            }));
            if (count($attempts) >= 5) {
                throw new TooManyRequestsException('しばらく待ってから本人確認をお試しください。');
            }
            foreach ($records as $id => $record) {
                if (is_int($record['expires'] ?? null) && $record['expires'] <= $now) {
                    unset($records[$id]);
                }
            }
            $subject = $this->subject($binding['member']);
            $transaction = $google->transaction($subject);
            $transaction['startedAt'] = $now;
            $operation = bin2hex(random_bytes(16));
            $operation[12] = '4';
            $operation[16] = dechex((hexdec($operation[16]) & 3) | 8);
            $records[$rate] = ['attempts' => [...$attempts, $now], 'expires' => $now + 60];
            $records[$key] = [
                'binding' => $binding, 'purpose' => self::PURPOSE,
                'operation' => vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($operation, 4)),
                'challenge' => bin2hex(random_bytes(16)), 'status' => 'started',
                'started' => $now, 'expires' => $now + GoogleOidc::LIFETIME,
                'state' => hash('sha256', $transaction['state']),
                'nonce' => $transaction['nonce'], 'verifier' => $transaction['verifier'],
            ];
            $this->save($snapshot['version'], $records);

            return $google->authorizationUrl($transaction, withdrawal: true);
        });
    }

    /** Route the shared callback using only a matching server-side withdrawal state. */
    public function matches(mixed $state): bool
    {
        if (!is_string($state) || !preg_match('/\A[0-9a-f]{64}\z/', $state)) {
            return false;
        }
        $digest = hash('sha256', $state);
        try {
            foreach ($this->store->read()['records'] as $record) {
                if (($record['purpose'] ?? null) === self::PURPOSE && ($record['state'] ?? null) === $digest) {
                    return true;
                }
            }
        } catch (Throwable) {
            throw new ServiceUnavailableException();
        }

        return false;
    }

    /** Exchange at most once and publish proof only while the original binding is current. */
    public function complete(
        mixed $token,
        string $browser,
        GoogleOidc $google,
        string $state,
        ?string $code,
    ): void {
        $exchange = $this->withMember($token, $browser, function (array $binding) use ($state, $code): ?array {
            $snapshot = $this->store->read();
            $records = $snapshot['records'];
            $key = 'session:' . $binding['session'];
            $record = $records[$key] ?? [];
            $now = OperationContext::now($this->db);
            if (
                ($record['binding'] ?? null) !== $binding || ($record['purpose'] ?? null) !== self::PURPOSE
                || ($record['status'] ?? null) !== 'started' || ($record['state'] ?? null) !== hash('sha256', $state)
                || !is_int($record['started'] ?? null) || $now < $record['started']
                || $now - $record['started'] >= GoogleOidc::LIFETIME
                || !is_string($record['nonce'] ?? null) || !is_string($record['verifier'] ?? null)
            ) {
                throw new ForbiddenException();
            }
            $transaction = [
                'nonce' => $record['nonce'], 'verifier' => $record['verifier'],
                'subject' => $this->subject($binding['member']), 'startedAt' => $record['started'],
            ];
            // Preserve only the routing digest so replay cannot enter normal login.
            unset($record['nonce'], $record['verifier']);
            $record['status'] = 'exchanging';
            $records[$key] = $record;
            if ($code === null) {
                unset($records[$key]);
            }
            $this->save($snapshot['version'], $records);

            return $code === null ? null : [$key, $record, $transaction, $now];
        });
        if ($code === null || $exchange === null) {
            return;
        }
        [$key, $record, $transaction, $received] = $exchange;
        // The transaction and state lock are both released during provider communication.
        $verified = $google->verify(
            $code,
            $transaction,
            withdrawalClock: fn(): int => OperationContext::now($this->db),
        );
        $authenticated = $verified['authenticatedAt'] ?? null;
        $issued = $verified['issuedAt'] ?? null;
        $verifiedAt = $verified['verifiedAt'] ?? null;
        if ($authenticated === null || $issued === null || $verifiedAt === null || $verifiedAt < $received) {
            return;
        }
        $this->withMember($token, $browser, function (array $binding) use (
            $key,
            $record,
            $transaction,
            $authenticated,
            $issued,
            $verifiedAt,
        ): void {
            $snapshot = $this->store->read();
            $records = $snapshot['records'];
            $now = OperationContext::now($this->db);
            if (
                ($records[$key] ?? null) !== $record || $record['binding'] !== $binding || $now < $verifiedAt
                || !WithdrawalFreshness::callback($transaction['startedAt'], $authenticated, $issued, $now)
                || !hash_equals($transaction['subject'], $this->subject($binding['member']))
            ) {
                throw new ForbiddenException();
            }
            $record['status'] = 'verified';
            $record['authenticated'] = $authenticated;
            $record['contextIssued'] = $now;
            $record['expires'] = $authenticated + GoogleOidc::LIFETIME;
            $record['subjectProof'] = hash_hmac(
                'sha256',
                self::PURPOSE . ':' . $transaction['subject'],
                Security::getSalt(),
            );
            $record['context'] = (new OperationContext($this->db))->issueWithdrawal($this->contextClaims(
                $binding,
                $record['operation'],
                $record['challenge'],
                $authenticated,
                $now,
                $record['expires'],
            ));
            $records[$key] = $record;
            $this->save($snapshot['version'], $records);
        });
    }

    /** @return array{operation: string, context: string}|null Verified confirmation fields. */
    public function confirmation(mixed $token, string $browser): ?array
    {
        return $this->withMember($token, $browser, function (array $binding): ?array {
            $record = $this->store->read()['records']['session:' . $binding['session']] ?? [];

            return $this->validProof($binding, $record)
                ? ['operation' => $record['operation'], 'context' => $record['context']]
                : null;
        });
    }

    /**
     * Validate explicit confirmation under the member lock. A configured continuation alone may consume proof.
     *
     * @param mixed $token Member session cookie.
     * @param string $browser Current browser binding.
     * @param mixed $operation Submitted withdrawal UUID.
     * @param mixed $context Submitted signature.
     * @param (\Closure(array{operation:string,generation:string,authenticated:int,expires:int,purpose:string,member:int}): void)|null $afterConsumption Verified withdrawal handoff under the member lock.
     */
    public function confirm(
        mixed $token,
        string $browser,
        mixed $operation,
        mixed $context,
        ?Closure $afterConsumption = null,
    ): void {
        $this->withMember($token, $browser, function (array $binding) use (
            $operation,
            $context,
            $afterConsumption,
        ): void {
            $snapshot = $this->store->read();
            $records = $snapshot['records'];
            $key = 'session:' . $binding['session'];
            $record = $records[$key] ?? [];
            if (
                !is_string($operation) || !is_string($context) || ($record['operation'] ?? null) !== $operation
                || ($record['context'] ?? null) !== $context || !$this->validProof($binding, $record)
            ) {
                throw new ForbiddenException('本人確認をやり直してください。');
            }
            if ($afterConsumption === null) {
                throw new ServiceUnavailableException('現在、退会を確定できません。');
            }

            // Retain the consumed record separately so cancellation or a new start cannot erase it.
            unset($records[$key]);
            $records['consumed:' . $operation] = [
                'binding' => $binding, 'status' => 'consumed',
                'operation' => $operation, 'expires' => $record['expires'],
            ];
            $checkDeadline = function () use ($record): void {
                if (!$this->validDeadline($record['authenticated'], $record['contextIssued'], $record['expires'])) {
                    throw new ConflictException('本人確認の期限が切れました。');
                }
            };
            if (!$this->store->compareAndSwap($snapshot['version'], $records, $checkDeadline)) {
                throw new ServiceUnavailableException();
            }
            $afterConsumption([
                'operation' => $operation,
                'generation' => $binding['generation'],
                'authenticated' => $record['authenticated'],
                'expires' => $record['expires'],
                'purpose' => self::PURPOSE,
                'member' => $binding['member'],
            ]);
        }, requireCommit: $afterConsumption !== null);
    }

    /**
     * @param array{member:int,generation:string,session:int,browser:string,epoch:string} $binding Current identity.
     * @param array<string, mixed> $record Stored proof.
     * @phpstan-assert-if-true array{operation:string,context:string, expires:int, authenticated:int, contextIssued:int} $record
     */
    private function validProof(array $binding, array $record): bool
    {
        return ($record['binding'] ?? null) === $binding && ($record['purpose'] ?? null) === self::PURPOSE
            && ($record['status'] ?? null) === 'verified' && is_string($record['operation'] ?? null)
            && is_string($record['challenge'] ?? null) && is_string($record['context'] ?? null)
            && is_string($record['subjectProof'] ?? null)
            && hash_equals($record['subjectProof'], hash_hmac(
                'sha256',
                self::PURPOSE . ':' . $this->subject($binding['member']),
                Security::getSalt(),
            ))
            && is_int($record['authenticated'] ?? null) && is_int($record['contextIssued'] ?? null)
            && is_int($record['expires'] ?? null)
            && $this->validDeadline($record['authenticated'], $record['contextIssued'], $record['expires'])
            && (new OperationContext($this->db))->matchesWithdrawal($record['context'], $this->contextClaims(
                $binding,
                $record['operation'],
                $record['challenge'],
                $record['authenticated'],
                $record['contextIssued'],
                $record['expires'],
            ));
    }

    /** Check the issuance and expiry against the current authoritative clock. */
    private function validDeadline(int $authenticated, int $issued, int $expires): bool
    {
        $now = OperationContext::now($this->db);

        return $authenticated <= $issued && $issued <= $now && $expires <= $authenticated + GoogleOidc::LIFETIME
            && WithdrawalFreshness::confirmation($authenticated, $expires, $now);
    }

    /**
     * @param array{member:int,generation:string,session:int,browser:string,epoch:string} $binding Current identity.
     * @return list<string|int> Canonical claims.
     */
    private function contextClaims(
        array $binding,
        string $operation,
        string $challenge,
        int $authenticated,
        int $issued,
        int $expires,
    ): array {
        return [
            self::PURPOSE, $operation, $challenge, $binding['member'], $binding['generation'], $binding['session'],
            $binding['browser'], $binding['epoch'], $authenticated, $issued, $expires,
        ];
    }

    /** Read the registered Google subject under the current member lock. */
    private function subject(int $member): string
    {
        $subject = $this->db->execute('SELECT google_sub FROM members WHERE id=?', [$member])->fetchColumn(0);
        if (!is_string($subject) || $subject === '') {
            throw new ServiceUnavailableException();
        }

        return $subject;
    }

    /**
     * @template T
     * @param mixed $token Current member cookie.
     * @param string $browser Browser binding.
     * @param \Closure(array{member:int,generation:string,session:int,browser:string,epoch:string}): T $operation Action.
     * @param bool $requireCommit Require a confirmed authentication commit before DB deletion.
     * @return T
     */
    private function withMember(mixed $token, string $browser, Closure $operation, bool $requireCommit = false): mixed
    {
        try {
            $work = function () use ($token, $browser, $operation, $requireCommit): mixed {
                $this->members->protectWithdrawal($token);

                $transaction = function () use ($token, $browser, $operation): mixed {
                    $identity = $this->members->authenticate($token, lock: true);
                    $member = $identity->requireMember();
                    if ($browser === '' || $identity->sessionId === null || $identity->incarnationUuid === null) {
                        throw new ForbiddenException();
                    }

                    return $operation([
                        'member' => $member, 'generation' => $identity->incarnationUuid,
                        'session' => $identity->sessionId,
                        'browser' => $browser, 'epoch' => $this->epoch,
                    ]);
                };
                if (!$requireCommit) {
                    return $this->db->transactional($transaction);
                }

                $this->db->begin();
                try {
                    $result = $transaction();
                    if (!$this->db->commit()) {
                        $this->db->getWriteDriver()->disconnect();
                        throw new ServiceUnavailableException();
                    }

                    return $result;
                } catch (Throwable $failure) {
                    if ($this->db->inTransaction()) {
                        $this->db->rollback(true);
                    }
                    throw $failure;
                }
            };
            $scope = MemberAdmission::current();

            return $scope === null ? $work() : $scope->phase($work);
        } catch (ForbiddenException | ConflictException | TooManyRequestsException | MemberAuthException $error) {
            throw $error;
        } catch (Throwable) {
            throw new ServiceUnavailableException();
        }
    }

    /** @param array<string, array<string, mixed>> $records Replacement records. */
    private function save(int $version, array $records): void
    {
        if (!$this->store->compareAndSwap($version, $records)) {
            throw new ServiceUnavailableException();
        }
    }
}
