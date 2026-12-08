<?php
declare(strict_types=1);

namespace App\Service\Operations;

use App\Service\Admin\AdminDenied;
use App\Service\Admin\ContentChanges;
use App\Service\Deletion\MemberAdmission;
use App\Service\PublicQuestions;
use App\Service\Release\ReleaseMode;
use Cake\Database\Connection;
use Cake\Utility\Security;
use Cake\Validation\Validation;

final class AdminOperations
{
    public const STATES = ['OPEN' => '未対応', 'CHECKING' => '確認中', 'DONE' => '対応済み', 'DISMISSED' => '対応不要'];
    public const PRIORITIES = ['NORMAL' => '通常', 'HIGH' => '高', 'URGENT' => '緊急'];
    public const ACTIONS = ['suspend' => '利用停止', 'resume' => '利用停止の解除', 'revoke' => '全端末失効'];

    /** Use the administrator transaction writer. */
    public function __construct(private readonly Connection $db, private readonly PublicQuestions $publicQuestions)
    {
    }

    /** @return array<string,mixed> Dashboard aggregates and recent imports. */
    public function dashboard(): array
    {
        $reports = ReleaseMode::guest() ? ''
            : ",(SELECT COUNT(*) FROM question_reports WHERE status='OPEN') AS reports";
        $counts = $this->db->execute("SELECT
            (SELECT COUNT(*) FROM certifications WHERE status='PUBLISHED') AS certifications,
            ((SELECT COUNT(*) FROM question_versions WHERE status='VERIFIED') +
             (SELECT COUNT(*) FROM exam_questions i WHERE i.status='DRAFT' AND
               (SELECT action FROM publication_events p WHERE p.target_type='exam_questions' AND p.target_id=i.id
                AND action IN ('verify-scope','approve-scope','draft-scope') ORDER BY p.id DESC LIMIT 1)
               ='verify-scope')) AS awaiting$reports")->fetch('assoc');
        $examIds = array_map('intval', array_column($this->db->execute(
            "SELECT id FROM exam_versions WHERE status='PUBLISHED'",
        )->fetchAll('num'), 0));
        $questions = [];
        foreach (array_chunk($examIds, 500) as $batch) {
            $query = $this->publicQuestions->forVersions($batch)->select([
                'question' => 'ExamQuestions.question_id', 'version' => 'ExamQuestions.question_version_id',
            ]);
            foreach ($this->publicQuestions->readyRows($query) as $row) {
                $questions[$row['question']] = true;
            }
        }
        $counts['questions'] = count($questions);
        $imports = $this->db->execute('SELECT id,status,created FROM import_batches ORDER BY created DESC,id DESC
            LIMIT 10')->fetchAll('assoc');
        $requests = ReleaseMode::guest() ? []
            : $this->db->execute('SELECT normalized_name,COUNT(*) AS total FROM certification_requests
            GROUP BY normalized_name ORDER BY total DESC,normalized_name')->fetchAll('assoc');

        return compact('counts', 'imports', 'requests');
    }

    /**
     * @param array<string,mixed> $query Search and pagination fields.
     * @return array<string,mixed>
     */
    public function listing(bool $members, array $query): array
    {
        ReleaseMode::requireMember();
        $q = $query['q'] ?? '';
        $state = $query['status'] ?? '';
        $page = ContentChanges::id($query['page'] ?? '1');
        if (
            !is_string($q) || mb_strlen($q) > 255 || !in_array($state, ['', 'ACTIVE', 'SUSPENDED'], true)
            || $page > 1000000
        ) {
            throw new AdminDenied('検索条件を確認してください。', 422);
        }
        $question = isset($query['question']) ? ContentChanges::id($query['question']) : null;
        $offset = ($page - 1) * 50;
        $rows = $members ? $this->db->execute(
            "SELECT id,email,status FROM members WHERE
            (?='' OR CAST(id AS CHAR)=? OR LOCATE(?,email)>0) AND (?='' OR status=?)
            ORDER BY id LIMIT 51 OFFSET $offset",
            [$q, $q, $q, $state, $state],
        )->fetchAll('assoc')
            : $this->db->execute("SELECT r.id,r.question_version_id,r.priority,r.status FROM question_reports r
                JOIN question_versions v ON v.id=r.question_version_id WHERE (? IS NULL OR v.question_id=?)
                ORDER BY r.created DESC,r.id DESC LIMIT 51 OFFSET $offset", [$question, $question])->fetchAll('assoc');

        return compact('q', 'state', 'page', 'question')
            + ['more' => count($rows) > 50, 'rows' => array_slice($rows, 0, 50)];
    }

    /** @return array<string,mixed> Display fields and immutable form revision. */
    public function detail(bool $members, int $id, bool $lock = false): array
    {
        ReleaseMode::requireMember();
        $query = $members ? 'SELECT id,email,status,modified,incarnation_uuid FROM members WHERE id=?'
            : 'SELECT r.*,m.incarnation_uuid,v.version_no,q.code,q.id AS question,q.certification_id AS cert
                FROM question_reports r LEFT JOIN members m ON m.id=r.member_id
                JOIN question_versions v ON v.id=r.question_version_id JOIN questions q ON q.id=v.question_id
                WHERE r.id=?';
        $row = $this->db->execute($query . ($lock ? ' FOR UPDATE' : ''), [$id])->fetch('assoc');
        if (!$row) {
            throw new AdminDenied('対象を確認できません。', 404);
        }
        $row['revision'] = hash('sha256', serialize($row));

        return $row;
    }

    /** @param array<string,mixed> $input Signed form authorizing target selection before acquiring DB locks. */
    public function protectTarget(string $token, string $section, int $id, array $input): void
    {
        ReleaseMode::requireMember();
        $scope = MemberAdmission::current();
        if ($scope === null || !self::validContext($token, $section, $id, $input)) {
            return;
        }
        $query = $section === 'members' ? 'SELECT incarnation_uuid FROM members WHERE id=?'
            : 'SELECT m.incarnation_uuid FROM question_reports r JOIN members m ON m.id=r.member_id WHERE r.id=?';
        $generation = $this->db->execute($query, [$id])->fetchColumn(0);
        if (is_string($generation)) {
            $scope->hold($generation);
        }
    }

    /** Bind the form to its session, operation and target. */
    public static function signature(string $token, string $section, int $id, string $uuid, string $revision): string
    {
        return hash_hmac('sha256', serialize([$token, $section, $id, $uuid, $revision]), Security::getSalt());
    }

    /** @param array<string,mixed> $input Session-bound form fields. */
    private static function validContext(string $token, string $section, int $id, array $input): bool
    {
        $uuid = $input['operation_id'] ?? null;
        $revision = $input['revision'] ?? null;

        return is_string($uuid) && Validation::uuid($uuid) && is_string($revision) && strlen($revision) === 64
            && is_string($input['context'] ?? null)
            && hash_equals(self::signature($token, $section, $id, $uuid, $revision), $input['context']);
    }

    /**
     * @param array<string,mixed> $input Submitted form, under administrator reauthentication.
     * @return array<string,mixed>
     */
    public function change(int $admin, string $token, string $section, int $id, array $input): array
    {
        ReleaseMode::requireMember();
        $uuid = $input['operation_id'] ?? null;
        $revision = $input['revision'] ?? null;
        $action = $input['action'] ?? '';
        $reason = $input['reason'] ?? '';
        $members = $section === 'members';
        if (
            !self::validContext($token, $section, $id, $input)
            || !is_string($reason) || mb_strlen($reason) > 1000 || trim($reason) === ''
            || ($members && (!is_string($action) || !isset(self::ACTIONS[$action])))
        ) {
            throw new AdminDenied('操作対象と理由を確認してください。', 422);
        }
        $priority = $input['priority'] ?? '';
        $status = $input['status'] ?? '';
        if (
            !$members && (!is_string($priority) || !isset(self::PRIORITIES[$priority])
            || !is_string($status) || !isset(self::STATES[$status]))
        ) {
            throw new AdminDenied('優先度と対応状態を確認してください。', 422);
        }
        $row = $this->detail($members, $id, true);
        if ($row['incarnation_uuid'] !== null) {
            MemberAdmission::current()?->authorize($row['incarnation_uuid'], $this->db);
        }
        $hash = hash('sha256', serialize([$section, $id, $revision, $action, $reason, $priority, $status]));
        $prior = $this->db->execute('SELECT HEX(request_hash) FROM operation_receipts WHERE admin_id=?
            AND operation_uuid=?', [$admin, $uuid])->fetchColumn(0);
        if ($prior !== false) {
            if (!hash_equals($hash, strtolower($prior))) {
                throw new AdminDenied('操作IDが使用済みです。', 409);
            }

            return ['id' => $id, 'replayed' => true];
        }
        if ($row['revision'] !== $revision) {
            throw new AdminDenied('最新の状態を確認してください。', 409);
        }
        if ($members) {
            if ($action !== 'revoke') {
                $from = $action === 'suspend' ? 'ACTIVE' : 'SUSPENDED';
                if ($row['status'] !== $from) {
                    throw new AdminDenied('会員状態を確認してください。', 409);
                }
                $this->db->execute(
                    'UPDATE members SET status=?,modified=UTC_TIMESTAMP(6) WHERE id=?',
                    [$action === 'suspend' ? 'SUSPENDED' : 'ACTIVE', $id],
                );
            }
            if ($action !== 'resume') {
                $this->db->execute('UPDATE member_sessions SET revoked_at=UTC_TIMESTAMP(6),modified=UTC_TIMESTAMP(6)
                    WHERE member_id=? AND revoked_at IS NULL', [$id]);
            }
        } else {
            $this->db->execute(
                'UPDATE question_reports SET priority=?,status=?,resolution=?,handled_by=?,
                handled_at=UTC_TIMESTAMP(6),modified=UTC_TIMESTAMP(6) WHERE id=?',
                [$priority, $status, $reason, $admin, $id],
            );
        }
        $this->db->execute(
            "INSERT INTO operation_receipts (admin_id,operation_uuid,operation_type,request_hash,
            result_reference,expires_at,created,modified) VALUES (?,?,?,UNHEX(?),
            JSON_OBJECT('target',CAST(? AS UNSIGNED)),
            UTC_TIMESTAMP(6)+INTERVAL 30 DAY,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
            [$admin, $uuid, $members ? 'MEMBER_MANAGEMENT' : 'REPORT_MANAGEMENT', $hash, $id],
        );

        return ['id' => $id, 'reason' => $members ? $reason : null];
    }
}
