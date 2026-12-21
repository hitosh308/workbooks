<?php
declare(strict_types=1);

namespace App\Service\Admin;

use App\Service\Content\QuestionContent;
use App\Service\Question\Question;
use Cake\Database\Connection;

final class ContentChanges
{
    public const ACTIONS = [
        'certifications' => ['stop-certification' => 'certifications'],
        'exam-versions' => ['edit-exam' => 'exam_versions', 'default-exam' => 'exam_versions',
            'test-settings' => 'exam_versions',
            'detach-material' => 'materials', 'stop-exam' => 'exam_versions'],
        'questions' => ['stop-question' => 'questions', 'edit-draft' => 'question_versions',
            'stop-version' => 'question_versions', 'new-version' => 'exam_questions',
            'stop-inclusion' => 'exam_questions'],
    ];
    public const REASONS = ['maintenance' => '運営・提供内容の変更', 'correction' => '内容の修正'];
    public const VERSION_STOPS = ['rights' => '権利上の停止（本文を非表示）',
        'serious' => '重大誤り（本文を非表示・この版の採点を無効化）'];

    /** All writes run in the authenticated caller's transaction. */
    public function __construct(private Connection $db, private ContentCatalog $catalog)
    {
    }

    /**
     * Return the affected object ID (new version ID for a copy).
     *
     * @param array<string,mixed> $input Submitted form.
     */
    public function apply(
        string $screen,
        string $action,
        int $cert,
        int $id,
        int $target,
        array $input,
        int $admin,
    ): int {
        $state = $this->catalog->detail($screen, $cert, $id, true);
        $exam = self::id($input['exam'] ?? '0');
        $reason = $input['reason'] ?? null;
        $reasons = self::REASONS + ($action === 'stop-version' ? self::VERSION_STOPS : []);
        if (!is_string($reason) || !isset($reasons[$reason])) {
            throw new AdminDenied('操作理由を選択してください。', 422);
        }
        $expected = ContentCatalog::revision($state, $action, $target, $exam);
        if (!is_string($input['revision'] ?? null) || !hash_equals($expected, $input['revision'])) {
            throw new AdminDenied('内容が変更されています。一覧から対象を再確認してください。', 409);
        }
        $table = self::ACTIONS[$screen][$action];
        if ($action === 'detach-material') {
            if ($exam !== 0 || !isset($state['materials'][$target])) {
                throw new AdminDenied('取り外す教材を確認してください。', 409);
            }
            $this->db->execute(
                'DELETE FROM material_exam_versions WHERE material_id=? AND exam_version_id=?',
                [$target, $id],
            );

            return $target;
        }
        $row = match ($table) {
            'certifications' => $state['certification'],
            'exam_versions' => $state['exam'],
            'questions' => $state['question'],
            'question_versions' => $state['versions'][$target] ?? null,
            'exam_questions' => $state['inclusions'][$target] ?? null,
            default => null,
        };
        if (!$row || (int)$row['id'] !== $target || $exam !== (int)($row['exam_version_id'] ?? 0)) {
            throw new AdminDenied('対象の所属を確認してください。', 409);
        }
        $certification = $state['certification'];
        switch ($action) {
            case 'edit-exam':
                $this->editExam($row, $input);
                break;
            case 'default-exam':
                if (
                    $row['status'] !== 'PUBLISHED' || $certification['status'] !== 'PUBLISHED'
                    || (int)$certification['default_exam_version_id'] === $target
                ) {
                    throw new AdminDenied('標準版に設定できません。', 409);
                }
                $this->db->execute('UPDATE certifications SET default_exam_version_id=?,modified=UTC_TIMESTAMP(6)
                    WHERE id=?', [$target, $cert]);
                break;
            case 'test-settings':
                $enabled = $input['enabled'] ?? null;
                $count = $input['count'] ?? null;
                if (!in_array($enabled, ['0', '1'], true) || !in_array($count, ['10', '20', '50'], true)) {
                    throw new AdminDenied('提供可否と既定出題数を確認してください。', 422);
                }
                $this->db->execute('UPDATE exam_versions SET test_enabled=?,default_test_count=?,
                    modified=UTC_TIMESTAMP(6)
                    WHERE id=?', [$enabled, $count, $target]);
                break;
            case 'new-version':
                if ($row['status'] !== 'ACTIVE') {
                    throw new AdminDenied('現在の有効収録から新版を作成してください。', 409);
                }
                $source = $state['versions'][$row['question_version_id']] ?? null;
                if (!$source || !in_array($source['status'], ['PUBLISHED', 'SUSPENDED'], true)) {
                    throw new AdminDenied('新版の前版を確認してください。', 409);
                }

                if ($source['group'] !== null) {
                    throw new AdminDenied('大問の新版はS050で全小問と共通資料をまとめて登録してください。', 409);
                }

                return $this->copy($source, (int)reset($state['versions'])['version_no'] + 1, $input);
            case 'edit-draft':
                $this->edit($row, $input);
                break;
            default:
                $allowed = $table === 'exam_questions' ? ['ACTIVE', 'SUPERSEDED'] : ['PUBLISHED'];
                $restrictStopped = $action === 'stop-version' && $row['status'] === 'SUSPENDED'
                    && isset(self::stoppedVersionReasons($row)[$reason]);
                if (!$restrictStopped && !in_array($row['status'], $allowed, true)) {
                    throw new AdminDenied('対象は停止可能な状態ではありません。', 409);
                }
                $extra = match ($reason) {
                    'rights' => ',content_hidden=1',
                    'serious' => ',content_hidden=1,score_invalidated_at=COALESCE(score_invalidated_at,
                        UTC_TIMESTAMP(6))',
                    default => '',
                };
                $this->db->execute("UPDATE $table SET status='SUSPENDED',modified=UTC_TIMESTAMP(6)$extra
                    WHERE id=?", [$target]);
                $this->db->execute(
                    "INSERT INTO publication_events
                    (target_type,target_id,action,previous_status,new_status,admin_id,content_hash,reason,created)
                    VALUES (?,?,?,?,'SUSPENDED',?,?,?,UTC_TIMESTAMP(6))",
                    [$table, $target, $action, $row['status'], $admin,
                    $table === 'question_versions' ? hex2bin($row['digest']) : null,
                    $reason],
                );
                if ($action === 'stop-exam' && (int)$certification['default_exam_version_id'] === $target) {
                    $this->db->execute('UPDATE certifications SET default_exam_version_id=NULL,modified=UTC_TIMESTAMP(6)
                        WHERE id=?', [$cert]);
                }
        }

        return $target;
    }

    /**
     * Edit the display name and validity dates while preserving the exam version's identity.
     *
     * @param array<string,mixed> $row Locked exam version.
     * @param array<string,mixed> $input Submitted form.
     */
    private function editExam(array $row, array $input): void
    {
        $name = PresentationInput::text($input['name'] ?? null, 255, '試験版名称');
        if ($name === null || !array_key_exists('valid_from', $input) || !array_key_exists('valid_to', $input)) {
            throw new AdminDenied('試験版名称と適用期間を確認してください。', 422);
        }
        $period = PresentationInput::examPeriod($input['valid_from'], $input['valid_to']);
        $target = (int)$row['id'];
        if ($period['valid_from'] !== $row['valid_from'] || $period['valid_to'] !== $row['valid_to']) {
            $occurrences = $this->db->execute(
                "SELECT exam_starts_at,exam_ends_exclusive_at FROM exam_occurrences
                 WHERE exam_version_id=? AND status='PUBLISHED' FOR UPDATE",
                [$target],
            )->fetchAll('assoc');
            foreach ($occurrences as $occurrence) {
                if (
                    !PresentationInput::occurrenceFitsVersion(
                        $occurrence['exam_starts_at'],
                        $occurrence['exam_ends_exclusive_at'],
                        $period,
                    )
                ) {
                    throw new AdminDenied('公開中の試験日程が新しい適用期間の外になります。日程を確認してください。', 409);
                }
            }
        }
        $this->db->execute(
            'UPDATE exam_versions SET name=?,valid_from=?,valid_to=?,modified=UTC_TIMESTAMP(6) WHERE id=?',
            [$name, $period['valid_from'], $period['valid_to'], $target],
        );
    }

    /**
     * Additional restrictions still applicable to an already suspended version.
     *
     * @param array<string,mixed> $version Locked or displayed version.
     * @return array<string,string>
     */
    public static function stoppedVersionReasons(array $version): array
    {
        $reasons = self::VERSION_STOPS;
        if ($version['content_hidden']) {
            unset($reasons['rights']);
            if ($version['score_invalidated_at'] !== null) {
                unset($reasons['serious']);
            }
        }

        return $reasons;
    }

    /** Parse a decimal ID without truncating malformed values. */
    public static function id(mixed $value): int
    {
        if (!is_string($value) || !ctype_digit($value) || (string)(int)$value !== $value) {
            throw new AdminDenied('対象IDが正しくありません。', 422);
        }

        return (int)$value;
    }

    /**
     * Copy semantic content and dependencies. Review, visibility and history approval belong to the new version.
     *
     * @param array<string,mixed> $source Locked predecessor.
     * @param array<string,mixed> $input Submitted form.
     */
    private function copy(array $source, int $number, array $input): int
    {
        $type = $input['change_type'] ?? null;
        $why = $input['change_reason'] ?? null;
        if (
            !in_array($type, ['MINOR', 'SCORING'], true) || !is_string($why)
            || trim($why) === '' || mb_strlen($why) > 500
        ) {
            throw new AdminDenied('修正区分と変更理由（500文字以内）を入力してください。', 422);
        }
        $this->db->execute(
            "INSERT INTO question_versions
            (question_id,version_no,knowledge_item_id,question_type,body,explanation,difficulty,
            required_selection_count,shuffle_enabled,status,change_type,change_reason,predecessor_version_id,
            content_hash,management_title,notes,
            created,modified) SELECT question_id,?,knowledge_item_id,question_type,body,explanation,difficulty,
            required_selection_count,shuffle_enabled,'DRAFT',?,?,id,content_hash,management_title,notes,
            UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) FROM question_versions WHERE id=?",
            [$number, $type, $why, $source['id']],
        );
        $new = (int)$this->db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
        $dependencies = [
            'question_choices' => 'code,body,is_correct,explanation,sort_order',
            'question_version_sources' => 'source_id,reference_location,purpose',
        ];
        foreach ($dependencies as $table => $fields) {
            $this->db->execute(
                "INSERT INTO $table (question_version_id,$fields,created,modified)
                SELECT ?,$fields,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) FROM $table WHERE question_version_id=?",
                [$new, $source['id']],
            );
        }
        $this->db->execute('INSERT INTO question_version_media (question_version_id,media_asset_id)
            SELECT ?,media_asset_id FROM question_version_media WHERE question_version_id=?', [$new, $source['id']]);

        QuestionContent::refresh($this->db, $new);

        return $new;
    }

    /**
     * Edit a locked draft with stable choice identities. Verify all input before applying changes.
     *
     * @param array<string,mixed> $v Version snapshot.
     * @param array<string,mixed> $input Submitted form.
     */
    private function edit(array $v, array $input): void
    {
        if ($v['group'] !== null) {
            throw new AdminDenied('大問の新版はS050で全小問と共通資料をまとめて登録してください。', 409);
        }
        if ($v['status'] !== 'DRAFT' || $v['approved_quality_review_id'] !== null) {
            throw new AdminDenied('編集できるのは下書きだけです。', 409);
        }
        $body = self::field($input['body'] ?? null);
        $explanation = self::field($input['explanation'] ?? null);
        $choices = $input['choices'] ?? null;
        if (!is_array($choices) || count($choices) !== count($v['choices']) || count($choices) < 2) {
            throw new AdminDenied('選択肢を確認してください。', 422);
        }
        $prompt = [$body];
        $feedback = [$explanation];
        $correct = 0;
        $edited = [];
        foreach ($v['choices'] as $choice) {
            $entry = $choices[$choice['id']] ?? null;
            if (!is_array($entry) || !in_array($entry['correct'] ?? null, ['0', '1'], true)) {
                throw new AdminDenied('正解の指定を確認してください。', 422);
            }
            $prompt[] = $label = self::field($entry['body'] ?? null);
            $feedback[] = $note = self::field($entry['explanation'] ?? null, false);
            $right = (int)$entry['correct'];
            $correct += $right;
            $edited[$choice['id']] = [$label, $note, $right];
        }
        $required = $v['required_selection_count'] === null ? null : (int)$v['required_selection_count'];
        if (!Question::validSelection($v['question_type'], $correct, $required)) {
            throw new AdminDenied('問題形式と正解数が一致しません。', 422);
        }
        $preview = $this->catalog->preview($v, $prompt, $feedback);
        foreach ([[$prompt, $preview['prompt']], [$feedback, $preview['feedback']]] as [$fields, $parser]) {
            foreach ($fields as $field) {
                if ($parser->render($field)['violations']) {
                    throw new AdminDenied('利用できない記法または媒体が含まれています。', 422);
                }
            }
        }
        $references = $input['references'] ?? [];
        if (!is_array($references) || count($references) !== count($v['sources'])) {
            throw new AdminDenied('この問題版の根拠資料を確認してください。', 422);
        }
        $sources = $v['sources'];
        foreach ($sources as &$source) {
            $location = $references[$source['id']] ?? null;
            if (!is_string($location) || trim($location) === '' || mb_strlen($location) > 255) {
                throw new AdminDenied('資料の参照箇所を255文字以内で入力してください。', 422);
            }
            $source['reference_location'] = $location;
        }
        unset($source);
        foreach ($sources as $i => $reference) {
            if ($reference['reference_location'] !== $v['sources'][$i]['reference_location']) {
                $this->db->execute(
                    'UPDATE question_version_sources SET reference_location=?,verified_at=NULL,
                    verification_notes=NULL,modified=UTC_TIMESTAMP(6) WHERE question_version_id=? AND id=?',
                    [$reference['reference_location'], $v['id'], $reference['id']],
                );
            }
        }
        foreach ($edited as $choiceId => $values) {
            $this->db->execute('UPDATE question_choices SET body=?,explanation=?,is_correct=?,modified=UTC_TIMESTAMP(6)
                WHERE id=?', [...$values, $choiceId]);
        }
        $this->db->execute('UPDATE question_versions SET body=?,explanation=?,modified=UTC_TIMESTAMP(6)
            WHERE id=?', [$body, $explanation, $v['id']]);
        QuestionContent::refresh($this->db, (int)$v['id']);
    }

    /** Check required text and keep form processing bounded. */
    private static function field(mixed $value, bool $required = true): string
    {
        if (!is_string($value) || ($required && trim($value) === '') || strlen($value) > 100000) {
            throw new AdminDenied('本文・選択肢・解説の入力内容を確認してください。', 422);
        }

        return $value;
    }
}
