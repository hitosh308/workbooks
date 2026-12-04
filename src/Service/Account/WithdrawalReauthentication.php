<?php
declare(strict_types=1);

namespace App\Service\Account;

use App\Poc\GoogleOidc;
use App\Service\Practice\OperationContext;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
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
            $record['expires'] = $authenticated + GoogleOidc::LIFETIME;
            $record['subjectProof'] = hash_hmac(
                'sha256',
                self::PURPOSE . ':' . $transaction['subject'],
                Security::getSalt(),
            );
            $records[$key] = $record;
            $this->save($snapshot['version'], $records);
        });
    }

    /** Read proof without extending it or creating a new operation. */
    public function hasProof(mixed $token, string $browser): bool
    {
        return $this->withMember($token, $browser, function (array $binding): bool {
            $record = $this->store->read()['records']['session:' . $binding['session']] ?? [];

            return ($record['binding'] ?? null) === $binding && ($record['purpose'] ?? null) === self::PURPOSE
                && ($record['status'] ?? null) === 'verified'
                && is_int($record['authenticated'] ?? null) && is_int($record['expires'] ?? null)
                && WithdrawalFreshness::confirmation(
                    $record['authenticated'],
                    $record['expires'],
                    OperationContext::now($this->db),
                );
        });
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
     * @return T
     */
    private function withMember(mixed $token, string $browser, Closure $operation): mixed
    {
        try {
            return $this->db->transactional(function () use ($token, $browser, $operation): mixed {
                $identity = $this->members->authenticate($token, lock: true);
                $member = $identity->requireMember();
                if ($browser === '' || $identity->sessionId === null || $identity->incarnationUuid === null) {
                    throw new ForbiddenException();
                }

                return $operation([
                    'member' => $member, 'generation' => $identity->incarnationUuid, 'session' => $identity->sessionId,
                    'browser' => $browser, 'epoch' => $this->epoch,
                ]);
            });
        } catch (ForbiddenException | TooManyRequestsException | MemberAuthException $error) {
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
