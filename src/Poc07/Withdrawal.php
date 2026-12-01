<?php
declare(strict_types=1);

namespace App\Poc07;

use Closure;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

final class Withdrawal
{
    public const NOTICE = '会員情報・学習履歴・設定・同意記録を削除し、全端末からログアウトします。'
        . '誤り報告の本文と対応本文を削除し、品質管理用の分類と対応状況のみを保持します。'
        . '退会を取り消したり、削除したデータを復元したりすることはできません。';

    /**
     * Use the isolated database, external ledger and server-side identity proof.
     */
    public function __construct(
        private PDO $db,
        private DeletionLedger $ledger,
        private PublicationGate $gate,
        private Reauthentication $identity,
        private ?Closure $fault = null,
        private ?ExternalMemberState $external = null,
    ) {
    }

    /**
     * Resolve the member from the session and commit a verified withdrawal.
     */
    public function withdraw(
        string $session,
        string $operation,
        string $expectedCsrf,
        string $submittedCsrf,
        bool $confirmed,
    ): void {
        $this->validateOperation($operation);
        if ($expectedCsrf === '' || !hash_equals($expectedCsrf, $submittedCsrf) || !$confirmed) {
            throw new RuntimeException('Final confirmation or CSRF check failed');
        }
        $this->gate->serve(function () use ($session, $operation): void {
            $member = $this->transaction(function () use ($session, $operation): string {
                $account = $this->authenticatedMember($session);
                $member = $account['id'];
                $existing = $this->ledger->records()[$operation] ?? null;
                if ($existing !== null && $existing['member'] !== $member) {
                    throw new RuntimeException('Operation belongs to another member');
                }
                if ($existing === null || $existing['state'] === 'prepared') {
                    $this->assertActive($member);
                    $proof = $this->identity->verified($session, $operation);
                    $now = time();
                    if (
                        $proof === null || !hash_equals($account['google_sub'], $proof['sub'])
                        || $proof['authenticated'] <= $proof['started']
                        || $proof['authenticated'] < $now - 300 || $proof['authenticated'] > $now
                        || $proof['started'] < $now - 300
                    ) {
                        throw new RuntimeException('Fresh reauthentication required');
                    }
                    $this->checkpoint('before_prepare');
                    $this->ledger->transition($operation, $member, 'prepared');
                    $this->checkpoint('after_prepare');
                    $this->ledger->transition($operation, $member, 'authorized');
                    $this->checkpoint('after_authorize');
                }
                $this->erase($member);
                $this->checkpoint('before_commit');

                return $member;
            });
            $this->complete($operation, $member);
        });
    }

    /**
     * Resolve an opaque receipt without granting member access.
     */
    public function completed(string $operation): bool
    {
        $this->validateOperation($operation);

        return $this->gate->serve(function () use ($operation): bool {
            $record = $this->ledger->records()[$operation] ?? null;

            return $record !== null && $record['state'] === 'completed'
                && !$this->query('SELECT id FROM members WHERE id = ?', [$record['member']])->fetchColumn();
        });
    }

    /**
     * Resume authorized withdrawals whose completion was interrupted.
     */
    public function recover(): void
    {
        $this->gate->serve(function (): void {
            foreach ($this->ledger->records() as $operation => $record) {
                if ($record['state'] !== 'authorized') {
                    continue;
                }
                $member = $record['member'];
                $this->transaction(function () use ($member): void {
                    $this->query('SELECT id FROM members WHERE id = ? FOR UPDATE', [$member]);
                    $this->erase($member);
                    $this->checkpoint('before_commit');
                });
                $this->complete($operation, $member);
            }
        });
    }

    /**
     * Replay durable decisions and validate the quarantined target before opening its gate.
     */
    public function reconcileRestore(): void
    {
        $this->gate->reconcile(function (): void {
            $records = $this->ledger->records();
            $this->transaction(function () use ($records): void {
                foreach ($records as $record) {
                    // Prepared records have no durable authorization and are excluded from replay.
                    if ($record['state'] !== 'prepared') {
                        $this->erase($record['member']);
                    }
                }
                $this->query('DELETE FROM sessions');
                $this->query('DELETE FROM member_cache');
                $this->verifyRestore($records);
                if ($records !== $this->ledger->records()) {
                    throw new RuntimeException('Deletion ledger changed during restore');
                }
                $this->checkpoint('before_restore_commit');
            });
            $this->external?->invalidateRestore();
        });
    }

    /** The caller supplies a verified Google identity and records fresh consent. */
    public function register(string $verifiedSub, string $email, string $consentVersion): string
    {
        if ($consentVersion === '') {
            throw new RuntimeException('Fresh consent required');
        }

        return $this->gate->serve(fn(): string => $this->transaction(function () use (
            $verifiedSub,
            $email,
            $consentVersion,
        ): string {
            $member = bin2hex(random_bytes(16));
            $this->assertActive($member);
            $this->query('INSERT INTO members VALUES (?, ?, ?)', [$member, $verifiedSub, $email]);
            $this->query("INSERT INTO member_data VALUES (?, 'consent', ?)", [$member, $consentVersion]);

            return $member;
        }));
    }

    /** Start from a fresh identity verified server-side. Challenges are scoped to a member incarnation. */
    public function beginLogin(string $verifiedSub): string
    {
        return $this->gate->serve(fn(): string => $this->transaction(function () use ($verifiedSub): string {
            $id = $this->query('SELECT id FROM members WHERE google_sub = ?', [$verifiedSub])->fetchColumn();
            $member = $this->lockMember($id);
            if (!hash_equals($member['google_sub'], $verifiedSub)) {
                throw new RuntimeException('Unknown account');
            }
            $this->assertActive($member['id']);

            return $this->issueToken($member['id'], 'login');
        }));
    }

    /**
     * Exchange a one-use challenge for a new session bound to the same member.
     */
    public function login(string $verifiedSub, string $challenge): string
    {
        return $this->gate->serve(fn(): string => $this->transaction(function () use (
            $verifiedSub,
            $challenge,
        ): string {
            $member = $this->authenticatedMember($challenge, 'login');
            if (!hash_equals($member['google_sub'], $verifiedSub)) {
                throw new RuntimeException('Unknown account');
            }
            $this->assertActive($member['id']);
            $this->query('DELETE FROM sessions WHERE token = ?', [hash('sha256', $challenge)]);

            return $this->issueToken($member['id'], 'member');
        }));
    }

    /**
     * Store only a hash of the freshly generated bearer token.
     */
    private function issueToken(string $member, string $kind): string
    {
        $token = bin2hex(random_bytes(32));
        $this->query('INSERT INTO sessions VALUES (?, ?, ?)', [hash('sha256', $token), $kind, $member]);

        return $token;
    }

    /**
     * Apply a learning mutation while holding the member row lock.
     */
    public function updateLearning(string $session, string $kind, string $value): void
    {
        if (!in_array($kind, ['answer', 'settings', 'bookmark', 'migration'], true)) {
            throw new RuntimeException('Unknown learning operation');
        }
        $this->withMember($session, function (string $member) use ($kind, $value): void {
            $this->query(
                'INSERT INTO member_data VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE payload = ?',
                [$member, $kind, $value, $value],
            );
        });
    }

    /**
     * Read the cache through the same access checks as mutations.
     */
    public function readCache(string $session): string|false
    {
        return $this->withMember($session, fn(string $member) => $this->query(
            'SELECT payload FROM member_cache WHERE member_id = ?',
            [$member],
        )->fetchColumn());
    }

    /**
     * Access external cache state using the same member and publication checks.
     */
    public function readExternalCache(string $session): string|false
    {
        return $this->withMember($session, fn(string $member) => $this->external?->readCache($member) ?? false);
    }

    /**
     * Keep member authorization and its operation under one database lock.
     */
    private function withMember(string $session, callable $work): mixed
    {
        return $this->gate->serve(fn() => $this->transaction(function () use ($session, $work) {
            $member = $this->authenticatedMember($session)['id'];
            $this->assertActive($member);
            $this->checkpoint('active_member_locked');

            return $work($member);
        }));
    }

    /**
     * Resolve and recheck the token after obtaining the member lock.
     *
     * @return array{id: string, google_sub: string}
     */
    private function authenticatedMember(string $session, string $kind = 'member'): array
    {
        $values = [hash('sha256', $session), $kind];
        $lookup = 'SELECT member_id FROM sessions WHERE token = ? AND kind = ?';
        $member = $this->query($lookup, $values)->fetchColumn();
        $account = $this->lockMember($member);
        if ($this->query($lookup . ' FOR UPDATE', $values)->fetchColumn() !== $member) {
            throw new RuntimeException('Member authentication expired');
        }

        return $account;
    }

    /**
     * Lock the immutable member ID before checking the ledger or touching child rows.
     *
     * @return array{id: string, google_sub: string}
     */
    private function lockMember(string|int|false|null $member): array
    {
        if (!is_string($member)) {
            throw new RuntimeException('Member authentication required');
        }
        $account = $this->query('SELECT id, google_sub FROM members WHERE id = ? FOR UPDATE', [$member])
            ->fetch(PDO::FETCH_ASSOC);
        if (!$account || !is_string($account['id']) || !is_string($account['google_sub'])) {
            throw new RuntimeException('Member authentication expired');
        }

        return ['id' => $account['id'], 'google_sub' => $account['google_sub']];
    }

    /**
     * Deny access once the independent authorization is durable.
     */
    private function assertActive(string $member): void
    {
        foreach ($this->ledger->records() as $record) {
            if ($record['member'] === $member && $record['state'] !== 'prepared') {
                throw new RuntimeException('Member access revoked');
            }
        }
    }

    /**
     * Scrub quality reports and remove the member and its dependent rows.
     */
    private function erase(string $member): void
    {
        $this->query(
            'UPDATE reports SET member_id = NULL, report_text = NULL, response_text = NULL WHERE member_id = ?',
            [$member],
        );
        $this->checkpoint('during_delete');
        $this->query('DELETE FROM sessions WHERE member_id = ?', [$member]);
        $this->checkpoint('after_session_delete');
        $this->query('DELETE FROM members WHERE id = ?', [$member]);
    }

    /**
     * Check foreign key relationships and post-replay deletion invariants.
     *
     * @param array<string, array{member: string, state: string, at: string}> $records
     */
    private function verifyRestore(array $records): void
    {
        foreach (['member_data', 'sessions', 'member_cache', 'reports'] as $table) {
            $orphan = $this->query(
                "SELECT 1 FROM {$table} AS child LEFT JOIN members AS parent ON parent.id = child.member_id "
                . 'WHERE child.member_id IS NOT NULL AND parent.id IS NULL LIMIT 1',
            )->fetchColumn();
            if ($orphan) {
                throw new RuntimeException('Restore contains orphaned data');
            }
        }
        foreach ($records as $record) {
            if (
                $record['state'] !== 'prepared'
                && $this->query('SELECT id FROM members WHERE id = ?', [$record['member']])->fetchColumn()
            ) {
                throw new RuntimeException('Restore contains a withdrawn member');
            }
        }
        if (
            $this->query('SELECT token FROM sessions LIMIT 1')->fetchColumn()
            || $this->query('SELECT member_id FROM member_cache LIMIT 1')->fetchColumn()
            || $this->query('SELECT 1 FROM reports WHERE member_id IS NULL '
                . 'AND (report_text IS NOT NULL OR response_text IS NOT NULL) LIMIT 1')->fetchColumn()
        ) {
            throw new RuntimeException('Restore contains invalidated data');
        }
    }

    /**
     * Confirm ledger completion after the deletion transaction commits.
     */
    private function complete(string $operation, string $member): void
    {
        $this->checkpoint('after_commit');
        $this->external?->revokeMember($member);
        $this->checkpoint('before_complete');
        $this->ledger->transition($operation, $member, 'completed');
        if (($this->ledger->records()[$operation]['state'] ?? null) !== 'completed') {
            throw new RuntimeException('Ledger completion unavailable');
        }
        $this->checkpoint('after_complete');
    }

    /**
     * Accept only opaque, random-format operation receipts.
     */
    private function validateOperation(string $operation): void
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $operation)) {
            throw new RuntimeException('Invalid operation receipt');
        }
    }

    /**
     * Roll back database changes if a step fails before commit.
     */
    private function transaction(callable $work): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();

            return $result;
        } catch (Throwable $failure) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $failure;
        }
    }

    /**
     * Execute a parameterized statement on the isolated database.
     *
     * @param list<int|string|null> $values
     */
    private function query(string $sql, array $values = []): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($values);

        return $statement;
    }

    /**
     * Inject test failures at defined protocol boundaries.
     */
    private function checkpoint(string $name): void
    {
        if ($this->fault !== null) {
            ($this->fault)($name);
        }
    }
}
