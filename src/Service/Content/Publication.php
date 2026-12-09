<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use App\Service\Question\ExplanationService;
use Cake\Database\Connection;
use Cake\Utility\Text;
use DomainException;

/** Mutations run inside the DEV-015 reauthenticated, audited transaction. */
final class Publication
{
    /** Use the admission-gated connection held by AdminAuth. */
    public function __construct(private Connection $db)
    {
    }

    /** @return array<string,mixed> Version history and fixed approval groups. */
    public function dashboard(int $beforeReview, int $beforeEvent, mixed $group): array
    {
        $ids = $this->db->execute("SELECT r.id FROM quality_reviews r JOIN import_batches b ON b.id=r.import_batch_id
            WHERE b.schema_version='review-1.0' AND r.id<? ORDER BY r.id DESC LIMIT 100", [$beforeReview])
            ->fetchAll('num');
        $reviews = [];
        foreach ($ids as [$id]) {
            $row = $this->record((int)$id, false);
            $row['configured'] = self::requiredChecks($row) !== [];
            $row['can_publish_initially'] = $row['status'] === 'VERIFIED' && !$row['record']['scope_only']
                && $row['inclusion_state']['current_version'] === null
                && $this->canPublishInitially((int)$row['question_version_id'], false);
            $reviews[] = $row;
        }

        $group = is_string($group) && preg_match('/^[a-f0-9-]{36}$/D', $group) ? $group : null;
        $members = $group === null ? [] : $this->db->execute("SELECT q.code,v.version_no,r.id AS review_id,
            v.id AS version_id,v.status AS version_status,
            r.reviewed_at,c.code AS certification,e.code AS exam,LOWER(HEX(a.content_hash)) AS digest,a.reason
            FROM publication_events a JOIN quality_reviews r
            ON r.id=JSON_EXTRACT(IF(JSON_VALID(a.reason),a.reason,NULL),'$.review')
            JOIN question_versions v ON v.id=r.question_version_id JOIN questions q ON q.id=v.question_id
            JOIN exam_questions i ON i.id=JSON_EXTRACT(IF(JSON_VALID(a.reason),a.reason,NULL),'$.inclusion')
            JOIN exam_versions e ON e.id=i.exam_version_id JOIN certifications c ON c.id=e.certification_id
            WHERE a.approval_group_uuid=? AND a.action IN ('approve','approve-scope') ORDER BY a.id", [$group])
            ->fetchAll('assoc');

        $events = $this->db->execute(
            'SELECT * FROM publication_events WHERE id<? ORDER BY id DESC LIMIT 100',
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
    private function record(int $id, bool $lock): array
    {
        $suffix = $lock ? ' FOR UPDATE' : '';
        $row = $this->db->execute("SELECT r.id,r.question_version_id,r.rule_version,r.result,r.reviewed_at,
            r.model_name,v.status,v.modified,v.change_type,v.change_reason,v.inherits_history,v.predecessor_version_id,
            v.approved_quality_review_id,LOWER(HEX(v.content_hash)) AS hash,
            JSON_EXTRACT(b.validation_result,?) AS assessment FROM quality_reviews r
            JOIN question_versions v ON v.id=r.question_version_id
            JOIN import_batches b ON b.id=r.import_batch_id WHERE r.id=? AND b.status='COMMITTED'
            AND b.schema_version='review-1.0'" . $suffix, ['$.reviews."' . $id . '"', $id])->fetch('assoc');
        if (!$row) {
            throw new AdminDenied('レビューが見つかりません。', 404);
        }
        $row['record'] = json_decode($row['assessment'], true, flags: JSON_THROW_ON_ERROR);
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
     * @return array{id:int} Final publication event for the management audit.
     */
    public function change(string $action, array $input, int $admin): array
    {
        $reason = $input['reason'] ?? null;
        if (!is_string($reason) || trim($reason) === '' || mb_strlen($reason) > 500) {
            throw new AdminDenied('操作理由を500文字以内で入力してください。', 422);
        }
        if ($action === 'publish') {
            $this->publishGroup($input['group'] ?? null, $admin, $reason);

            return ['id' => (int)$this->db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0)];
        }
        $selected = $input['selected'] ?? [];
        if (!is_array($selected) || !$selected || count($selected) > 100) {
            throw new AdminDenied('操作対象を選択してください。', 422);
        }
        $group = Text::uuid();
        foreach ($selected as $id) {
            if (!is_scalar($id) || !ctype_digit((string)$id)) {
                throw new AdminDenied('レビューIDを確認してください。', 422);
            }
            $r = $this->record((int)$id, true);
            if (!$this->currentReview($r) || $r['revision'] !== ($input['revision'][$id] ?? null)) {
                throw new AdminDenied('レビューまたは状態が変更されました。再確認してください。', 409);
            }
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

        return ['id' => (int)$this->db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0)];
    }

    /** An initial publication requires the latest revision of a question with no publication history. */
    private function canPublishInitially(int $version, bool $lock): bool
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
            $approved = $this->record($id, true);
        }
        $meta += ['approval_digest' => $approved['approval_digest'], 'active' => $t['active'],
            'inclusion' => $t['inclusion'],
            'parents' => $parents, 'rules_hash' => $t['rules_hash'], 'change' => $change, 'inherit' => $inherit,
            'revision' => $approved['revision']];
        $this->event($r, 'approve', 'APPROVED', $admin, $group, $meta);
    }

    /** Publish only the members recorded in this approval group. */
    private function publishGroup(mixed $group, int $admin, string $reason): void
    {
        $events = is_string($group) ? $this->db->execute("SELECT * FROM publication_events
            WHERE approval_group_uuid=? AND action IN ('approve','approve-scope') ORDER BY id FOR UPDATE", [$group])
            ->fetchAll('assoc') : [];
        if (!$events) {
            throw new AdminDenied('承認済みセットを選択してください。', 409);
        }
        $targets = [];
        foreach ($events as $event) {
            $fixed = json_decode($event['reason'], true, flags: JSON_THROW_ON_ERROR);
            $r = $this->record($fixed['review'], true);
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
            || $review['rule_version'] === Cnt122QualityRule::CANDIDATE || !is_array($required)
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
        $t = ReviewTarget::inspect($this->db, $record);
        $required = self::requiredChecks($r);
        if (!$required) {
            throw new AdminDenied('承認済みの評価基準・必須項目が未設定です。', 409);
        }
        if (
            $record['scope_hash'] !== $t['scope_hash'] || $record['score'] < 90 || $record['major_defects']
            || !in_array($t['exam_status'], ['DRAFT', 'PUBLISHED'], true)
            || !in_array($t['cert_status'], ['DRAFT', 'PUBLISHED'], true)
            || !in_array($t['question_status'], ['DRAFT', 'PUBLISHED'], true)
            || !in_array($t['inclusion_status'], $resuming ? ['ACTIVE', 'SUSPENDED'] : ['DRAFT'], true)
        ) {
            throw new AdminDenied('品質基準・根拠・収録先の状態を確認してください。', 409);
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
            $gate->checkReview((int)$t['id'], (int)$r['id'], $r['rule_version'], $required);
        } catch (DomainException $error) {
            throw new AdminDenied($error->getMessage(), 409);
        }

        $t['rules_hash'] = ImportPackage::digest($required);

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
