<?php
declare(strict_types=1);

namespace App\Service\Admin;

use App\Service\Question\QuestionMarkdown;
use Cake\Database\Connection;

final class CertificationManagement
{
    public const CATEGORY_LIST_END = 'complete';

    /** Use the connection shared with the reauthenticated administrator transaction. */
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return list<array<string,mixed>> */
    public function categories(?int $certificationId = null): array
    {
        $membership = $certificationId === null ? ''
            : ' JOIN certification_categories cc ON cc.category_id=c.id AND cc.certification_id=?';

        return array_values($this->db->execute(
            'SELECT c.id,c.code,c.name,c.status,c.icon_key,c.sort_order,p.name AS parent_name
             FROM categories c LEFT JOIN categories p ON p.id=c.parent_id'
            . $membership . ' ORDER BY c.sort_order,c.id',
            $certificationId === null ? [] : [$certificationId],
        )->fetchAll('assoc'));
    }

    /** @return array<string,mixed> */
    public function form(?int $id): array
    {
        $certification = $id === null ? null : $this->certification($id);
        $selected = $id === null ? [] : $this->memberships($id);

        return [
            'certification' => $certification,
            'categories' => $this->categories(),
            'selected' => $selected,
            'revision' => $certification === null ? null : PresentationCatalog::digest([$certification, $selected]),
        ];
    }

    /**
     * Save both the basic information and the selected associations inside the OWNER transaction.
     *
     * @param array<string,mixed> $input Submitted form.
     * @return array{id:int,reason:string,context:array<string,int|string>}
     */
    public function save(?int $id, array $input): array
    {
        $reason = $input['reason'] ?? null;
        if (!is_string($reason) || !isset(PresentationCatalog::REASONS[$reason])) {
            throw new AdminDenied('操作理由を指定してください。', 422);
        }

        $before = $id === null ? null : $this->certification($id, lock: true);
        $previous = $id === null ? [] : $this->memberships($id, lock: true);
        $revision = $input['revision'] ?? null;
        if (
            $before !== null && (!is_string($revision)
                || !hash_equals(PresentationCatalog::digest([$before, $previous]), $revision))
        ) {
            throw new AdminDenied('資格情報または関連分野が変更されました。編集画面を開き直してください。', 409);
        }

        $values = $this->fields($input);
        $selected = $this->selection($input['category_ids'] ?? null);
        $clear = $input['confirm_clear'] ?? null;
        if ($clear !== null && ($clear !== '1' || $selected !== [] || $previous === [])) {
            throw new AdminDenied('全解除する場合はすべての分野の選択を外してください。', 422);
        }
        if ($previous !== [] && $selected === [] && $clear !== '1') {
            throw new AdminDenied('すべての関連分野を解除するには、全解除の確認にチェックしてください。', 422);
        }
        if ($selected !== []) {
            $placeholders = implode(',', array_fill(0, count($selected), '?'));
            $rows = $this->db->execute(
                "SELECT id FROM categories WHERE id IN ($placeholders) ORDER BY id FOR UPDATE",
                $selected,
            )->fetchAll('num');
            if (count($rows) !== count($selected)) {
                throw new AdminDenied('登録されていない分野が指定されました。', 422);
            }
        }

        $code = $before['code'] ?? ($input['code'] ?? null);
        $values['modified'] = $this->db->execute('SELECT UTC_TIMESTAMP(6)')->fetchColumn(0);
        if ($id === null) {
            if (
                !is_string($code) || $code === 'search'
                || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/', $code)
            ) {
                throw new AdminDenied('資格コードは半角英数字で始まる64文字以内の英数字・「-」「_」で入力してください。'
                    . '「search」は使用できません。', 422);
            }
            if ($this->db->execute('SELECT id FROM certifications WHERE code=? FOR UPDATE', [$code])->fetch()) {
                throw new AdminDenied('この資格コードは登録済みです。', 409);
            }
            $statement = $this->db->insert('certifications', $values + [
                'code' => $code, 'status' => 'DRAFT', 'created' => $values['modified'],
            ]);
            $id = (int)$statement->lastInsertId();
        } else {
            if (array_key_exists('code', $input) && $input['code'] !== $code) {
                throw new AdminDenied('登録済みの資格コードは変更できません。', 422);
            }
            $this->db->update('certifications', $values, ['id' => $id]);
        }

        $added = array_diff($selected, $previous);
        $removed = array_diff($previous, $selected);
        foreach ($removed as $categoryId) {
            $this->db->delete('certification_categories', ['certification_id' => $id, 'category_id' => $categoryId]);
        }
        foreach ($added as $categoryId) {
            $this->db->insert('certification_categories', ['certification_id' => $id, 'category_id' => $categoryId]);
        }

        return ['id' => $id, 'reason' => $reason, 'context' => [
            'code' => $code, 'categories_added' => count($added), 'categories_removed' => count($removed),
        ]];
    }

    /** @return array<string,mixed> */
    private function certification(int $id, bool $lock = false): array
    {
        $row = $this->db->execute('SELECT * FROM certifications WHERE id=?' . ($lock ? ' FOR UPDATE' : ''), [$id])
            ->fetch('assoc');

        return $row ?: throw new AdminDenied('対象の資格を確認してください。', 404);
    }

    /** @return list<int> */
    private function memberships(int $id, bool $lock = false): array
    {
        $rows = $this->db->execute(
            'SELECT category_id FROM certification_categories WHERE certification_id=? ORDER BY category_id'
            . ($lock ? ' FOR UPDATE' : ''),
            [$id],
        )->fetchAll('assoc');

        return array_values(array_map('intval', array_column($rows, 'category_id')));
    }

    /**
     * The last form field distinguishes a complete empty selection from a missing or truncated list.
     *
     * @return list<int>
     */
    private function selection(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values) || array_pop($values) !== self::CATEGORY_LIST_END) {
            throw new AdminDenied('関連分野の選択が正しく送信されませんでした。', 422);
        }
        $ids = [];
        foreach ($values as $value) {
            $id = ContentChanges::id($value);
            if ($id < 1 || isset($ids[$id])) {
                throw new AdminDenied('関連分野の選択を確認してください。', 422);
            }
            $ids[$id] = $id;
        }
        sort($ids);

        return $ids;
    }

    /**
     * Follow the catalog import lengths and HTTPS policy. An empty HTML field clears an optional value.
     *
     * @param array<string,mixed> $input Submitted form.
     * @return array<string,string|null>
     */
    private function fields(array $input): array
    {
        $fields = [];
        $limits = [
            'name' => ['資格名', 255],
            'description' => ['概要', 12000],
            'organization' => ['主催団体', 255],
            'official_url' => ['公式サイトURL', 2048],
        ];
        foreach ($limits as $key => [$label, $limit]) {
            $value = $input[$key] ?? null;
            if (
                !is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")
                || mb_strlen($value) > $limit || ($key === 'name' || $value !== '') && !preg_match('/\S/u', $value)
            ) {
                throw new AdminDenied($label . 'を確認してください（' . $limit . '文字以内）。', 422);
            }
            if ($key === 'official_url' && $value !== '' && !QuestionMarkdown::isAllowedLink($value)) {
                throw new AdminDenied('公式サイトURLには有効なHTTPS URLを入力してください。', 422);
            }
            $fields[$key] = $value === '' ? null : $value;
        }

        return $fields;
    }
}
