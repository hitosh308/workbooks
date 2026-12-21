<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use App\Service\Admin\QuestionScope;
use App\Service\Question\ExplanationService;
use App\Service\Question\QuestionGroups;
use Cake\Database\Connection;
use Cake\Utility\Text;
use DomainException;

/** Mutations run inside the DEV-015 reauthenticated, audited transaction. */
final class Publication
{
    /** Use the admission-gated connection held by AdminAuth. */
    public function __construct(private Connection $db, private ?AutPublication $aut = null)
    {
    }

    /** @return array<string,mixed> Version history and fixed approval groups. */
    public function dashboard(
        int $beforeReview,
        int $beforeEvent,
        mixed $group,
        ?QuestionScope $scope = null,
        ?int $questionGroup = null,
    ): array {
        $matches = '';
        $params = [$beforeReview];
        if ($scope !== null) {
            $matches = 'AND e.certification_id=? AND (? IS NULL OR e.id=?)';
            array_push($params, $scope->certification, $scope->exam, $scope->exam);
        }
        if ($questionGroup !== null) {
            $matches .= ' AND EXISTS (SELECT 1 FROM question_group_members gm
                WHERE gm.question_group_version_id=? AND gm.question_version_id=r.question_version_id)
                AND NOT EXISTS (SELECT 1 FROM quality_reviews latest
                WHERE latest.question_version_id=r.question_version_id
                AND latest.import_batch_id IS NOT NULL AND latest.id>r.id)';
            $params[] = $questionGroup;
        }
        $ids = $this->db->execute("SELECT r.id, (e.status='DRAFT' OR c.status='DRAFT') AS draft_parent
            FROM quality_reviews r JOIN import_batches b ON b.id=r.import_batch_id
            LEFT JOIN exam_questions i ON i.id=CAST(JSON_UNQUOTE(JSON_EXTRACT(b.validation_result,
                CONCAT('$.reviews.\"',r.id,'\".inclusion_id'))) AS UNSIGNED)
            LEFT JOIN exam_versions e ON e.id=i.exam_version_id
            LEFT JOIN certifications c ON c.id=e.certification_id
            WHERE b.schema_version='review-1.0' AND r.id<? $matches ORDER BY r.id DESC LIMIT 100", $params)
            ->fetchAll('num');
        $reviews = [];
        foreach ($ids as [$id, $draftParent]) {
            $row = $this->record((int)$id, false);
            $row['approval_requires_parent'] = (bool)$draftParent;
            $row['configured'] = self::requiredChecks($row) !== [];
            $row['can_publish_initially'] = $row['status'] === 'VERIFIED' && !$row['record']['scope_only']
                && $row['inclusion_state']['current_version'] === null
                && $this->canPublishInitially((int)$row['question_version_id'], false);
            $row['question_group'] = QuestionGroups::forVersion($this->db, (int)$row['question_version_id']);
            $reviews[] = $row;
        }

        $group = is_string($group) && preg_match('/^[a-f0-9-]{36}$/D', $group) ? $group : null;
        $members = $group === null ? [] : $this->db->execute("SELECT q.code,v.version_no,r.id AS review_id,
            v.id AS version_id,v.status AS version_status,e.id AS exam_id,e.certification_id,
            r.reviewed_at,c.code AS certification,e.code AS exam,LOWER(HEX(a.content_hash)) AS digest,a.reason
            FROM publication_events a JOIN quality_reviews r
            ON r.id=JSON_EXTRACT(IF(JSON_VALID(a.reason),a.reason,NULL),'$.review')
            JOIN question_versions v ON v.id=r.question_version_id JOIN questions q ON q.id=v.question_id
            JOIN exam_questions i ON i.id=JSON_EXTRACT(IF(JSON_VALID(a.reason),a.reason,NULL),'$.inclusion')
            JOIN exam_versions e ON e.id=i.exam_version_id JOIN certifications c ON c.id=e.certification_id
            WHERE a.approval_group_uuid=? AND a.action IN ('approve','approve-scope')
            AND r.import_batch_id IS NOT NULL ORDER BY a.id", [$group])
            ->fetchAll('assoc');

        // A matching set is displayed and published as a whole, including members outside this context.
        foreach ($members as &$member) {
            $member['question_group'] = QuestionGroups::forVersion($this->db, (int)$member['version_id']);
        }
        unset($member);
        if (
            $scope !== null && !array_filter(
                $members,
                static fn(array $member): bool => (int)$member['certification_id'] === $scope->certification
                    && ($scope->exam === null || (int)$member['exam_id'] === $scope->exam),
            )
        ) {
            $members = [];
        }

        $events = $this->db->execute(
            "SELECT e.*, EXISTS (SELECT 1 FROM publication_events a
                WHERE a.approval_group_uuid=e.approval_group_uuid
                AND a.action='adopt-preregistration') AS aut_group
             FROM publication_events e WHERE e.id<? ORDER BY e.id DESC LIMIT 100",
            [$beforeEvent],
        )->fetchAll('assoc');
        $initialBlocked = false;
        foreach ($members as $member) {
            $decision = json_decode($member['reason'], true, flags: JSON_THROW_ON_ERROR);
            if (
                $decision['change'] === 'INITIAL' && $member['version_status'] === 'APPROVED'
                && !$this->canPublishInitially((int)$member['version_id'], false)
            ) {
                $initialBlocked = true;
                break;
            }
        }

        return ['reviews' => $reviews, 'group' => $group, 'members' => $members, 'events' => $events,
            'initialBlocked' => $initialBlocked];
    }

    /** @return array<string,mixed> Stored review, its frozen target and current workflow revision. */
    private function record(int $id, bool $lock, bool $aut = false): array
    {
        $suffix = $lock ? ' FOR UPDATE' : '';
        $fields = 'SELECT r.id,r.question_version_id,r.rule_version,r.result,r.reviewed_at,
            r.model_name,v.status,v.modified,v.change_type,v.change_reason,v.inherits_history,v.predecessor_version_id,
            v.approved_quality_review_id,LOWER(HEX(v.content_hash)) AS hash';
        $row = $aut
            ? $this->db->execute(
                $fields . ",
                JSON_EXTRACT(IF(JSON_VALID(a.reason),a.reason,NULL),'$.record') AS assessment
                FROM quality_reviews r JOIN question_versions v ON v.id=r.question_version_id
                JOIN publication_events a ON a.target_type='question_versions' AND a.target_id=v.id
                    AND a.action='adopt-preregistration'
                    AND JSON_EXTRACT(IF(JSON_VALID(a.reason),a.reason,NULL),'$.review')=r.id
                WHERE r.id=? AND r.review_type=? AND r.import_batch_id IS NULL" . $suffix,
                [$id, AutPublication::TYPE],
            )->fetch('assoc')
            : $this->db->execute($fields . ",JSON_EXTRACT(b.validation_result,?) AS assessment FROM quality_reviews r
                JOIN question_versions v ON v.id=r.question_version_id
                JOIN import_batches b ON b.id=r.import_batch_id WHERE r.id=? AND b.status='COMMITTED'
                AND b.schema_version='review-1.0'" . $suffix, ['$.reviews."' . $id . '"', $id])->fetch('assoc');
        if (!$row) {
            throw new AdminDenied('レビューが見つかりません。', 404);
        }
        $row['record'] = json_decode($row['assessment'], true, flags: JSON_THROW_ON_ERROR);
        if ($aut) {
            $batchRules = [AutQualityRule::BATCH, Aut017Media::RULE, Aut017Groups::RULE];
            $expected = in_array($row['rule_version'], $batchRules, true)
                ? AutPublication::BATCH : AutPublication::CONTRACT;
            AutContentPackage::require(($row['record']['contract'] ?? null) === $expected, '採用契約が一致しません。');
        }
        unset($row['assessment']);
        $row['items'] = $this->db->execute('SELECT
            id,check_code,result,findings,evidence,resolution,resolved_by,resolved_at
            FROM quality_review_items WHERE quality_review_id=? ORDER BY id' . $suffix, [$id])->fetchAll('assoc');
        $row['inclusion_state'] = $this->db->execute(
            "SELECT i.status,i.modified,p.question_version_id AS current_version,v.version_no AS current_no,
            LOWER(HEX(v.content_hash)) AS current_hash FROM exam_questions i
            LEFT JOIN exam_questions p ON p.exam_version_id=i.exam_version_id AND p.question_id=i.question_id
                AND p.status='ACTIVE' LEFT JOIN question_versions v ON v.id=p.question_version_id
            WHERE i.id=?" . $suffix,
            [$row['record']['inclusion_id']],
        )->fetch('assoc');
        $row['revision'] = ImportPackage::digest($row);
        $row['approval_digest'] = ImportPackage::digest(
            array_diff_key($row, array_flip(['revision', 'status', 'modified', 'inclusion_state'])),
        );

        if ($row['record']['scope_only']) {
            $inclusion = $row['inclusion_state']['status'];
            $row['status'] = $inclusion === 'ACTIVE' ? 'PUBLISHED' : $inclusion;
            if ($inclusion === 'DRAFT') {
                $stage = $this->db->execute(
                    "SELECT action FROM publication_events WHERE
                    target_type='exam_questions' AND target_id=? AND action IN ('verify-scope','approve-scope')
                    AND CAST(JSON_UNQUOTE(JSON_EXTRACT(reason,'$.review')) AS UNSIGNED)=?
                    ORDER BY id DESC LIMIT 1" . $suffix,
                    [$row['record']['inclusion_id'], $id],
                )->fetchColumn(0);
                $row['status'] = match ($stage) {
                    'approve-scope' => 'APPROVED', 'verify-scope' => 'VERIFIED',
                    default => $row['result'] === 'FAIL' ? 'REJECTED' : 'REVIEWING',
                };
            }
        }

        return $row;
    }

    /** @param array<string,mixed> $r Review with its immutable inclusion reference. */
    private function currentReview(array $r): bool
    {
        if (!$r['record']['scope_only'] && $r['approved_quality_review_id'] !== null) {
            return (int)$r['approved_quality_review_id'] === (int)$r['id'];
        }
        if ($r['record']['scope_only']) {
            $latest = $this->db->execute(
                "SELECT r.id FROM quality_reviews r
                JOIN import_batches b ON b.id=r.import_batch_id WHERE question_version_id=?
                AND CAST(JSON_UNQUOTE(JSON_EXTRACT(b.validation_result,
                CONCAT('$.reviews.\"',r.id,'\".inclusion_id'))) AS UNSIGNED)=? ORDER BY r.id DESC LIMIT 1 FOR UPDATE",
                [$r['question_version_id'], $r['record']['inclusion_id']],
            )->fetchColumn(0);
        } else {
            $latest = $this->db->execute(
                'SELECT id FROM quality_reviews
                WHERE question_version_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE',
                [$r['question_version_id']],
            )->fetchColumn(0);
        }

        return (int)$latest === (int)$r['id'];
    }

    /**
     * @param array<string,mixed> $input Confirmed selections and human decisions.
     * @return array{id:int,group?:string} Final publication event for the audit and the new approval set, if any.
     */
    public function change(string $action, array $input, int $admin, bool $aut = false): array
    {
        if ($aut) {
            $this->aut ??= new AutPublication($this->db);
            $this->aut->reset();
        }
        $reason = $input['reason'] ?? null;
        if (!is_string($reason) || trim($reason) === '' || mb_strlen($reason) > 500) {
            throw new AdminDenied('操作理由を500文字以内で入力してください。', 422);
        }
        if ($action === 'publish') {
            $this->publishGroup($input['group'] ?? null, $admin, $reason);

            return ['id' => (int)$this->db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0)];
        }
        if (in_array($action, ['stop-group', 'stop-shared-material', 'stop-shared-image'], true)) {
            return $this->stopGroup($action, $input, $admin, $reason);
        }
        $selected = $input['selected'] ?? [];
        if (!is_array($selected) || !$selected || count($selected) > 100) {
            throw new AdminDenied('操作対象を選択してください。', 422);
        }
        $group = Text::uuid();
        $records = [];
        foreach ($selected as $id) {
            if (!is_scalar($id) || !ctype_digit((string)$id)) {
                throw new AdminDenied('レビューIDを確認してください。', 422);
            }
            $r = $this->record((int)$id, true, $aut);
            if (!$this->currentReview($r) || $r['revision'] !== ($input['revision'][$id] ?? null)) {
                throw new AdminDenied('レビューまたは状態が変更されました。再確認してください。', 409);
            }
            if (isset($records[(int)$id])) {
                throw new AdminDenied('同じレビューは一度だけ選択してください。', 422);
            }
            $records[(int)$id] = $r;
        }
        $questionGroups = $action === 'approve' ? $this->completeGroups($records, 'DRAFT') : [];
        foreach ($records as $id => $r) {
            $from = $r['status'];
            $meta = ['reason' => $reason, 'review' => (int)$id];
            if (in_array($action, ['resolve', 'accept-warn'], true) && $from === 'REVIEWING') {
                $item = $input['item'][$id] ?? null;
                $result = $this->db->execute("UPDATE quality_review_items SET resolution=?,resolved_by=?,
                    resolved_at=UTC_TIMESTAMP(6),modified=UTC_TIMESTAMP(6) WHERE quality_review_id=? AND id=?
                    AND result='WARN' AND resolved_at IS NULL", [$reason, $admin, $id, is_scalar($item) ? $item : 0]);
                if ($result->rowCount() !== 1) {
                    throw new AdminDenied('未処理の警告を選択してください。', 409);
                }
                $this->transition($r, $action, $from, $admin, null, $meta + ['item' => $item]);
            } elseif ($action === 'verify' && $from === 'REVIEWING') {
                $this->eligible($r);
                $this->transition($r, $action, 'VERIFIED', $admin, null, $meta);
            } elseif ($action === 'approve' && $from === 'VERIFIED') {
                $this->approve($r, $input, $admin, $group, $meta);
            } elseif (
                $action === 'draft' && !$r['record']['scope_only']
                && in_array($from, ['REJECTED', 'REVIEWING', 'VERIFIED'], true)
            ) {
                $this->transition($r, $action, 'DRAFT', $admin, null, $meta);
            } elseif ($action === 'archive' && !$r['record']['scope_only'] && $from === 'SUSPENDED') {
                $this->db->execute(
                    'UPDATE question_versions SET content_hidden=1 WHERE id=?',
                    [$r['question_version_id']],
                );
                $this->transition($r, $action, 'ARCHIVED', $admin, null, $meta);
            } elseif ($action === 'republish' && in_array($from, ['PUBLISHED', 'SUSPENDED'], true)) {
                ($this->aut ??= new AutPublication($this->db))->requireVersionOpen((int)$r['question_version_id']);
                $t = $this->eligible($r, true);
                $approval = $this->db->execute(
                    "SELECT reason,approval_group_uuid FROM publication_events
                    WHERE target_type=? AND target_id=? AND action=?
                    AND content_hash=UNHEX(?) ORDER BY id DESC LIMIT 1 FOR SHARE",
                    $r['record']['scope_only']
                        ? ['exam_questions', $t['inclusion'], 'approve-scope', $t['digest']]
                        : ['question_versions', $t['id'], 'approve', $t['digest']],
                )->fetch('assoc');
                $fixed = $approval ? json_decode($approval['reason'], true, flags: JSON_THROW_ON_ERROR) : [];
                if (
                    ($fixed['review'] ?? null) !== (int)$id
                    || ($t['active'] !== null && $t['active']['id'] !== $t['inclusion'])
                    || ($from === 'PUBLISHED' && $t['inclusion_status'] !== 'SUSPENDED')
                    || $t['question_status'] !== 'PUBLISHED' || $t['exam_status'] !== 'PUBLISHED'
                    || $t['cert_status'] !== 'PUBLISHED'
                    || $r['approval_digest'] !== ($fixed['approval_digest'] ?? null)
                    || $t['rules_hash'] !== ($fixed['rules_hash'] ?? null)
                ) {
                    throw new AdminDenied('停止前の採用版・収録を確認してください。', 409);
                }
                if ($t['inclusion_status'] === 'SUSPENDED') {
                    $stop = $this->db->execute("SELECT previous_status FROM publication_events WHERE
                        target_type='exam_questions' AND target_id=? AND action='stop-inclusion'
                        ORDER BY id DESC LIMIT 1 FOR SHARE", [$t['inclusion']])->fetchColumn(0);
                    if ($stop !== 'ACTIVE' || $t['active'] !== null) {
                        throw new AdminDenied('停止前の有効収録を確認してください。', 409);
                    }
                    $this->db->execute("UPDATE exam_questions SET status='ACTIVE',modified=UTC_TIMESTAMP(6)
                        WHERE id=?", [$t['inclusion']]);
                    $this->inclusionEvent(
                        $t['inclusion'],
                        'SUSPENDED',
                        'ACTIVE',
                        $admin,
                        $approval['approval_group_uuid'],
                        $t['digest'],
                        $reason,
                    );
                }
                $this->transition($r, $action, 'PUBLISHED', $admin, $approval['approval_group_uuid'], $meta);
            } else {
                throw new AdminDenied('許可されていない状態遷移です。', 409);
            }
        }

        foreach ($questionGroups as $questionGroup) {
            $this->setGroupStatus($questionGroup, 'APPROVED', 'approve-group', $admin, $group, $reason);
        }

        return ['id' => (int)$this->db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0)]
            + ($action === 'approve' ? ['group' => $group] : []);
    }

    /**
     * Adopt, verify, approve and publish precisely the selected AUT-005 versions.
     *
     * @param array<string,mixed> $input Selections with the displayed revision and owner's decisions.
     * @return array{id:int,group:string}
     */
    public function approveAut(array $input, int $admin, ?QuestionScope $scope = null): array
    {
        $aut = $this->aut ??= new AutPublication($this->db);
        $aut->reset();
        $targets = $aut->select($input, $scope);
        $selected = [];
        foreach ($targets as $version => [$target]) {
            $selected[] = ['question_version_id' => $version, 'record' => ['inclusion_id' => $target['inclusion']]];
            if (
                in_array('DRAFT', [$target['cert_status'], $target['exam_status']], true)
                && ($input['parents'][$version] ?? null) !== '1'
            ) {
                throw new AdminDenied('下書きの資格・試験版を初公開するか確認してください。', 409);
            }
        }
        $questionGroups = $this->completeGroups($selected, 'DRAFT');
        $group = Text::uuid();
        foreach ($targets as $version => [$target, $basis, $review]) {
            $prior = $target['active']['question_version_id'] ?? null;
            $change = $prior === null ? 'INITIAL' : $target['change_type'];
            $inherit = $prior === null ? '0' : $input['inherit'][$version] ?? null;
            $parents = $input['parents'][$version] ?? null;
            if (
                ($prior !== null && ($input['replace'][$version] ?? null) !== '1')
                || !in_array($inherit, $change === 'MINOR' ? ['0', '1'] : ['0'], true)
            ) {
                throw new AdminDenied('画面に表示された置換前版・修正区分・履歴継承を確認してください。', 409);
            }
            unset($basis['revision']);
            $model = $review['reviewer']['model_name'];
            $this->db->execute(
                "INSERT INTO quality_reviews (question_version_id,review_type,model_name,rule_version,
                 content_hash,reviewed_at,result,created) VALUES (?,?,?,?,UNHEX(?),?,'PASS',UTC_TIMESTAMP(6))",
                [$version, AutPublication::TYPE, $model === null ? null : mb_substr($model, 0, 255),
                    $basis['rule_version'], $basis['content_hash'],
                    AutContentPackage::instant($review['reviewed_at'])->format('Y-m-d H:i:s.u')],
            );
            $id = (int)$this->db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
            foreach ($review['checks'] as $check) {
                $this->db->execute(
                    'INSERT INTO quality_review_items
                    (quality_review_id,check_code,result,findings,evidence,resolution,created,modified)
                    VALUES (?,?,?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
                    [$id, $check['check_code'], $check['result'], $check['findings'],
                        json_encode($check['evidence'], JSON_THROW_ON_ERROR),
                        $check['result'] === 'N/A' ? $check['reason'] : null],
                );
            }
            $meta = ['reason' => AutPublication::REASON, 'review' => $id, 'inclusion' => $basis['inclusion_id']];
            $this->transition(
                ['question_version_id' => $version, 'record' => $basis,
                    'status' => 'DRAFT', 'hash' => $target['digest']],
                'adopt-preregistration',
                'REVIEWING',
                $admin,
                $group,
                $meta + ['record' => $basis],
            );
            $row = $this->record($id, true, true);
            $this->eligible($row);
            $this->transition($row, 'verify', 'VERIFIED', $admin, $group, $meta);
            $this->approve($this->record($id, true, true), [
                'prior' => [$id => (string)($prior ?? 0)], 'change' => [$id => $change],
                'inherit' => [$id => $inherit], 'parents' => [$id => $parents],
            ], $admin, $group, $meta);
        }
        foreach ($questionGroups as $questionGroup) {
            $this->setGroupStatus($questionGroup, 'APPROVED', 'approve-group', $admin, $group, AutPublication::REASON);
        }
        $this->publishGroup($group, $admin, AutPublication::REASON, true);

        return ['id' => (int)$this->db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0), 'group' => $group];
    }

    /**
     * A normal stop can use the same republish operation and its reason requirement.
     *
     * @return array{id:int,revision:string}|null
     */
    public function autMaintenance(int $id): ?array
    {
        try {
            $review = $this->record($id, false, true);
        } catch (AdminDenied) {
            return null;
        }

        return ['id' => $id, 'revision' => $review['revision']];
    }

    /** @return array<string,mixed>|null Fixed result of a successful automatic-content approval set. */
    public function autResult(mixed $group): ?array
    {
        if (!is_string($group) || !preg_match('/\A[a-f0-9-]{36}\z/', $group)) {
            return null;
        }
        $rows = $this->db->execute(
            "SELECT p.admin_id,p.created,a.reason,c.id AS cert_id,e.id AS exam_id,
                    c.name AS certification,e.name AS exam FROM publication_events a
             JOIN publication_events p ON p.approval_group_uuid=a.approval_group_uuid
                 AND p.target_id=a.target_id AND p.target_type='question_versions' AND p.action='publish'
             LEFT JOIN exam_questions i ON i.id=JSON_EXTRACT(IF(JSON_VALID(a.reason),a.reason,NULL),'$.inclusion')
             LEFT JOIN exam_versions e ON e.id=i.exam_version_id LEFT JOIN certifications c ON c.id=e.certification_id
             WHERE a.approval_group_uuid=? AND a.action='adopt-preregistration' ORDER BY a.id",
            [$group],
        )->fetchAll('assoc');
        if (!$rows) {
            return null;
        }
        $initial = $this->db->execute(
            "SELECT target_type,target_id FROM publication_events WHERE approval_group_uuid=?
            AND action='publish' AND previous_status='DRAFT' AND new_status='PUBLISHED'
            AND target_type IN ('certifications','exam_versions')",
            [$group],
        )->fetchAll('assoc');
        $opened = [];
        foreach ($initial as $event) {
            $opened[$event['target_type']][$event['target_id']] = true;
        }
        $members = $summary = [];
        foreach ($rows as $row) {
            $adoption = json_decode($row['reason'], true, flags: JSON_THROW_ON_ERROR);
            $record = $adoption['record'];
            $target = $row['exam_id'] ?? $record['certification'] . '/' . $record['exam'];
            $summary[$target] ??= [
                'certification' => $row['certification'] ?? $record['certification'],
                'exam' => $row['exam'] ?? $record['exam'],
                'count' => 0,
                'certOpened' => isset($opened['certifications'][$row['cert_id']]),
                'examOpened' => isset($opened['exam_versions'][$row['exam_id']]),
            ];
            $summary[$target]['count']++;
            $members[] = ['review' => $adoption['review'], 'code' => $record['question_code'],
                'version' => $record['version_no'], 'inclusion' => $record['inclusion_id']];
        }

        $first = json_decode($rows[0]['reason'], true, flags: JSON_THROW_ON_ERROR);

        return [
            'group' => $group, 'admin' => $rows[0]['admin_id'], 'result' => $first['record']['registration_result_id'],
            'created' => $rows[0]['created'], 'members' => $members, 'summary' => array_values($summary),
        ];
    }

    /** An initial publication requires the latest revision of a question with no publication history. */
    public function canPublishInitially(int $version, bool $lock): bool
    {
        // Writers already hold the parent question lock used by both registration and publication.
        $readLock = $lock ? ' FOR SHARE' : '';

        return (bool)$this->db->execute(
            "SELECT v.id FROM question_versions v
            JOIN questions q ON q.id=v.question_id
            LEFT JOIN question_versions p ON p.id=v.predecessor_version_id AND p.question_id=v.question_id
            WHERE v.id=? AND q.status='DRAFT'
            AND ((v.version_no=1 AND v.predecessor_version_id IS NULL)
                OR (p.version_no+1=v.version_no AND v.change_type IN ('MINOR','SCORING')
                    AND TRIM(v.change_reason)<>''))
            AND NOT EXISTS (SELECT 1 FROM question_versions other WHERE other.question_id=q.id
                AND (other.version_no>v.version_no OR other.status IN ('PUBLISHED','SUSPENDED','ARCHIVED')
                    OR EXISTS (SELECT 1 FROM publication_events e
                        WHERE e.target_type='question_versions' AND e.target_id=other.id
                        AND e.action IN ('publish','republish')$readLock))$readLock)
            AND NOT EXISTS (SELECT 1 FROM exam_questions i WHERE i.question_id=q.id
                AND i.status IN ('ACTIVE','SUPERSEDED','SUSPENDED')$readLock)$readLock",
            [$version],
        )->fetchColumn(0);
    }

    /**
     * @param array<string,mixed> $r Locked review.
     * @param array<string,mixed> $input Decisions for the selected versions.
     * @param array<string,mixed> $meta Audit details.
     */
    private function approve(array $r, array $input, int $admin, string $group, array $meta): void
    {
        $id = (int)$r['id'];
        $t = $this->eligible($r);
        $parents = [$t['cert_status'], $t['exam_status']];
        if (in_array('DRAFT', $parents, true) && ($input['parents'][$id] ?? null) !== '1') {
            throw new AdminDenied('下書きの資格・試験版を初公開するか確認してください。', 409);
        }
        $prior = (int)($t['active']['question_version_id'] ?? 0);
        $change = $input['change'][$id] ?? null;
        $inherit = $input['inherit'][$id] ?? null;
        if ($r['record']['scope_only']) {
            if ($prior !== 0 || $change !== 'ADD' || $inherit !== '0' || ($input['prior'][$id] ?? null) !== '0') {
                throw new AdminDenied('既存の有効版を置換せず、別試験版へ収録することを確認してください。', 409);
            }
            $approved = $r;
        } else {
            if (
                (string)$prior !== ($input['prior'][$id] ?? null)
                || !in_array($change, $prior ? ['MINOR', 'SCORING'] : ['INITIAL'], true)
                || !in_array($inherit, $change === 'MINOR' ? ['0', '1'] : ['0'], true)
                || ($prior && ($prior !== (int)$t['predecessor_version_id'] || !$this->db->execute(
                    'SELECT id FROM question_versions WHERE id=? AND question_id=? AND version_no<? FOR SHARE',
                    [$prior, $t['question_id'], $t['version_no']],
                )->fetch()))
            ) {
                throw new AdminDenied('実際の置換前版・修正区分・継承判断を確認してください。', 409);
            }
            if ($prior === 0 && !$this->canPublishInitially((int)$t['id'], true)) {
                throw new AdminDenied('初公開には、公開履歴のない問題の最新版を選択してください。', 409);
            }
            if (isset($t['group_id']) && $prior && $r['change_type'] === 'SCORING' && $change !== 'SCORING') {
                throw new AdminDenied('採点に影響する大問・小問の改訂は履歴を継承できません。', 409);
            }
            $changeType = $prior ? $change : null;
            if ($prior === 0 && $r['predecessor_version_id'] !== null) {
                $changeType = $r['change_type'];
                $meta['production_revision'] = [
                    'predecessor_version_id' => (int)$r['predecessor_version_id'],
                    'change_type' => $changeType,
                    'change_reason' => $r['change_reason'],
                ];
            }
            $this->db->execute(
                "UPDATE question_versions SET approved_quality_review_id=?,change_type=?,inherits_history=?,
                status='APPROVED',modified=UTC_TIMESTAMP(6) WHERE id=?",
                [$id, $changeType, $inherit, $t['id']],
            );
            $approved = $this->record($id, true, isset($r['record']['contract']));
        }
        $meta += ['approval_digest' => $approved['approval_digest'], 'active' => $t['active'],
            'inclusion' => $t['inclusion'],
            'parents' => $parents, 'rules_hash' => $t['rules_hash'], 'change' => $change, 'inherit' => $inherit,
            'revision' => $approved['revision']];
        $this->event($r, 'approve', 'APPROVED', $admin, $group, $meta);
    }

    /** Publish only the members recorded in this approval group. */
    private function publishGroup(mixed $group, int $admin, string $reason, bool $aut = false): void
    {
        $events = is_string($group) ? $this->db->execute("SELECT * FROM publication_events
            WHERE approval_group_uuid=? AND action IN ('approve','approve-scope') ORDER BY id FOR UPDATE", [$group])
            ->fetchAll('assoc') : [];
        if (!$events) {
            throw new AdminDenied('承認済みセットを選択してください。', 409);
        }
        $targets = [];
        $records = [];
        foreach ($events as $event) {
            $fixed = json_decode($event['reason'], true, flags: JSON_THROW_ON_ERROR);
            $r = $this->record($fixed['review'], true, $aut);
            ($this->aut ??= new AutPublication($this->db))->requireVersionOpen((int)$r['question_version_id']);
            if (
                $r['status'] !== 'APPROVED' || $r['revision'] !== $fixed['revision'] || !$this->currentReview($r)
                || $event['content_hash'] !== hex2bin($r['hash'])
            ) {
                throw new AdminDenied('承認対象または状態が変更されました。', 409);
            }
            $target = $this->eligible($r);
            if ($fixed['change'] === 'INITIAL' && !$this->canPublishInitially((int)$target['id'], true)) {
                throw new AdminDenied('承認後に問題の最新版または公開履歴が変更されました。', 409);
            }
            if (
                $target['active'] !== $fixed['active']
                || $target['rules_hash'] !== $fixed['rules_hash']
            ) {
                throw new AdminDenied('承認時の収録・採用レビューが一致しません。', 409);
            }
            if ($fixed['parents'] !== [$target['cert_status'], $target['exam_status']]) {
                throw new AdminDenied('承認後に資格・試験版の状態が変更されました。', 409);
            }
            $slot = $target['exam'] . '/' . $target['question_id'];
            if (isset($targets[$slot])) {
                throw new AdminDenied('同じ試験版の収録を一度に二重置換できません。', 409);
            }
            $targets[$slot] = [$r, $target, $event['id']];
            $records[] = $r;
        }
        $questionGroups = $this->completeGroups($records, 'APPROVED');
        foreach ($questionGroups as $questionGroup) {
            $matches = $this->db->execute("SELECT COUNT(*) FROM publication_events
                WHERE target_type='question_group_versions' AND target_id=? AND approval_group_uuid=?
                AND action='approve-group'", [$questionGroup['id'], $group])->fetchColumn(0);
            if ((int)$matches !== 1) {
                throw new AdminDenied('大問の承認セットが一致しません。', 409);
            }
        }
        foreach ($targets as [$r, $target, $approval]) {
            foreach (['certifications' => 'certification_id', 'exam_versions' => 'exam'] as $table => $key) {
                $updated = $this->db->execute("UPDATE $table SET status='PUBLISHED',modified=UTC_TIMESTAMP(6)
                    WHERE id=? AND status='DRAFT'", [$target[$key]]);
                if ($updated->rowCount()) {
                    $this->db->execute(
                        "INSERT INTO publication_events (target_type,target_id,action,previous_status,
                        new_status,admin_id,approval_group_uuid,reason,created)
                        VALUES (?,?,'publish','DRAFT','PUBLISHED',?,?,?,UTC_TIMESTAMP(6))",
                        [$table, $target[$key], $admin, $group, $reason],
                    );
                }
            }
            if ($target['active']) {
                $this->db->execute("UPDATE exam_questions SET status='SUPERSEDED',modified=UTC_TIMESTAMP(6)
                    WHERE id=?", [$target['active']['id']]);
                $this->inclusionEvent(
                    $target['active']['id'],
                    'ACTIVE',
                    'SUPERSEDED',
                    $admin,
                    $group,
                    $target['active']['hash'],
                    $reason,
                );
            }
            $this->db->execute("UPDATE exam_questions SET status='ACTIVE',suitability_verified_at=?,
                modified=UTC_TIMESTAMP(6)
                WHERE id=?", [$r['reviewed_at'], $target['inclusion']]);
            $this->inclusionEvent($target['inclusion'], 'DRAFT', 'ACTIVE', $admin, $group, $target['digest'], $reason);
            if ($r['record']['scope_only']) {
                $this->event($r, 'publish', 'PUBLISHED', $admin, $group, [
                    'reason' => $reason, 'approval' => $approval,
                ]);
                continue;
            }
            $this->db->execute(
                "UPDATE questions SET status='PUBLISHED',modified=UTC_TIMESTAMP(6) WHERE id=?",
                [$target['question_id']],
            );
            $this->db->execute(
                "UPDATE media_assets m JOIN question_version_media l ON l.media_asset_id=m.id
                SET m.status='PUBLISHED',m.modified=UTC_TIMESTAMP(6)
                WHERE l.question_version_id=? AND m.status='DRAFT'",
                [$r['question_version_id']],
            );
            $this->transition(
                $r,
                'publish',
                'PUBLISHED',
                $admin,
                $group,
                ['reason' => $reason, 'approval' => $approval],
            );
        }
        foreach ($questionGroups as $questionGroup) {
            $older = $this->db->execute("SELECT * FROM question_group_versions WHERE exam_version_id=? AND code=?
                AND version_no<? AND status='PUBLISHED' FOR UPDATE", [
                $questionGroup['exam_version_id'], $questionGroup['code'], $questionGroup['version_no'],
            ])->fetchAll('assoc');
            foreach ($older as $previousGroup) {
                $this->setGroupStatus($previousGroup, 'SUPERSEDED', 'supersede-group', $admin, $group, $reason);
            }
            $this->db->execute("UPDATE media_assets a JOIN question_group_media m ON m.media_asset_id=a.id
                SET a.status='PUBLISHED',a.modified=UTC_TIMESTAMP(6)
                WHERE m.question_group_version_id=? AND a.status='DRAFT'", [$questionGroup['id']]);
            $this->setGroupStatus($questionGroup, 'PUBLISHED', 'publish-group', $admin, $group, $reason);
        }
    }

    /**
     * A selection may contain independent questions and several groups, each in its entirety.
     *
     * @param array<int,array<string,mixed>> $records Selected reviews.
     * @param string $status Required group state.
     * @return array<int,array<string,mixed>>
     */
    private function completeGroups(array $records, string $status): array
    {
        $groups = $selected = [];
        foreach ($records as $record) {
            $version = (int)$record['question_version_id'];
            $group = QuestionGroups::forVersion($this->db, $version, true);
            if ($group !== null) {
                if ((int)$group['exam_question_id'] !== (int)$record['record']['inclusion_id']) {
                    throw new AdminDenied('大問の収録先が承認対象と一致しません。', 409);
                }
                $id = (int)$group['id'];
                $groups[$id] = $group;
                $selected[$id][] = $version;
            }
        }
        $versions = [];
        foreach ($groups as $id => $group) {
            $key = $group['exam_version_id'] . '/' . strtolower($group['code']);
            $members = QuestionGroups::members($this->db, $id, true);
            if (
                isset($versions[$key]) || $group['status'] !== $status
                || count($members) !== (int)$group['member_count']
                || array_map('intval', array_column($members, 'position')) !== range(1, (int)$group['member_count'])
                || array_diff(array_column($members, 'question_version_id'), $selected[$id])
                || count($members) !== count($selected[$id])
                || $this->db->execute("SELECT id FROM question_group_versions WHERE exam_version_id=? AND code=?
                    AND version_no>? AND status IN ('APPROVED','PUBLISHED','SUPERSEDED','SUSPENDED')
                    LIMIT 1 FOR UPDATE", [$group['exam_version_id'], $group['code'], $group['version_no']])->fetch()
            ) {
                throw new AdminDenied('大問ごとに一つの版を選び、その全小問を選択してください。', 409);
            }
            $versions[$key] = true;
        }

        return $groups;
    }

    /** @param array<string,mixed> $group Locked group version. */
    private function setGroupStatus(
        array $group,
        string $status,
        string $action,
        int $admin,
        ?string $approval,
        string $reason,
    ): void {
        $this->db->execute(
            'UPDATE question_group_versions SET status=?,modified=UTC_TIMESTAMP(6) WHERE id=?',
            [$status, $group['id']],
        );
        $this->db->execute(
            "INSERT INTO publication_events (target_type,target_id,action,previous_status,
            new_status,admin_id,approval_group_uuid,reason,created)
            VALUES ('question_group_versions',?,?,?,?,?,?,?,UTC_TIMESTAMP(6))",
            [$group['id'], $action, $group['status'], $status, $admin, $approval, $reason],
        );
    }

    /**
     * Stop a group or its shared material through the reauthenticated publication operation.
     *
     * @param array<string,mixed> $input Stop form.
     * @return array{id:int}
     */
    private function stopGroup(string $action, array $input, int $admin, string $reason): array
    {
        $id = filter_var($input['group_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $group = $id ? $this->db->execute('SELECT * FROM question_group_versions WHERE id=? FOR UPDATE', [$id])
            ->fetch('assoc') : false;
        if (!$group || ($input['group_modified'] ?? null) !== $group['modified']) {
            throw new AdminDenied('停止する大問を再確認してください。', 409);
        }
        if ($action === 'stop-shared-image') {
            $mediaCode = $input['media_code'] ?? null;
            if (!is_string($mediaCode) || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/', $mediaCode)) {
                throw new AdminDenied('停止する共通画像を確認してください。', 422);
            }
            $asset = $this->db->execute("SELECT a.id FROM question_group_media m JOIN media_assets a
                ON a.id=m.media_asset_id WHERE m.question_group_version_id=? AND a.code=?
                AND a.status='PUBLISHED' FOR UPDATE", [$id, $mediaCode])->fetch('assoc');
            if (!$asset) {
                throw new AdminDenied('停止する共通画像を確認してください。', 409);
            }
            $this->db->execute('SELECT g.id FROM question_group_versions g
                JOIN question_group_media m ON m.question_group_version_id=g.id
                WHERE m.media_asset_id=? ORDER BY g.id FOR UPDATE', [$asset['id']])->fetchAll('num');
            $this->db->execute(
                "UPDATE media_assets SET status='SUSPENDED',modified=UTC_TIMESTAMP(6) WHERE id=?",
                [$asset['id']],
            );
            $this->db->execute(
                "INSERT INTO publication_events (target_type,target_id,action,previous_status,
                new_status,admin_id,reason,created)
                VALUES ('media_assets',?,'stop-shared-image','PUBLISHED','SUSPENDED',?,?,UTC_TIMESTAMP(6))",
                [$asset['id'], $admin, $reason],
            );
        } else {
            $invalidate = ($input['invalidate'] ?? null) === '1';
            if (
                !in_array($group['status'], $invalidate ? ['PUBLISHED', 'SUPERSEDED', 'SUSPENDED']
                : ['PUBLISHED', 'SUPERSEDED'], true)
            ) {
                throw new AdminDenied('現在の状態では大問を停止できません。', 409);
            }
            if ($invalidate) {
                $this->db->execute('UPDATE question_versions v
                    JOIN question_group_members m ON m.question_version_id=v.id
                    SET v.score_invalidated_at=UTC_TIMESTAMP(6),v.content_hidden=1,v.modified=UTC_TIMESTAMP(6)
                    WHERE m.question_group_version_id=? AND v.score_invalidated_at IS NULL', [$id]);
            }
            $this->setGroupStatus($group, 'SUSPENDED', $action, $admin, null, $reason);
        }

        return ['id' => (int)$this->db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0)];
    }

    /** Record the previous and new status of the actual fixed inclusion. */
    private function inclusionEvent(
        int $id,
        string $from,
        string $to,
        int $admin,
        string $group,
        string $hash,
        string $reason,
    ): void {
        $this->db->execute(
            "INSERT INTO publication_events (target_type,target_id,action,previous_status,new_status,
            admin_id,approval_group_uuid,content_hash,reason,created)
            VALUES ('exam_questions',?,'switch-inclusion',?,?,?,?,UNHEX(?),?,UTC_TIMESTAMP(6))",
            [$id, $from, $to, $admin, $group, $hash, $reason],
        );
    }

    /**
     * Resolve the trusted rule for the target exam independently of the uploader's choice.
     *
     * @param array<string,mixed> $review Version-bound review metadata.
     * @return list<string>
     */
    private static function requiredChecks(array $review): array
    {
        $rules = json_decode((string)getenv('QUALITY_APPROVED_RULES'), true);
        $record = $review['record'];
        $rule = $rules[$record['certification']][$record['exam']] ?? null;
        $required = $rule['required_checks'] ?? null;
        if (
            ($rule['version'] ?? null) !== $review['rule_version']
            || in_array($review['rule_version'], AutQualityRule::NON_MANUAL_VERSIONS, true)
            || !is_array($required)
            || !array_is_list($required)
        ) {
            return [];
        }
        foreach ($required as $code) {
            if (!is_string($code) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $code)) {
                return [];
            }
        }
        if (
            $review['rule_version'] === Cnt122QualityRule::VERSION
            && (!Cnt122QualityRule::matches($record['certification'], $record['exam'], $required)
            || !Cnt122QualityRule::matchesWebEnvironment($record['environment'] ?? null))
        ) {
            return [];
        }

        return $required;
    }

    /**
     * @param array<string,mixed> $r Locked review with stored assessment.
     * @return array<string,mixed> Locked inclusion and version.
     */
    private function eligible(array $r, bool $resuming = false): array
    {
        $record = $r['record'];
        $batch = ($record['contract'] ?? null) === AutPublication::BATCH;
        $aut = $batch || ($record['contract'] ?? null) === AutPublication::CONTRACT;
        $t = $aut
            ? ($this->aut ?? new AutPublication($this->db))->recheck($r, $resuming)
            : ReviewTarget::inspect($this->db, $record);
        $required = $aut
            ? ($batch ? Aut017Media::checks(!empty($record['media_hashes'])) : Cnt122QualityRule::CHECKS)
            : self::requiredChecks($r);
        if (!$required) {
            throw new AdminDenied('承認済みの評価基準・必須項目が未設定です。', 409);
        }
        if (
            $record['scope_hash'] !== $t['scope_hash'] || (!$batch && $record['score'] < 90) || $record['major_defects']
            || !in_array($t['exam_status'], ['DRAFT', 'PUBLISHED'], true)
            || !in_array($t['cert_status'], ['DRAFT', 'PUBLISHED'], true)
            || !in_array($t['question_status'], ['DRAFT', 'PUBLISHED'], true)
            || !in_array($t['inclusion_status'], $resuming ? ['ACTIVE', 'SUSPENDED'] : ['DRAFT'], true)
        ) {
            throw new AdminDenied('品質基準・根拠・収録先の状態を確認してください。', 409);
        }
        if (isset($t['group_id'])) {
            $shared = array_column($r['items'], 'result', 'check_code')['SHARED_MATERIAL'] ?? null;
            if (!in_array($shared, ['PASS', 'WARN'], true)) {
                throw new AdminDenied('全小問について共通資料の品質・権利を検証してください。', 409);
            }
            $groupChecks = ($record['rule_version'] ?? null) === Aut017Groups::RULE
                ? Aut017Groups::CHECKS : [Aut017Groups::CHECK];
            $required = array_values(array_unique([...$required, ...$groupChecks]));
        }
        if ($record['scope_only']) {
            $ready = (new ExplanationService($this->db))->ready([(int)$t['id']], true);
            if ($t['status'] !== 'PUBLISHED' || !$ready || (!$resuming && $t['active'] !== null)) {
                throw new AdminDenied('既存の公開版と追加収録先を確認してください。', 409);
            }
        } elseif (
            $t['status'] !== 'PUBLISHED' && $this->db->execute(
                "SELECT id FROM exam_questions
            WHERE question_version_id=? AND id<>? AND status IN ('ACTIVE','SUPERSEDED') LIMIT 1 FOR UPDATE",
                [$t['id'], $t['inclusion']],
            )->fetch()
        ) {
            throw new AdminDenied('別収録の版が同時に公開されます。対象の収録状態を確認してください。', 409);
        }
        if (
            $t['question_status'] === 'DRAFT' && $this->db->execute("SELECT id FROM exam_questions
            WHERE question_id=? AND status='ACTIVE' LIMIT 1 FOR UPDATE", [$t['question_id']])->fetch()
        ) {
            throw new AdminDenied('下書き問題の既存の有効収録を確認してください。', 409);
        }
        // Opening a draft parent must never expose unselected pre-existing live material.
        if (
            $t['cert_status'] === 'DRAFT' && $this->db->execute("SELECT id FROM exam_versions
            WHERE certification_id=? AND status='PUBLISHED' LIMIT 1 FOR UPDATE", [$t['certification_id']])->fetch()
        ) {
            throw new AdminDenied('公開済みの別試験版がある資格の初公開はできません。', 409);
        }
        if (
            $t['exam_status'] === 'DRAFT' && $this->db->execute("SELECT id FROM exam_questions
            WHERE exam_version_id=? AND status='ACTIVE' LIMIT 1 FOR UPDATE", [$t['exam']])->fetch()
        ) {
            throw new AdminDenied('既存の有効収録がある下書き試験版は初公開できません。', 409);
        }
        try {
            $gate = new ExplanationService($this->db);
            $gate->checkReview(
                (int)$t['id'],
                (int)$r['id'],
                $r['rule_version'],
                $required,
                $aut ? AutPublication::TYPE : 'INDEPENDENT_AI',
            );
        } catch (DomainException $error) {
            throw new AdminDenied($error->getMessage(), 409);
        }

        $t['rules_hash'] = ImportPackage::digest($aut
            ? [$record['contract'], $record['environment'], $r['rule_version'], $required]
            : $required);

        return $t;
    }

    /**
     * @param array<string,mixed> $r Review.
     * @param array<string,mixed> $meta Decision details.
     */
    private function transition(array $r, string $action, string $to, int $admin, ?string $group, array $meta): void
    {
        if (!$r['record']['scope_only']) {
            $this->db->execute(
                'UPDATE question_versions SET status=?,modified=UTC_TIMESTAMP(6) WHERE id=?',
                [$to, $r['question_version_id']],
            );
        }
        $this->event($r, $action, $to, $admin, $group, $meta);
    }

    /**
     * @param array<string,mixed> $r Review.
     * @param array<string,mixed> $meta Decision details.
     */
    private function event(array $r, string $action, string $to, int $admin, ?string $group, array $meta): void
    {
        $scope = $r['record']['scope_only'];
        $from = $scope ? $r['inclusion_state']['status'] : $r['status'];
        if ($scope) {
            $to = in_array($action, ['publish', 'republish'], true) ? 'ACTIVE' : $from;
        }
        $this->db->execute(
            "INSERT INTO publication_events (target_type,target_id,action,previous_status,new_status,
            admin_id,approval_group_uuid,content_hash,reason,created)
            VALUES (?,?,?,?,?,?,?,UNHEX(?),?,UTC_TIMESTAMP(6))",
            [$scope ? 'exam_questions' : 'question_versions',
            $scope ? $r['record']['inclusion_id'] : $r['question_version_id'],
            $scope ? $action . '-scope' : $action, $from, $to, $admin, $group, $r['hash'],
            json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
        );
    }
}
