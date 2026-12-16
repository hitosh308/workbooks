<?php
declare(strict_types=1);

namespace App\Service\Admin;

use Closure;

final class CategoryReference
{
    /**
     * An import may refer to a category and repeat any known fields for verification.
     *
     * @param string $code Category code.
     * @param \Closure(string): (array<string,mixed>|null) $lookup Exact code lookup in the active plan.
     * @param array<string,mixed> $definition Optional fields supplied by the package.
     * @return array<string,mixed>
     */
    public static function resolve(string $code, Closure $lookup, array $definition = []): array
    {
        $row = $lookup($code) ?? throw new AdminDenied(
            "未登録のカテゴリ「{$code}」です。カテゴリ管理で事前に登録してください。",
            422,
        );
        $actual = ['name' => $row['name'], 'sort_order' => (int)$row['sort_order']];
        if (array_key_exists('parent', $definition)) {
            $parent = $definition['parent'];
            $parentId = $parent === null ? null : self::resolve($parent, $lookup)['id'];
            if ($parentId !== $row['parent_id']) {
                self::reject($code, 'parent');
            }
        }
        foreach ($actual as $field => $current) {
            if (array_key_exists($field, $definition) && $definition[$field] !== $current) {
                self::reject($code, $field);
            }
        }

        return $row;
    }

    /** Report the conflicting category and the field from the submitted document. */
    private static function reject(string $code, string $field): never
    {
        throw new AdminDenied(
            "カテゴリ「{$code}」の $field が登録済みの値と一致しません。カテゴリ管理で確認してください。",
            422,
        );
    }
}
