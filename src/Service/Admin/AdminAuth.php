<?php
declare(strict_types=1);

namespace App\Service\Admin;

use App\Service\Deletion\IsolatedRestoreEpoch;
use App\Service\Deletion\MemberAdmission;
use App\Service\Release\GuestAdmission;
use App\Service\Release\ReleaseMode;
use Cake\Database\Connection;
use Closure;
use PDOException;

/** @phpstan-import-type ApprovalSelection from \App\Service\Admin\PresentationDecisions */
final class AdminAuth
{
    public const COOKIE = '__Host-workbooks-admin';
    public const REASONS = [
        'assignment' => '担当の追加・変更', 'access' => '認証情報の紛失・期限切れ',
        'security' => 'セキュリティ対応', 'other' => 'その他',
    ];
    private const DENIED = '認証情報または操作権限を確認してください。';

    /** Use the writer throughout credential checks and disable logging of credential-derived values. */
    public function __construct(private readonly Connection $db)
    {
        $db->getWriteDriver()->disableQueryLogging();
    }

    /** Issue the first OWNER or recover an existing OWNER without issuing a session. */
    public function provision(string $mode, string $login): string
    {
        if (ReleaseMode::guest()) {
            GuestAdmission::requireOwnerMaintenance();
        }

        return $this->operation(function () use ($mode, $login): string {
            $this->lockDirectory();
            $target = $this->account($login);
            if ($mode === 'init' && !$this->db->execute('SELECT id FROM admins LIMIT 1')->fetchColumn(0)) {
                return $this->issue(null, 'init', $login, 'OWNER');
            }
            if ($mode === 'recover' && $target && $target['role'] === 'OWNER') {
                return $this->issue(null, 'recover', $login, 'OWNER', (int)$target['id']);
            }
            $this->deny(null, 'provision', 403);
        });
    }

    /** Consume temporary passwords and issue a new opaque token after verification. */
    public function login(string $login, string $password): string
    {
        return $this->operation(function () use ($login, $password): string {
            $actor = $this->account($login);
            if (!$actor || $actor['status'] === 'DISABLED' || $actor['status'] === 'LOCKED') {
                $this->deny($actor ? (int)$actor['id'] : null, 'login', 401);
            }
            $id = (int)$actor['id'];
            if ($actor['status'] === 'PENDING' && !(int)$actor['temporary_valid']) {
                $this->deny($id, 'login', 401);
            }
            $this->verify($actor, $password, 'login');
            $token = bin2hex(random_bytes(32));
            $this->db->execute(
                'INSERT INTO admin_sessions
                (admin_id,token_hash,authenticated_at,last_accessed_at,expires_at,created,modified)
                VALUES (?,UNHEX(?),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),
                LEAST(UTC_TIMESTAMP(6)+INTERVAL 8 HOUR,COALESCE(?,UTC_TIMESTAMP(6)+INTERVAL 8 HOUR)),
                UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
                [$id, $this->digest($token), $actor['temporary_password_expires_at']],
            );
            if ($actor['status'] === 'PENDING') {
                $this->db->execute('UPDATE admins SET temporary_password_expires_at=NULL,modified=UTC_TIMESTAMP(6)
                    WHERE id=?', [$id]);
            }
            $this->audit($id, 'login');

            return $token;
        });
    }

    /**
     * Fetch only displayable account attributes, within the same authorization transaction.
     *
     * @return array<string,mixed>
     */
    public function screen(string $token, bool $passwordOnly = false): array
    {
        return $this->operation(function () use ($token, $passwordOnly): array {
            $actor = $this->session($token, 'view', $passwordOnly);
            $accounts = [];
            if (!$passwordOnly && $actor['role'] === 'OWNER') {
                $accounts = $this->db->execute('SELECT id,login_id,role,status FROM admins ORDER BY id')
                    ->fetchAll('assoc');
                $this->audit((int)$actor['id'], 'list');
            }

            return [
                'login' => $actor['login_id'], 'role' => $actor['role'],
                'pending' => $actor['status'] === 'PENDING', 'accounts' => $accounts,
            ];
        });
    }

    /**
     * Read management content under the same active administrator session lock.
     *
     * @template T
     * @param \Closure(string):T $read Screen query with the active role.
     * @return T
     */
    public function contentScreen(string $token, Closure $read, bool $touch = true): mixed
    {
        return $this->operation(function () use ($token, $read, $touch) {
            $session = $this->session($token, 'content-view', false, $touch);

            return $read($session['role']);
        });
    }

    /**
     * Authenticate catalog previews without changing session metadata or audit records.
     *
     * @template T
     * @param \Closure():T $read Authorized preview.
     * @return T
     */
    public function catalogPreview(string $token, Closure $read): mixed
    {
        return $this->operation(function () use ($token, $read) {
            $this->session($token, 'content-view', false, touch: false, auditDenial: false);

            return $read();
        });
    }

    /** Authorize the batch and commit its audit with the same writer transaction. */
    public function importOperation(
        string $token,
        string $action,
        Closure $work,
        ?Closure $finish = null,
        ?string $password = null,
        string $targetType = 'import_batch',
        ?Closure $beforeTransaction = null,
        bool $ownerOnly = false,
        bool $reauthenticateOwner = true,
    ): mixed {
        return $this->operation(function () use (
            $token,
            $action,
            $work,
            $password,
            $targetType,
            $ownerOnly,
            $reauthenticateOwner,
        ) {
            if ($ownerOnly || str_starts_with($action, 'catalog-')) {
                // Take the directory lock before account and catalog locks, including global receipt UUIDs.
                $this->lockDirectory();
            }
            $session = $this->session($token, $action, false);
            if ($ownerOnly && $session['role'] !== 'OWNER') {
                $this->deny((int)$session['id'], $action, 403);
            }
            if ($password !== null || ($ownerOnly && $reauthenticateOwner)) {
                $this->verify($session, $password ?? '', $action);
            }
            $actor = (int)$session['id'];
            $this->db->createSavePoint('content_import');
            try {
                $result = $work($actor);
            } catch (AdminDenied $error) {
                $this->db->rollbackSavepoint('content_import');
                $this->audit($actor, $action, result: 'DENIED');
                throw $error;
            }
            $target = is_array($result) ? ($result['id'] ?? null) : null;
            $outcome = is_array($result) ? ($result['status'] ?? null) : null;
            if (is_array($result) && ($result['replayed'] ?? false) === true) {
                return $result;
            }
            $auditContext = str_starts_with($action, 'catalog-') || str_starts_with($action, 'aut-production-');
            $this->audit(
                $actor,
                $action,
                $target,
                in_array($outcome, ['INVALID', 'FAILED'], true) ? 'DENIED' : 'OK',
                reason: $targetType === 'member' || $auditContext
                    ? ($result['reason'] ?? null) : null,
                targetType: $targetType,
                context: $auditContext ? ($result['context'] ?? []) : [],
            );

            return $result;
        }, $finish, $beforeTransaction);
    }

    /**
     * Verify the OWNER once and commit every item decision and audit together.
     *
     * @param ApprovalSelection $selection Verified form entries.
     * @return array<string,mixed>
     */
    public function approvePresentationReceipt(
        string $token,
        string $password,
        PresentationDecisions $decisions,
        int $batch,
        int $cert,
        string $uuid,
        string $reason,
        array $selection,
    ): array {
        return $this->importOperation(
            $token,
            'catalog-batch-approve',
            function (int $actor) use ($decisions, $batch, $cert, $uuid, $reason, $selection): array {
                $result = $decisions->approveReceipt($batch, $cert, $actor, $uuid, $reason, $selection);
                foreach ($result['decisions'] as $decision) {
                    try {
                        $this->audit(
                            $actor,
                            'catalog-draft-approve',
                            $decision['id'],
                            'OK',
                            $reason,
                            'catalog_import_items',
                            $decision['context'] + ['bulk_decision_id' => $uuid],
                        );
                    } catch (PDOException $error) {
                        throw new PresentationApprovalFailure($decision['id'], $error);
                    }
                }

                return $result + ['context' => [
                    'certification_id' => $cert, 'decision_id' => $uuid, 'approved_count' => $result['count'],
                ]];
            },
            password: $password,
            targetType: 'catalog_import_batches',
            ownerOnly: true,
        );
    }

    /**
     * Bind authority, password verification, content mutation and audit to one writer transaction.
     *
     * @param array<string,mixed> $input Submitted form.
     */
    public function changeContent(
        string $token,
        ContentChanges $changes,
        string $screen,
        string $action,
        array $input,
    ): void {
        $this->operation(function () use ($token, $changes, $screen, $action, $input): void {
            $table = ContentChanges::ACTIONS[$screen][$action] ?? null;
            if ($table === null) {
                $this->deny(null, 'content-change', 404);
            }
            $actor = $this->session($token, $action, false);
            $admin = (int)$actor['id'];
            $target = null;
            $reason = $input['reason'] ?? null;
            $reasons = ContentChanges::REASONS + ContentChanges::VERSION_STOPS;
            $reason = is_string($reason) && isset($reasons[$reason]) ? $reason : null;
            try {
                $target = ContentChanges::id($input['target'] ?? null);
                $cert = ContentChanges::id($input['cert'] ?? null);
                $id = ContentChanges::id($input['id'] ?? null);
            } catch (AdminDenied $denied) {
                $this->audit($admin, $action, $target, 'DENIED', $reason, $table);
                throw $denied;
            }
            $password = $input['current'] ?? null;
            $this->verify($actor, is_string($password) ? $password : '', $action, $target, $table, $reason);
            // The outer operation commits denials so that lockouts and rejection audits survive.
            $this->db->createSavePoint('content');
            try {
                $affected = $changes->apply($screen, $action, $cert, $id, $target, $input, $admin);
            } catch (AdminDenied $denied) {
                $this->db->rollbackSavepoint('content');
                $this->audit($admin, $action, $target, 'DENIED', $reason, $table);
                throw $denied;
            }
            $type = $action === 'new-version' ? 'question_versions' : $table;
            $this->audit($admin, $action, $affected, 'OK', $reason, $type, [
                'certification_id' => $cert, 'form_target_id' => $target, 'revision' => $input['revision'],
            ]);
        });
    }

    /** Revoke only the session supplied by this browser. */
    public function logout(string $token): void
    {
        $this->operation(function () use ($token): void {
            $actor = $this->session($token, 'logout', true);
            $this->db->execute('UPDATE admin_sessions SET revoked_at=UTC_TIMESTAMP(6),modified=UTC_TIMESTAMP(6)
                WHERE id=?', [$actor['session_id']]);
            $this->audit((int)$actor['id'], 'logout');
        });
    }

    /** Replace the credential and invalidate even the session used to submit the change. */
    public function change(string $token, string $current, string $password): void
    {
        $this->operation(function () use ($token, $current, $password): void {
            $actor = $this->session($token, 'change', true);
            $id = (int)$actor['id'];
            // A consumed temporary password authenticated this restricted session exactly once.
            if ($actor['status'] !== 'PENDING') {
                $this->verify($actor, $current, 'change');
            }
            if (
                !AdminPassword::allowed($password, $actor['login_id'])
                || AdminPassword::verify($password, $actor['password_hash'])
            ) {
                $this->deny($id, 'change', 422, message: AdminPassword::lengthRequirement()
                    . 'で、推測されにくい別のパスワードを入力してください。');
            }
            $this->db->execute(
                "UPDATE admins SET password_hash=?,status='ACTIVE',password_changed_at=UTC_TIMESTAMP(6),
                temporary_password_expires_at=NULL,locked_until=NULL,modified=UTC_TIMESTAMP(6) WHERE id=?",
                [AdminPassword::hash($password), $id],
            );
            $this->revokeAll($id);
            $this->audit($id, 'change', $id);
        });
    }

    /**
     * Serialize changes to the owner set before checking authority and effective owner count.
     *
     * @return array{temporary?:string,signedOut?:bool}
     */
    public function manage(
        string $token,
        string $password,
        string $action,
        string $login,
        string $role,
        string $reason,
    ): array {
        return $this->operation(function () use ($token, $password, $action, $login, $role, $reason): array {
            if (!in_array($action, ['add', 'reset', 'disable'], true)) {
                $this->deny(null, 'manage', 403);
            }
            $this->lockDirectory();
            $actor = $this->session($token, $action, false);
            $id = (int)$actor['id'];
            if ($actor['role'] !== 'OWNER') {
                $this->deny($id, 'manage', 403);
            }
            if (!isset(self::REASONS[$reason])) {
                $this->deny($id, $action, 422, message: '操作理由を選択してください。');
            }
            $this->verify($actor, $password, $action);
            $target = $this->account($login);
            if ($action === 'add' && !$target && in_array($role, ['OWNER', 'ADMIN'], true)) {
                return ['temporary' => $this->issue($id, $action, $login, $role, reason: $reason)];
            }
            if (!$target || $action === 'add' || $target['status'] === 'DISABLED') {
                $this->deny($id, $action, 409);
            }
            $targetId = (int)$target['id'];
            if ($action === 'reset' && $targetId === $id) {
                $this->deny($id, $action, 403, $targetId);
            }
            if (
                $target['role'] === 'OWNER' && !$this->db->execute(
                    "SELECT id FROM admins WHERE role='OWNER' AND id<>? AND (status='ACTIVE'
                    OR (status='LOCKED' AND locked_until <= UTC_TIMESTAMP(6) AND password_changed_at IS NOT NULL))
                    LIMIT 1 FOR UPDATE",
                    [$targetId],
                )->fetchColumn(0)
            ) {
                $this->deny($id, $action, 409, $targetId, '最後の有効なOWNERは保護されています。');
            }
            if ($action === 'reset') {
                return ['temporary' => $this->issue($id, $action, $login, $target['role'], $targetId, $reason)];
            }
            $this->db->execute("UPDATE admins SET status='DISABLED',temporary_password_expires_at=NULL,
                locked_until=NULL,modified=UTC_TIMESTAMP(6) WHERE id=?", [$targetId]);
            $this->revokeAll($targetId);
            $this->audit($id, $action, $targetId, reason: $reason);

            return ['signedOut' => $id === $targetId];
        });
    }

    /** @return array<string,mixed>|false */
    private function account(string|int $identity): array|false
    {
        if (is_string($identity) && !preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $identity)) {
            return false;
        }
        $column = is_int($identity) ? 'id' : 'login_id';
        $actor = $this->db->execute("SELECT *,temporary_password_expires_at > UTC_TIMESTAMP(6) AS temporary_valid,
            locked_until <= UTC_TIMESTAMP(6) AS unlocked FROM admins WHERE $column=? FOR UPDATE", [$identity])
            ->fetch('assoc');
        if ($actor && $actor['status'] === 'LOCKED' && (int)$actor['unlocked']) {
            $actor['status'] = $actor['password_changed_at'] === null ? 'PENDING' : 'ACTIVE';
            $this->db->execute(
                'UPDATE admins SET status=?,locked_until=NULL,modified=UTC_TIMESTAMP(6) WHERE id=?',
                [$actor['status'], $actor['id']],
            );
        }

        return $actor;
    }

    /** @return array<string,mixed> */
    private function session(
        string $token,
        string $action,
        bool $allowPending,
        bool $touch = true,
        bool $auditDenial = true,
    ): array {
        $hash = $this->digest($token);
        $adminId = (int)$this->db->execute('SELECT admin_id FROM admin_sessions WHERE token_hash=UNHEX(?)', [$hash])
            ->fetchColumn(0);
        $actor = false;
        if ($adminId > 0) {
            // Match the directory lock's primary index before taking the session lock.
            $actor = $touch ? $this->account($adminId)
                : $this->db->execute(
                    'SELECT id,role,status FROM admins WHERE id=? FOR UPDATE',
                    [$adminId],
                )->fetch('assoc');
        }
        $session = $this->db->execute(
            'SELECT id FROM admin_sessions WHERE token_hash=UNHEX(?) AND revoked_at IS NULL
            AND last_accessed_at > UTC_TIMESTAMP(6)-INTERVAL 30 MINUTE AND expires_at > UTC_TIMESTAMP(6) FOR UPDATE',
            [$hash],
        )->fetchColumn(0);
        if (!$actor || !$session || !in_array($actor['status'], ['PENDING', 'ACTIVE'], true)) {
            if (!$auditDenial) {
                throw new AdminDenied(self::DENIED, 401);
            }
            $this->deny(null, $action, 401);
        }
        if (!$allowPending && $actor['status'] !== 'ACTIVE') {
            if (!$auditDenial) {
                throw new AdminDenied('先に仮パスワードを変更してください。', 403);
            }
            $this->deny((int)$actor['id'], $action, 403, message: '先に仮パスワードを変更してください。');
        }
        if ($touch) {
            $this->db->execute('UPDATE admin_sessions SET last_accessed_at=UTC_TIMESTAMP(6),modified=UTC_TIMESTAMP(6)
                WHERE id=?', [$session]);
        }
        $actor['session_id'] = $session;

        return $actor;
    }

    /** @param array<string,mixed> $actor Locked account row. */
    private function verify(
        array $actor,
        string $password,
        string $action,
        ?int $target = null,
        string $type = 'admin',
        ?string $reason = null,
    ): void {
        if (AdminPassword::verify($password, $actor['password_hash'])) {
            return;
        }
        $id = (int)$actor['id'];
        $this->audit($id, 'password_failure', $id, 'FAILED');
        $count = $this->db->execute("SELECT COUNT(*) FROM admin_audit_logs WHERE admin_id=?
            AND action='password_failure'
            AND created > UTC_TIMESTAMP(6)-INTERVAL 15 MINUTE FOR UPDATE", [$id])->fetchColumn(0);
        if ((int)$count >= 5) {
            $this->db->execute("UPDATE admins SET status='LOCKED',locked_until=UTC_TIMESTAMP(6)+INTERVAL 15 MINUTE,
                modified=UTC_TIMESTAMP(6) WHERE id=?", [$id]);
            $this->revokeAll($id);
        }
        $this->audit($id, $action, $target, 'DENIED', $reason, $type);
        throw new AdminDenied(self::DENIED, 401);
    }

    /** Insert or reset an account. The random plaintext is returned only in the immediate response. */
    private function issue(
        ?int $actor,
        string $action,
        string $login,
        string $role,
        ?int $target = null,
        ?string $reason = null,
    ): string {
        if (!preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $login)) {
            $this->deny($actor, $action, 422, message: '管理者IDは半角英数字・ピリオド・ハイフン・下線の1〜64文字です。');
        }
        $temporary = bin2hex(random_bytes(24));
        $hash = AdminPassword::hash($temporary);
        if ($target === null) {
            $this->db->execute(
                "INSERT INTO admins (id,login_id,password_hash,role,status,temporary_password_expires_at,
                created,modified) VALUES (?,?,?,?,'PENDING',UTC_TIMESTAMP(6)+INTERVAL 24 HOUR,
                UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
                [$action === 'init' ? 1 : null, $login, $hash, $role],
            );
            $target = $action === 'init' ? 1 : (int)$this->db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
        } else {
            $this->db->execute("UPDATE admins SET status='PENDING',password_hash=?,password_changed_at=NULL,
                locked_until=NULL,temporary_password_expires_at=UTC_TIMESTAMP(6)+INTERVAL 24 HOUR,
                modified=UTC_TIMESTAMP(6) WHERE id=?", [$hash, $target]);
            $this->revokeAll($target);
        }
        $this->audit($actor, $action, $target, reason: $reason);

        return $temporary;
    }

    /** Acquire the management lock in a consistent order; rows are never physically removed. */
    private function lockDirectory(): void
    {
        $this->db->execute('SELECT id FROM admins FORCE INDEX (PRIMARY) ORDER BY id FOR UPDATE')->fetchAll();
    }

    /** Bind a random token to the external restore generation before looking it up. */
    private function digest(string $token): string
    {
        return hash('sha256', IsolatedRestoreEpoch::effective('admin-session-v1') . ':' . $token);
    }

    /** Invalidate every device in the credential update transaction. */
    private function revokeAll(int $id): void
    {
        $this->db->execute('UPDATE admin_sessions SET revoked_at=UTC_TIMESTAMP(6),modified=UTC_TIMESTAMP(6)
            WHERE admin_id=? AND revoked_at IS NULL', [$id]);
    }

    /**
     * Record controlled actions, internal IDs and the accepted form revision.
     *
     * @param array<string,mixed> $context Verified content scope and persisted outcome.
     */
    private function audit(
        ?int $actor,
        string $action,
        ?int $target = null,
        string $result = 'OK',
        ?string $reason = null,
        string $targetType = 'admin',
        array $context = [],
    ): void {
        $this->db->execute(
            'INSERT INTO admin_audit_logs (admin_id,action,target_type,target_id,result,details,created)
            VALUES (?,?,?,?,?,?,UTC_TIMESTAMP(6))',
            [$actor, $action, $target === null ? null : $targetType, $target, $result,
                $reason === null && $context === [] ? null
                    : json_encode(($reason === null ? [] : ['reason' => $reason]) + $context, JSON_THROW_ON_ERROR)],
        );
    }

    /** Return a safe reason to the caller after committing the rejection record. */
    private function deny(
        ?int $actor,
        string $action,
        int $code,
        ?int $target = null,
        string $message = self::DENIED,
    ): never {
        $this->audit($actor, $action, $target, 'DENIED');
        throw new AdminDenied($message, $code);
    }

    /**
     * Commit audited rejections and lockouts. Storage failures roll back the complete operation.
     *
     * @template T
     * @param \Closure():T $work Authorized operation.
     * @return T
     */
    private function operation(Closure $work, ?Closure $finish = null, ?Closure $beforeTransaction = null): mixed
    {
        $execute = function () use ($work, $finish, $beforeTransaction) {
            if ($beforeTransaction !== null) {
                $beforeTransaction();
            }
            try {
                return $this->db->transactional(static function () use ($work) {
                    try {
                        return $work();
                    } catch (AdminDenied $denied) {
                        return $denied;
                    }
                });
            } finally {
                // Filesystem recovery reads the final DB state while the restore admission gate is held.
                if ($finish !== null) {
                    $finish();
                }
            }
        };
        if (ReleaseMode::guest()) {
            GuestAdmission::requirePermit($this->db);
            $result = $execute();
        } else {
            $result = MemberAdmission::run($this->db, $execute);
        }
        if ($result instanceof AdminDenied) {
            throw $result;
        }

        return $result;
    }
}
