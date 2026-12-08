<?php
declare(strict_types=1);

namespace App\Service\Account;

use App\Service\Deletion\IsolatedRestoreEpoch;
use App\Service\Deletion\MemberAdmission;
use App\Service\Release\ReleaseMode;
use Cake\Database\Connection;
use Cake\Database\Exception\MissingConnectionException;
use Cake\Http\Cookie\Cookie;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\NotFoundException;
use Cake\Log\Log;
use Cake\Utility\Security;
use Cake\Utility\Text;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDOException;
use Throwable;

/**
 * @phpstan-import-type Policy from \App\Service\Account\MemberPolicies
 */
final class MemberSessions
{
    public const COOKIE = 'cw_member';

    private readonly MemberPolicies $policy;

    /** Use a single connection for authorization, consent and revocation. */
    public function __construct(private readonly Connection $db)
    {
        ReleaseMode::requireMember();
        $this->policy = new MemberPolicies($db);
    }

    /** Protect a resolved generation before any DB row locks or snapshot transaction. */
    public function protectSession(mixed $token): void
    {
        $scope = MemberAdmission::current();
        $hash = self::tokenHash($token);
        if ($scope === null || $hash === null) {
            return;
        }
        $owner = $this->owner($hash);
        if ($owner !== null) {
            $this->protectMember($owner);
        }
    }

    /** Resolve the provider binding before taking the generation lock for withdrawal. */
    public function protectWithdrawal(mixed $token): void
    {
        $scope = MemberAdmission::current();
        $hash = self::tokenHash($token);
        if ($scope === null || $hash === null) {
            return;
        }
        $binding = $this->db->execute(
            'SELECT m.google_sub, m.incarnation_uuid FROM members m INNER JOIN member_sessions s ON s.member_id = m.id'
            . ' WHERE s.token_hash = UNHEX(?)',
            [$hash],
        )->fetch('assoc');
        if (!$binding) {
            return;
        }
        if (!is_string($binding['google_sub'] ?? null) || !is_string($binding['incarnation_uuid'] ?? null)) {
            throw new MemberAuthException(MemberAuthStatus::CorruptState);
        }
        $scope->subject($binding['google_sub']);
        $scope->authorize($binding['incarnation_uuid'], $this->db);
    }

    /** Protect an existing member before taking DB row locks. */
    private function protectMember(int $owner): void
    {
        if (MemberAdmission::current() !== null) {
            $this->memberRow($owner, lock: false);
        }
    }

    /**
     * Resolve a cookie without creating or renewing a session.
     *
     * @param mixed $token Untrusted cookie.
     * @param bool $lock Use current reads inside an open transaction.
     * @param int|null $knownMember Previously resolved member to lock before any snapshot read.
     */
    public function authenticate(mixed $token, bool $lock = false, ?int $knownMember = null): MemberAuthentication
    {
        if ($token === null) {
            return new MemberAuthentication(MemberAuthStatus::Anonymous);
        }
        $hash = self::tokenHash($token);
        if ($hash === null) {
            return new MemberAuthentication(MemberAuthStatus::InvalidSession);
        }
        try {
            $memberId = $knownMember ?? $this->owner($hash);
            if ($memberId === null) {
                return new MemberAuthentication(MemberAuthStatus::InvalidSession);
            }
            $member = $this->memberRow($memberId, $lock);
            $session = $this->session($hash, $memberId, $lock);
            if ($session === null) {
                return new MemberAuthentication(MemberAuthStatus::InvalidSession);
            }
            if (is_string($token) && str_starts_with($token, 'v1.')) {
                [, $secret, $proof] = explode('.', $token);
                if (!hash_equals(self::generationProof($secret, $member['incarnation_uuid']), $proof)) {
                    return new MemberAuthentication(MemberAuthStatus::InvalidSession);
                }
            }
            if ($session['revoked_at'] !== null) {
                return new MemberAuthentication(MemberAuthStatus::RevokedSession);
            }
            if (!$session['unexpired']) {
                return new MemberAuthentication(MemberAuthStatus::ExpiredSession);
            }
            if ($member['status'] !== 'ACTIVE') {
                return new MemberAuthentication(MemberAuthStatus::AccountDisabled);
            }
            $timeline = $this->policy->timeline($lock);
            $this->policy->current($timeline);
            if (!$this->policy->hasConsent($memberId, $timeline, $lock)) {
                return new MemberAuthentication(MemberAuthStatus::ReconsentRequired);
            }

            return new MemberAuthentication(
                MemberAuthStatus::Authenticated,
                $memberId,
                $member['incarnation_uuid'],
                $session['id'],
            );
        } catch (MemberAuthException $error) {
            return new MemberAuthentication($error->status);
        } catch (PDOException | MissingConnectionException) {
            return new MemberAuthentication(MemberAuthStatus::StorageUnavailable);
        }
    }

    /**
     * Extend idle time only on an active session, never past its original lifetime.
     *
     * @param string $token Authenticated member cookie.
     * @param int|null $knownMember Previously resolved member.
     */
    public function touch(string $token, ?int $knownMember = null): void
    {
        $this->protectSession($token);
        $record = function () use ($token, $knownMember): void {
            $memberId = $this->authenticate($token, lock: true, knownMember: $knownMember)->requireMember();
            $updated = $this->db->execute(
                'UPDATE member_sessions SET last_accessed_at=GREATEST(last_accessed_at, UTC_TIMESTAMP(6)),
                    modified=GREATEST(modified, UTC_TIMESTAMP(6))
                 WHERE token_hash=UNHEX(?) AND member_id=? AND revoked_at IS NULL
                    AND expires_at>UTC_TIMESTAMP(6) AND last_accessed_at>UTC_TIMESTAMP(6)-INTERVAL 7 DAY',
                [self::tokenHash($token), $memberId],
            );
            if ($updated->rowCount() === 0) {
                $this->authenticate($token, lock: true, knownMember: $memberId)->requireMember();
            }
        };
        if ($this->db->inTransaction()) {
            $record();

            return;
        }
        try {
            $this->transaction($record);
        } catch (PDOException | MissingConnectionException) {
            throw new MemberAuthException(MemberAuthStatus::StorageUnavailable);
        }
    }

    /** @return array<string,Policy> */
    public function policies(): array
    {
        try {
            return $this->policy->current($this->policy->timeline());
        } catch (PDOException | MissingConnectionException) {
            throw new MemberAuthException(MemberAuthStatus::StorageUnavailable);
        }
    }

    /**
     * Read the account and its latest consented version of each document in the authorization snapshot.
     *
     * @param mixed $token Untrusted member cookie.
     * @return array{email:string,registered:string,consents:array<string,array{version:string,at:string}>}
     */
    public function account(mixed $token): array
    {
        $this->protectSession($token);
        try {
            return $this->db->transactional(function () use ($token): array {
                $id = $this->authenticate($token)->requireMember();
                $member = $this->db->execute('SELECT email, created FROM members WHERE id=?', [$id])->fetch('assoc');
                if ($member === false) {
                    throw new MemberAuthException(MemberAuthStatus::InvalidSession);
                }
                $rows = $this->db->execute(
                    'SELECT p.policy_type, p.version_no, c.consented_at
                     FROM member_consents c JOIN policy_versions p ON p.id=c.policy_version_id
                     WHERE c.member_id=? AND p.effective_from<=UTC_TIMESTAMP(6)
                     ORDER BY p.effective_from DESC, p.id DESC',
                    [$id],
                )->fetchAll('assoc');
                $consents = [];
                foreach ($rows as $row) {
                    $consents[(string)$row['policy_type']] ??= [
                        'version' => (string)$row['version_no'], 'at' => (string)$row['consented_at'],
                    ];
                }

                return ['email' => (string)$member['email'], 'registered' => (string)$member['created'],
                    'consents' => $consents];
            });
        } catch (PDOException | MissingConnectionException) {
            throw new MemberAuthException(MemberAuthStatus::StorageUnavailable);
        }
    }

    /**
     * Bind mutations to the member session that rendered the form.
     *
     * @param mixed $token Current authenticated member cookie.
     */
    public static function actorContext(mixed $token): string
    {
        if (!is_string($token)) {
            throw new MemberAuthException(MemberAuthStatus::InvalidSession);
        }

        return hash_hmac('sha256', 'member-practice:' . $token, Security::getSalt());
    }

    /** Serve the same bytes and version referred to by the consent form. */
    public function policyDocument(int $id, string $hash): string
    {
        try {
            foreach ($this->policy->timeline() as $policy) {
                if ($policy['id'] === $id && hash_equals($policy['hash'], $hash)) {
                    return $this->policy->document($hash);
                }
            }
        } catch (PDOException | MissingConnectionException) {
            throw new MemberAuthException(MemberAuthStatus::StorageUnavailable);
        }

        throw new NotFoundException();
    }

    /**
     * Fingerprint the displayed versions, dates and document hashes.
     *
     * @param array<string,Policy> $policies Policies that were displayed.
     */
    public static function policyFingerprint(array $policies): string
    {
        return hash('sha256', json_encode($policies, JSON_THROW_ON_ERROR));
    }

    /** Snapshot a verified provider's existing registration without creating one. */
    public function oauthGeneration(string $subject): ?string
    {
        return $this->readOauthGeneration(
            'SELECT incarnation_uuid FROM members WHERE google_sub = ?',
            $subject,
        );
    }

    /** Resolve the generation associated with the browser's live OAuth-start cookie. */
    public function oauthBrowserGeneration(mixed $token): ?string
    {
        $hash = self::tokenHash($token);
        if ($hash === null) {
            return null;
        }

        return $this->readOauthGeneration(
            'SELECT m.incarnation_uuid FROM member_sessions s JOIN members m ON m.id = s.member_id
             WHERE s.token_hash = UNHEX(?) AND s.revoked_at IS NULL AND s.expires_at > UTC_TIMESTAMP(6)
             AND s.last_accessed_at > UTC_TIMESTAMP(6) - INTERVAL 7 DAY',
            $hash,
        );
    }

    /** Resolve a short-lived OAuth binding and distinguish database failure from absence. */
    private function readOauthGeneration(string $sql, string $key): ?string
    {
        try {
            $value = $this->db->execute($sql, [$key])->fetchColumn(0);
        } catch (PDOException | MissingConnectionException) {
            throw new MemberAuthException(MemberAuthStatus::StorageUnavailable);
        }
        if ($value === false) {
            return null;
        }
        if (!is_string($value) || !preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $value)) {
            throw new MemberAuthException(MemberAuthStatus::CorruptState);
        }

        return $value;
    }

    /**
     * Register, consent, issue and rotate tokens atomically.
     *
     * @param array{subject:string,email:string} $profile Verified Google identity.
     * @param list<int>|null $accepted Explicitly accepted current policy IDs.
     * @param mixed $previousToken Current browser cookie, if present.
     * @param string|null $displayed Fingerprint recorded when the consent form was rendered.
     * @param array{generation:?string,browserGeneration:?string,flow:int}|null $oauth Trusted OAuth bindings.
     */
    public function signIn(
        array $profile,
        ?array $accepted = null,
        mixed $previousToken = null,
        ?string $displayed = null,
        ?array $oauth = null,
    ): ?string {
        $scope = MemberAdmission::current();
        $newGeneration = Text::uuid();
        if ($scope !== null) {
            $scope->subject($profile['subject']);
            $this->protectSignIn($profile['subject'], $previousToken, $newGeneration);
        }
        try {
            return $this->transaction(function () use (
                $profile,
                $accepted,
                $previousToken,
                $displayed,
                $newGeneration,
                $oauth,
            ): ?string {
                $oldHash = self::tokenHash($previousToken);
                $oldOwner = $oldHash === null ? null : $this->owner($oldHash);
                $value = $this->db->execute(
                    'SELECT id FROM members WHERE google_sub=?',
                    [$profile['subject']],
                )->fetchColumn(0);
                $memberId = $value === false ? null : (int)$value;
                $owners = array_unique(array_filter([$memberId, $oldOwner]));
                sort($owners);
                $locked = [];
                foreach ($owners as $owner) {
                    $locked[$owner] = $this->memberRow($owner, lock: true);
                }
                $member = $memberId === null ? null : $locked[$memberId];
                $browserGeneration = $oauth['browserGeneration'] ?? null;
                if (
                    $oauth !== null && (($member['incarnation_uuid'] ?? null) !== $oauth['generation']
                    || ($browserGeneration !== null && ($oldOwner === null
                    || ($locked[$oldOwner]['incarnation_uuid'] ?? null) !== $browserGeneration)))
                ) {
                    throw new MemberAuthException(MemberAuthStatus::InvalidSession);
                }
                if ($memberId === null && $oauth !== null) {
                    MemberAdmission::requireRegistration($oauth['flow']);
                }
                if ($memberId === null && $accepted !== null) {
                    $this->db->execute(
                        "INSERT INTO members (google_sub,email,incarnation_uuid,status,created,modified)
                         VALUES (?,?,?,'ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))
                         ON DUPLICATE KEY UPDATE id=members.id",
                        [$profile['subject'], $profile['email'], $newGeneration],
                    );
                    $value = $this->db->execute(
                        'SELECT id FROM members WHERE google_sub=? FOR UPDATE',
                        [$profile['subject']],
                    )->fetchColumn(0);
                    if ($value === false) {
                        throw new MemberAuthException(MemberAuthStatus::CorruptState);
                    }
                    $memberId = (int)$value;
                    $member = $this->memberRow($memberId, lock: true);
                    if ($oauth !== null && $member['incarnation_uuid'] !== $newGeneration) {
                        throw new MemberAuthException(MemberAuthStatus::InvalidSession);
                    }
                }
                if ($member !== null && $member['status'] !== 'ACTIVE') {
                    throw new MemberAuthException(MemberAuthStatus::AccountDisabled);
                }
                $oldSession = $oldOwner === null || $oldHash === null
                    ? null : $this->session($oldHash, $oldOwner, lock: true);
                if (
                    $browserGeneration !== null
                    && ($oldSession === null || $oldSession['revoked_at'] !== null || !$oldSession['unexpired'])
                ) {
                    throw new MemberAuthException(MemberAuthStatus::InvalidSession);
                }
                $timeline = $this->policy->timeline(lock: true);
                $policies = $this->policy->current($timeline);
                if (
                    $accepted !== null && ($accepted !== array_column($policies, 'id')
                    || ($displayed !== null && !hash_equals($displayed, self::policyFingerprint($policies))))
                ) {
                    throw new ConflictException('規約が更新されました。もう一度ご確認ください。');
                }
                if (
                    $memberId === null || $member === null
                    || ($accepted === null && !$this->policy->hasConsent($memberId, $timeline, true))
                ) {
                    return null;
                }
                foreach ($accepted ?? [] as $policyId) {
                    $this->db->execute(
                        'INSERT INTO member_consents (member_id,policy_version_id,consented_at,created)
                         VALUES (?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE id=member_consents.id',
                        [$memberId, $policyId],
                    );
                }
                if ($oldSession !== null && $oldSession['revoked_at'] === null) {
                    $this->revokeLocked($oldSession['id']);
                }
                $this->db->execute(
                    'UPDATE members SET email=?, last_login_at=UTC_TIMESTAMP(6), modified=UTC_TIMESTAMP(6) WHERE id=?',
                    [$profile['email'], $memberId],
                );
                $secret = bin2hex(random_bytes(32));
                $token = 'v1.' . $secret . '.' . self::generationProof($secret, $member['incarnation_uuid']);
                $this->db->execute(
                    'INSERT INTO member_sessions
                    (member_id,token_hash,authenticated_at,last_accessed_at,expires_at,created,modified)
                    VALUES (?,UNHEX(?),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 30 DAY,
                        UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
                    [$memberId, self::tokenHash($token)],
                );

                return $token;
            });
        } catch (PDOException | MissingConnectionException) {
            throw new MemberAuthException(MemberAuthStatus::StorageUnavailable);
        }
    }

    /** Resolve both existing owners under the provider lock before opening the write transaction. */
    private function protectSignIn(string $subject, mixed $previousToken, string $newGeneration): void
    {
        $scope = MemberAdmission::current();
        $hash = self::tokenHash($previousToken);
        $owners = $this->db->execute(
            'SELECT m.incarnation_uuid FROM members m WHERE m.google_sub = ? OR m.id IN '
            . '(SELECT member_id FROM member_sessions WHERE token_hash = UNHEX(?)) ORDER BY m.incarnation_uuid',
            [$subject, $hash],
        )->fetchAll('assoc');
        $generations = [$newGeneration];
        foreach ($owners as $owner) {
            if (!is_string($owner['incarnation_uuid'] ?? null)) {
                throw new MemberAuthException(MemberAuthStatus::CorruptState);
            }
            $generations[] = $owner['incarnation_uuid'];
        }
        sort($generations, SORT_STRING);
        foreach ($generations as $generation) {
            $scope?->authorize($generation, $this->db);
        }
    }

    /** Commit revocation of the current session before calling the response successful. */
    public function revoke(mixed $token): void
    {
        $this->protectSession($token);
        $hash = self::tokenHash($token);
        if ($hash === null) {
            return;
        }
        try {
            $this->transaction(function () use ($hash): void {
                $owner = $this->owner($hash);
                if ($owner === null) {
                    return;
                }
                $this->memberRow($owner, lock: true);
                $session = $this->session($hash, $owner, lock: true);
                if ($session !== null && $session['revoked_at'] === null) {
                    $this->revokeLocked($session['id']);
                }
            });
        } catch (PDOException | MissingConnectionException) {
            throw new MemberAuthException(MemberAuthStatus::StorageUnavailable);
        }
    }

    /** Revoke every device, optionally setting the member to SUSPENDED in the same transaction. */
    public function revokeAll(int $memberId, bool $suspend = false): void
    {
        $this->protectMember($memberId);
        try {
            $this->transaction(function () use ($memberId, $suspend): void {
                $member = $this->memberRow($memberId, lock: true);
                $hashes = $this->db->execute(
                    'SELECT HEX(token_hash) FROM member_sessions WHERE member_id=? ORDER BY id',
                    [$memberId],
                )->fetchAll('num');
                foreach ($hashes as [$hash]) {
                    $session = $this->session((string)$hash, $memberId, lock: true);
                    if ($session !== null && $session['revoked_at'] === null) {
                        $this->revokeLocked($session['id']);
                    }
                }
                if ($suspend && $member['status'] === 'ACTIVE') {
                    $this->db->execute(
                        "UPDATE members SET status='SUSPENDED', modified=UTC_TIMESTAMP(6) WHERE id=?",
                        [$memberId],
                    );
                }
            });
        } catch (PDOException | MissingConnectionException) {
            throw new MemberAuthException(MemberAuthStatus::StorageUnavailable);
        }
    }

    /** Set the revocation timestamp under the owning member and session locks. */
    private function revokeLocked(int $id): void
    {
        $this->db->execute(
            'UPDATE member_sessions SET revoked_at=UTC_TIMESTAMP(6), modified=UTC_TIMESTAMP(6)
             WHERE id=? AND revoked_at IS NULL',
            [$id],
        );
    }

    /** Discover which member to lock before re-reading the session. */
    private function owner(string $hash): ?int
    {
        $value = $this->db->execute(
            'SELECT member_id FROM member_sessions WHERE token_hash=UNHEX(?)',
            [$hash],
        )->fetchColumn(0);
        if ($value !== false && (int)$value < 1) {
            throw new MemberAuthException(MemberAuthStatus::CorruptState);
        }

        return $value === false ? null : (int)$value;
    }

    /** @return array{status:string,incarnation_uuid:string} */
    private function memberRow(int $id, bool $lock): array
    {
        $row = $this->db->execute(
            'SELECT status, incarnation_uuid FROM members WHERE id=?' . ($lock ? ' FOR UPDATE' : ''),
            [$id],
        )->fetch('assoc');
        if (
            !$row || !in_array($row['status'], ['ACTIVE', 'SUSPENDED', 'WITHDRAWN'], true)
            || !is_string($row['incarnation_uuid'])
            || !preg_match('/\\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\\z/', $row['incarnation_uuid'])
        ) {
            throw new MemberAuthException(MemberAuthStatus::CorruptState);
        }

        MemberAdmission::current()?->authorize($row['incarnation_uuid'], $this->db);

        return ['status' => $row['status'], 'incarnation_uuid' => $row['incarnation_uuid']];
    }

    /** @return array{id:int,revoked_at:?string,unexpired:bool}|null */
    private function session(string $hash, int $owner, bool $lock): ?array
    {
        $row = $this->db->execute(
            'SELECT id, member_id, authenticated_at, last_accessed_at, expires_at, revoked_at,
                (authenticated_at<=last_accessed_at AND last_accessed_at<=UTC_TIMESTAMP(6)
                 AND last_accessed_at<expires_at AND expires_at=authenticated_at+INTERVAL 30 DAY
                 AND (revoked_at IS NULL OR revoked_at BETWEEN last_accessed_at AND UTC_TIMESTAMP(6))) AS coherent,
                (expires_at>UTC_TIMESTAMP(6) AND last_accessed_at>UTC_TIMESTAMP(6)-INTERVAL 7 DAY) AS unexpired
             FROM member_sessions WHERE token_hash=UNHEX(?)' . ($lock ? ' FOR UPDATE' : ''),
            [$hash],
        )->fetch('assoc');
        if (!$row) {
            return null;
        }
        if (
            (int)$row['id'] < 1 || (int)$row['member_id'] !== $owner || (int)$row['coherent'] !== 1
            || !self::validDate($row['authenticated_at']) || !self::validDate($row['last_accessed_at'])
            || !self::validDate($row['expires_at'])
            || ($row['revoked_at'] !== null && !self::validDate($row['revoked_at']))
        ) {
            throw new MemberAuthException(MemberAuthStatus::CorruptState);
        }

        return ['id' => (int)$row['id'], 'revoked_at' => $row['revoked_at'], 'unexpired' => (bool)$row['unexpired']];
    }

    /** Validate dates even when the server allows zero or incomplete MySQL dates. */
    public static function validDate(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $value, new DateTimeZone('UTC'));

        return $date !== false && $date->format('Y-m-d H:i:s.u') === $value && $value >= '1000-01-01';
    }

    /** Return only after the database has acknowledged the commit. */
    private function transaction(Closure $operation): mixed
    {
        if ($this->db->inTransaction()) {
            throw new MemberAuthException(MemberAuthStatus::StorageUnavailable);
        }
        $this->db->begin();
        try {
            $result = $operation();
            try {
                $committed = $this->db->commit();
            } catch (Throwable) {
                $committed = false;
            }
            if (!$committed) {
                $this->db->getDriver()->disconnect();
                throw new MemberAuthException(MemberAuthStatus::StorageUnavailable);
            }

            return $result;
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
        }
    }

    /** Validate and hash the untrusted cookie. */
    private static function tokenHash(mixed $token): ?string
    {
        // An external restore epoch invalidates tokens even if their rows were restored.
        $epoch = getenv('LEARNING_SESSION_EPOCH');
        $epoch = IsolatedRestoreEpoch::effective(is_string($epoch) ? $epoch : '');

        return is_string($token) && preg_match('/\A(?:[0-9a-f]{64}|v1\.[0-9a-f]{64}\.[0-9a-f]{64})\z/', $token)
            ? hash('sha256', $epoch !== '' ? 'restored:' . $epoch . ':' . $token : $token) : null;
    }

    /** Bind new sessions to the original registration without putting the UUID in the cookie. */
    private static function generationProof(string $secret, string $generation): string
    {
        return hash_hmac('sha256', 'member-generation:' . $generation . ':' . $secret, Security::getSalt());
    }

    /**
     * Bind account POSTs and pending OAuth to the browser's current member cookie.
     *
     * @param mixed $token Cookie value, including an absent or expired session.
     */
    public static function browserContext(mixed $token): string
    {
        $epoch = IsolatedRestoreEpoch::effective('');
        $context = $epoch === '' ? 'member-account:' : 'member-account-restore:' . $epoch . ':';

        return hash_hmac('sha256', $context . (is_string($token) ? $token : ''), Security::getSalt());
    }

    /** Record only a bounded status. The logger adds a detection timestamp. */
    public static function logFailure(MemberAuthStatus $status): void
    {
        if (in_array($status, [MemberAuthStatus::CorruptState, MemberAuthStatus::StorageUnavailable], true)) {
            Log::warning('Member authentication rejected: ' . $status->value);
        }
    }

    /** Create a host-only member cookie for the original 30-day lifetime. */
    public static function cookie(string $token, bool $secure): Cookie
    {
        return new Cookie(self::COOKIE, $token, new DateTimeImmutable('+30 days'), '/', '', $secure, true, 'lax');
    }
}
