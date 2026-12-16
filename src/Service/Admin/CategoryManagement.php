<?php
declare(strict_types=1);

namespace App\Service\Admin;

use App\Service\CategoryIcons;
use Cake\Database\Connection;

final class CategoryManagement
{
    public const MAX_SORT_ORDER = 4294967295;
    public const STATUSES = ['DRAFT' => '下書き', 'PUBLISHED' => '公開中', 'SUSPENDED' => '公開停止'];

    private const REFERENCES = '関連資格または子カテゴリがあるため削除できません。';

    /** Use the same writer connection as the authenticated operation. */
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return list<array<string,mixed>> */
    public function listing(string $keyword): array
    {
        return array_values($this->db->execute(
            'SELECT c.*, p.name AS parent_name,
                (SELECT COUNT(*) FROM certification_categories WHERE category_id=c.id) AS certification_count,
                EXISTS (SELECT 1 FROM categories WHERE parent_id=c.id) AS has_children
             FROM categories c LEFT JOIN categories p ON p.id=c.parent_id'
            . ($keyword === '' ? '' : ' WHERE LOCATE(?, c.name)>0 OR LOCATE(LOWER(?), LOWER(c.code))>0')
            . ' ORDER BY c.sort_order, c.id',
            $keyword === '' ? [] : [$keyword, $keyword],
        )->fetchAll('assoc'));
    }

    /** @return array<string,mixed> */
    public function form(int $id): array
    {
        $rows = $this->listing('');
        $category = null;
        $parents = [];
        foreach ($rows as $row) {
            if ((int)$row['id'] === $id) {
                $category = $row;
            } else {
                $parents[$row['id']] = $row['name'] . '（' . $row['code'] . '）';
            }
        }
        if ($id && $category === null) {
            throw new AdminDenied('カテゴリが見つかりません。', 404);
        }

        return ['category' => $category, 'parents' => $parents,
            'revision' => $category === null ? null : self::revision($category)];
    }

    /**
     * Apply a reauthenticated action inside the OWNER writer transaction.
     *
     * @param string $operation Submitted action.
     * @param int $id Category ID, or zero for creation.
     * @param array<string,mixed> $input Submitted form.
     * @return array<string,mixed>
     */
    public function apply(string $operation, int $id, array $input): array
    {
        $reason = $input['reason'] ?? null;
        if (!is_string($reason) || !isset(PresentationCatalog::REASONS[$reason])) {
            throw new AdminDenied('操作理由を指定してください。', 422);
        }
        $before = $id === 0 ? null : $this->locked($id);
        if (
            $id !== 0 && ($before === null || !is_string($input['revision'] ?? null)
                || !hash_equals(self::revision($before), $input['revision']))
        ) {
            throw new AdminDenied('カテゴリが変更されました。一覧から開き直してください。', 409);
        }

        if ($operation === 'delete') {
            if ($before === null) {
                throw new AdminDenied('カテゴリが見つかりません。', 404);
            }
            if (
                $this->db->execute('SELECT id FROM categories WHERE parent_id=? LIMIT 1 FOR UPDATE', [$id])->fetch()
                || $this->db->execute(
                    'SELECT certification_id FROM certification_categories WHERE category_id=? LIMIT 1 FOR UPDATE',
                    [$id],
                )->fetch()
            ) {
                throw new AdminDenied(self::REFERENCES, 409);
            }
            $this->db->delete('categories', ['id' => $id]);

            return ['id' => $id, 'reason' => $reason, 'context' => ['code' => $before['code']]];
        }

        $code = $before['code'] ?? ($input['code'] ?? null);
        if (!is_string($code) || ($before === null && !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/', $code))) {
            throw new AdminDenied('カテゴリコードには英数字と「-」「_」を最大64文字で入力してください。', 422);
        }
        if ($before !== null && array_key_exists('code', $input) && $input['code'] !== $code) {
            throw new AdminDenied('登録済みのカテゴリコードは変更できません。', 422);
        }
        $values = $this->fields($input);
        $this->validateParents($id, $values['parent_id'], $values['status'] === 'PUBLISHED');
        if (
            ($before['status'] ?? null) === 'PUBLISHED' && $values['status'] !== 'PUBLISHED'
            && $this->db->execute(
                "SELECT id FROM categories WHERE parent_id=? AND status='PUBLISHED' LIMIT 1 FOR UPDATE",
                [$id],
            )->fetch()
        ) {
            throw new AdminDenied('公開中の子カテゴリを先に公開停止してください。', 422);
        }

        $values['modified'] = $this->db->execute('SELECT UTC_TIMESTAMP(6)')->fetchColumn(0);
        if ($before === null) {
            if ($this->db->execute('SELECT id FROM categories WHERE code=? FOR UPDATE', [$code])->fetch()) {
                throw new AdminDenied('このカテゴリコードは登録済みです。', 409);
            }
            $this->db->insert('categories', $values + ['code' => $code, 'created' => $values['modified']]);
            $id = (int)$this->db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
        } else {
            $this->db->update('categories', $values, ['id' => $id]);
        }

        return ['id' => $id, 'reason' => $reason, 'context' => [
            'code' => $code, 'status' => $values['status'],
        ]];
    }

    /**
     * @param array<string,mixed> $input Raw form fields.
     * @return array{name:string,parent_id:int|null,sort_order:int,status:string,icon_key:string|null}
     */
    private function fields(array $input): array
    {
        $name = $input['name'] ?? null;
        $status = $input['status'] ?? null;
        $icon = $input['icon_key'] ?? '';
        $order = filter_var($input['sort_order'] ?? null, FILTER_VALIDATE_INT, ['options' => [
            'min_range' => 0, 'max_range' => self::MAX_SORT_ORDER,
        ]]);
        $parent = $input['parent_id'] ?? '';
        $parentId = $parent === '' ? null : filter_var($parent, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_string($name) || !preg_match('/\S/u', $name) || mb_strlen($name) > 255) {
            throw new AdminDenied('カテゴリ名を255文字以内で入力してください。', 422);
        }
        if (!is_string($status) || !isset(self::STATUSES[$status]) || $order === false || $parentId === false) {
            throw new AdminDenied('公開状態、表示順、親カテゴリを確認してください。', 422);
        }
        if (!is_string($icon) || ($icon !== '' && !isset(CategoryIcons::OPTIONS[$icon]))) {
            throw new AdminDenied('一覧からアイコンを選択してください。', 422);
        }

        return [
            'name' => trim($name), 'parent_id' => $parentId, 'sort_order' => $order, 'status' => $status,
            'icon_key' => $icon === '' || $icon === CategoryIcons::DEFAULT ? null : $icon,
        ];
    }

    /** Check and lock the current ancestor chain for the complete write transaction. */
    private function validateParents(int $id, ?int $parentId, bool $published): void
    {
        $seen = [$id => true];
        $unpublished = false;
        while ($parentId !== null) {
            if (isset($seen[$parentId])) {
                throw new AdminDenied('親子関係が循環しています。', 422);
            }
            $seen[$parentId] = true;
            $parent = $this->locked($parentId);
            if ($parent === null) {
                throw new AdminDenied('親カテゴリが見つかりません。', 422);
            }
            $unpublished = $unpublished || $parent['status'] !== 'PUBLISHED';
            $parentId = $parent['parent_id'] === null ? null : (int)$parent['parent_id'];
        }
        if ($published && $unpublished) {
            throw new AdminDenied('公開するカテゴリの親は公開中である必要があります。', 422);
        }
    }

    /** @return array<string,mixed>|null */
    private function locked(int $id): ?array
    {
        $row = $this->db->execute('SELECT * FROM categories WHERE id=? FOR UPDATE', [$id])->fetch('assoc');

        return $row === false ? null : $row;
    }

    /** @param array<string,mixed> $row Current category. */
    private static function revision(array $row): string
    {
        return PresentationCatalog::digest(array_diff_key($row, [
            'parent_name' => true, 'certification_count' => true, 'has_children' => true,
        ]));
    }
}
