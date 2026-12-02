<?php
declare(strict_types=1);

namespace App\Service\Account;

use Cake\Database\Connection;
use Cake\Http\Cookie\Cookie;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\ServiceUnavailableException;
use DateTimeImmutable;

final class MemberSessions
{
    public const COOKIE = 'cw_member';

    /** @param \Cake\Database\Connection $db Application connection. */
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * @param mixed $token Untrusted cookie value.
     * @param bool $lock Lock account and login session before writing learning state.
     * @return int|null Authenticated member ID.
     */
    public function member(mixed $token, bool $lock = false): ?int
    {
        if (!is_string($token) || !preg_match('/\A[0-9a-f]{64}\z/', $token)) {
            return null;
        }
        $value = $this->db->execute(
            "SELECT m.id FROM member_sessions s JOIN members m ON m.id=s.member_id
             WHERE s.token_hash=UNHEX(?) AND s.revoked_at IS NULL AND m.status='ACTIVE'
                 AND s.expires_at>UTC_TIMESTAMP(6)
                 AND s.last_accessed_at>UTC_TIMESTAMP(6) - INTERVAL 7 DAY
                 AND NOT EXISTS (
                     SELECT 1 FROM policy_versions p
                     WHERE p.policy_type IN ('TERMS','PRIVACY')
                         AND p.requires_reconsent=1 AND p.effective_from<=UTC_TIMESTAMP(6)
                         AND NOT EXISTS (
                             SELECT 1 FROM policy_versions newer WHERE newer.policy_type=p.policy_type
                                 AND newer.effective_from<=UTC_TIMESTAMP(6)
                                 AND (newer.effective_from, newer.id)>(p.effective_from, p.id)
                         )
                         AND NOT EXISTS (SELECT 1 FROM member_consents c
                             WHERE c.member_id=m.id AND c.policy_version_id=p.id)
                 )" . ($lock ? ' FOR UPDATE' : ''),
            [hash('sha256', $token)],
        )->fetchColumn(0);

        return $value === false ? null : (int)$value;
    }

    /**
     * Extend the idle deadline inside the successful learning transaction.
     *
     * @param string $token Authenticated member cookie.
     */
    public function touch(string $token): void
    {
        $this->db->execute(
            'UPDATE member_sessions SET last_accessed_at=UTC_TIMESTAMP(6), modified=UTC_TIMESTAMP(6)
             WHERE token_hash=UNHEX(?)',
            [hash('sha256', $token)],
        );
    }

    /** @return array<string,array{id:int,version:string,effective_from:string,reconsent:bool}> */
    public function policies(): array
    {
        $current = [];
        $rows = $this->db->execute(
            "SELECT id, policy_type, version_no, effective_from, requires_reconsent FROM policy_versions
             WHERE policy_type IN ('TERMS','PRIVACY') AND effective_from<=UTC_TIMESTAMP(6)
             ORDER BY policy_type, effective_from DESC, id DESC",
        )->fetchAll('assoc');
        foreach ($rows as $row) {
            $current[$row['policy_type']] ??= [
                'id' => (int)$row['id'], 'version' => (string)$row['version_no'],
                'effective_from' => (string)$row['effective_from'], 'reconsent' => (bool)$row['requires_reconsent'],
            ];
        }

        return isset($current['TERMS'], $current['PRIVACY']) ? $current : [];
    }

    /**
     * Sign in using a profile verified by the server's Google OIDC client.
     * Return null when the current policy versions still need explicit consent.
     *
     * @param array{subject:string,email:string} $profile Verified Google identity.
     * @param list<int>|null $accepted Current policy version IDs shown on the consent form.
     * @return string|null New authentication token.
     */
    public function signIn(array $profile, ?array $accepted = null): ?string
    {
        $db = $this->db;
        $db->begin();
        try {
            $policies = $this->policies();
            if (!$policies) {
                throw new ServiceUnavailableException('利用規約とプライバシーポリシーを確認できません。');
            }
            $ids = array_column($policies, 'id');
            if ($accepted !== null && $accepted !== $ids) {
                throw new ConflictException('規約が更新されました。もう一度ご確認ください。');
            }
            if ($accepted !== null) {
                $db->execute(
                    "INSERT INTO members (google_sub,email,status,created,modified)
                     VALUES (?,?,'ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE id=members.id",
                    [$profile['subject'], $profile['email']],
                );
            }
            $member = $db->execute(
                'SELECT id,status FROM members WHERE google_sub=? FOR UPDATE',
                [$profile['subject']],
            )->fetch('assoc');
            if (!$member) {
                return null;
            }
            if ($member['status'] !== 'ACTIVE') {
                throw new ForbiddenException('このアカウントではログインできません。');
            }
            $memberId = (int)$member['id'];
            if ($accepted === null && !$this->hasConsent($memberId, $policies)) {
                return null;
            }
            foreach ($accepted ?? [] as $policy) {
                $db->execute(
                    'INSERT INTO member_consents (member_id,policy_version_id,consented_at,created)
                     VALUES (?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE id=member_consents.id',
                    [$memberId, $policy],
                );
            }
            $db->execute(
                'UPDATE members SET email=?, last_login_at=UTC_TIMESTAMP(6), modified=UTC_TIMESTAMP(6) WHERE id=?',
                [$profile['email'], $memberId],
            );
            $token = bin2hex(random_bytes(32));
            $db->execute(
                'INSERT INTO member_sessions
                 (member_id,token_hash,authenticated_at,last_accessed_at,expires_at,created,modified)
                 VALUES (?,UNHEX(?),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) + INTERVAL 30 DAY,
                    UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
                [$memberId, hash('sha256', $token)],
            );
            if (!$db->commit()) {
                throw new ServiceUnavailableException('ログインを確認できません。もう一度お試しください。');
            }

            return $token;
        } finally {
            if ($db->inTransaction()) {
                $db->rollback();
            }
        }
    }

    /**
     * @param int $member Member ID.
     * @param array<string,array{id:int,version:string,effective_from:string,reconsent:bool}> $policies Current policies.
     */
    private function hasConsent(int $member, array $policies): bool
    {
        $consented = $this->db->execute(
            'SELECT p.policy_type,p.id FROM member_consents c JOIN policy_versions p ON p.id=c.policy_version_id
             WHERE c.member_id=?',
            [$member],
        )->fetchAll('assoc');
        foreach ($policies as $kind => $policy) {
            $ids = array_column(
                array_filter($consented, static fn(array $row): bool => $row['policy_type'] === $kind),
                'id',
            );
            if (!$ids || ($policy['reconsent'] && !in_array($policy['id'], array_map('intval', $ids), true))) {
                return false;
            }
        }

        return true;
    }

    /** @param mixed $token Current member cookie. */
    public function revoke(mixed $token): void
    {
        if (is_string($token) && preg_match('/\A[0-9a-f]{64}\z/', $token)) {
            $this->db->execute(
                'UPDATE member_sessions SET revoked_at=UTC_TIMESTAMP(6), modified=UTC_TIMESTAMP(6)
                 WHERE token_hash=UNHEX(?) AND revoked_at IS NULL',
                [hash('sha256', $token)],
            );
        }
    }

    /**
     * @param string $token Member session token.
     * @param bool $secure Whether the response uses HTTPS.
     * @return \Cake\Http\Cookie\Cookie
     */
    public static function cookie(string $token, bool $secure): Cookie
    {
        return new Cookie(
            self::COOKIE,
            $token,
            new DateTimeImmutable('+30 days'),
            '/',
            '',
            $secure,
            true,
            'lax',
        );
    }
}
