<?php
declare(strict_types=1);

namespace App\Service\Admin;

use App\Service\Content\ImportPackage;
use App\Service\Question\QuestionMarkdown;
use Cake\Database\Connection;

final class SourcePublicLink
{
    public const FIELDS = ['public_url', 'link_conditions', 'link_basis'];

    /**
     * @param array<string,mixed> $changes Supplied fields only.
     * @param array<string,mixed> $before Stored source.
     */
    public static function validate(array $changes, array $before): void
    {
        foreach (self::FIELDS as $key) {
            $value = $changes[$key] ?? null;
            if ($value === null) {
                continue;
            }
            if (
                !is_string($value) || !mb_check_encoding($value, 'UTF-8')
                || preg_match('/\A\s*\z/u', $value) || str_contains($value, "\0")
                || mb_strlen($value) > ($key === 'public_url' ? 2048 : 2000)
            ) {
                throw new AdminDenied('公開リンクURL・掲載条件・確認根拠の入力を確認してください。', 422);
            }
            if ($key === 'public_url' && !QuestionMarkdown::isAllowedLink($value)) {
                throw new AdminDenied('公開リンクには許可されたHTTPS URLを指定してください。', 422);
            }
        }
        $after = $changes + $before;
        if (
            isset($after['public_url'])
            && (!isset($after['link_conditions'], $after['link_basis'])
                || ($after['public_url'] !== ($before['public_url'] ?? null)
                    && !isset($changes['link_conditions'], $changes['link_basis'])))
        ) {
            throw new AdminDenied('公開するURLのリンク掲載条件と確認根拠を指定してください。', 422);
        }
    }

    /** @return array{source:array<string,mixed>,revision:string} */
    public static function read(Connection $db, int $id, bool $lock = false): array
    {
        $source = $db->execute(
            'SELECT id,code,title,url,public_url,link_conditions,link_basis,modified FROM sources WHERE id=?'
            . ($lock ? ' FOR UPDATE' : ''),
            [$id],
        )->fetch('assoc');
        if (!$source) {
            throw new AdminDenied('根拠資料が見つかりません。', 404);
        }

        return ['source' => $source, 'revision' => ImportPackage::digest($source)];
    }

    /**
     * Save only the link policy within the reauthenticated OWNER operation.
     *
     * @param array<string,mixed> $input Form fields.
     * @return array{id:int,reason:string}
     */
    public static function save(Connection $db, int $id, array $input): array
    {
        $reason = $input['reason'] ?? null;
        if (!is_string($reason) || !isset(PresentationCatalog::REASONS[$reason])) {
            throw new AdminDenied('操作理由を指定してください。', 422);
        }
        ['source' => $before, 'revision' => $revision] = self::read($db, $id, true);
        if (!is_string($input['revision'] ?? null) || !hash_equals($revision, $input['revision'])) {
            throw new AdminDenied('根拠資料が変更されました。画面を開き直してください。', 409);
        }
        $changes = [];
        foreach (self::FIELDS as $key) {
            if (!array_key_exists($key, $input)) {
                throw new AdminDenied('公開リンク設定の入力を確認してください。', 422);
            }
            $value = $input[$key];
            $value = is_string($value) ? trim($value, " \t\n\r") : $value;
            $changes[$key] = $value === '' ? null : $value;
        }
        self::validate($changes, $before);
        $db->execute(
            'UPDATE sources SET public_url=?,link_conditions=?,link_basis=?,modified=CURRENT_TIMESTAMP(6) WHERE id=?',
            [...array_values($changes), $id],
        );

        return compact('id', 'reason');
    }
}
