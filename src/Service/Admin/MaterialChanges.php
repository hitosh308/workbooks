<?php
declare(strict_types=1);

namespace App\Service\Admin;

use App\Service\Materials;
use App\Service\Question\QuestionMarkdown;
use App\Service\RakutenTextLink;
use Cake\Database\Connection;

final class MaterialChanges
{
    /** Edit catalog associations inside the existing S047 write transaction. */
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * @param array<string,mixed> $input Form data.
     * @param array<string,mixed> $state Locked S047 snapshot.
     */
    public function save(string $action, int $id, int $book, int $exam, array $input, array $state): int
    {
        if ($action === 'attach-material') {
            $code = self::field($input, 'code', 64, true);
            $material = $this->db->execute('SELECT id FROM materials WHERE code=? FOR UPDATE', [$code])->fetchColumn(0);
            if ($book || $id || !$material || isset($state['materials'][$material])) {
                throw new AdminDenied('未設定の既存教材コードを確認してください。', 422);
            }
            $this->db->execute(
                'INSERT INTO material_exam_versions (material_id,exam_version_id) VALUES (?,?)',
                [$material, $exam],
            );

            return (int)$material;
        }
        if ($action === 'detach-material') {
            if ($book || !isset($state['materials'][$id])) {
                throw new AdminDenied('取り外す教材を確認してください。', 409);
            }
            $this->db->execute(
                'DELETE FROM material_exam_versions WHERE material_id=? AND exam_version_id=?',
                [$id, $exam],
            );

            return $id;
        }
        $status = $input['status'] ?? null;
        $sort = ContentChanges::id($input['sort_order'] ?? null);
        if ($sort > 4294967295 || !in_array($status, ['DRAFT', 'PUBLISHED', 'SUSPENDED'], true)) {
            throw new AdminDenied('表示順と公開状態を確認してください。', 422);
        }
        if ($action === 'save-link') {
            if (!isset($state['materials'][$book]) || ($id && ($state['links'][$id]['material_id'] ?? 0) != $book)) {
                throw new AdminDenied('教材とリンクの所属を確認してください。', 409);
            }
            $provider = self::field($input, 'provider', 32, true);
            $format = $input['affiliate_format'] ?? null;
            $html = $input['affiliate_html'] ?? null;
            if ($format === 'html') {
                $url = is_string($html) ? RakutenTextLink::href($html) : null;
                if (
                    $provider !== RakutenTextLink::PROVIDER || $url === null || ($input['affiliate_url'] ?? '') !== ''
                ) {
                    throw new AdminDenied('楽天の公式テキストリンクHTMLを確認してください。', 422);
                }
            } elseif ($format === 'url' && ($html === null || $html === '')) {
                $url = self::field($input, 'affiliate_url', RakutenTextLink::URL_LIMIT, true);
                if (RakutenTextLink::requiresHtml($provider, $url)) {
                    throw new AdminDenied('楽天の販売先はASP公式HTML形式で登録してください。', 422);
                }
                $html = null;
            } else {
                throw new AdminDenied('販売先の登録形式を確認してください。', 422);
            }
            $checked = self::field($input, 'checked_at', 10);
            if (
                !QuestionMarkdown::isAllowedLink($url) || parse_url($url, PHP_URL_PORT) !== null
                || ($checked !== '' && (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $checked)
                || date('Y-m-d', (int)strtotime($checked)) !== $checked || $checked > gmdate('Y-m-d')))
                || ($status === 'PUBLISHED' && ($checked === '' || !Materials::approved($provider, $url)))
            ) {
                throw new AdminDenied('販売先のURL・案件承認・リンク確認日を確認してください。', 422);
            }
            $values = [$provider, $url, $html, $sort, $checked ?: null, $status];
            if ($id) {
                $this->db->execute('UPDATE material_links SET provider=?,affiliate_url=?,affiliate_html=?,
                    sort_order=?,checked_at=?,status=?,modified=UTC_TIMESTAMP(6) WHERE id=?', [...$values, $id]);

                return $id;
            }
            $this->db->execute(
                'INSERT INTO material_links (provider,affiliate_url,affiliate_html,sort_order,checked_at,status,
                material_id,created,modified) VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
                [...$values, $book],
            );

            return (int)$this->db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
        }
        if ($book !== 0 || ($id && !isset($state['materials'][$id]))) {
            throw new AdminDenied('教材の所属を確認してください。', 409);
        }
        $code = self::field($input, 'code', 64, true);
        $kind = $input['material_type'] ?? null;
        if (!preg_match('/\A[A-Za-z0-9_-]+\z/', $code) || !in_array($kind, ['REFERENCE', 'WORKBOOK'], true)) {
            throw new AdminDenied('教材コードと種別を確認してください。', 422);
        }
        $existing = $this->db->execute('SELECT id FROM materials WHERE code=? FOR UPDATE', [$code])->fetchColumn(0);
        if ($existing && (int)$existing !== $id) {
            throw new AdminDenied('この教材コードは使用されています。', 409);
        }
        $image = ContentChanges::id(($input['image_asset_id'] ?? '') === '' ? '0' : $input['image_asset_id']);
        if (
            $image && !$this->db->execute("SELECT id FROM media_assets WHERE id=? AND media_type='IMAGE'
            AND status='PUBLISHED' AND TRIM(rights_notes)<>'' AND TRIM(alt_text)<>''", [$image])->fetchColumn(0)
        ) {
            throw new AdminDenied('許諾情報と代替テキストのある公開画像を指定してください。', 422);
        }
        $purpose = self::field($input, 'learning_purpose', 255);
        $values = [$code, $kind, self::field($input, 'title', 255, true), self::field($input, 'publisher', 255),
            self::field($input, 'edition', 255), self::field($input, 'isbn', 64),
            self::field($input, 'description', 4000), $image ?: null, $status];
        if ($id) {
            $this->db->execute('UPDATE materials SET code=?,material_type=?,title=?,publisher=?,edition=?,isbn=?,
                description=?,image_asset_id=?,status=?,modified=UTC_TIMESTAMP(6) WHERE id=?', [...$values, $id]);
            $this->db->execute('UPDATE material_exam_versions SET learning_purpose=?,sort_order=?
                WHERE material_id=? AND exam_version_id=?', [$purpose, $sort, $id, $exam]);
        } else {
            $this->db->execute(
                'INSERT INTO materials (code,material_type,title,publisher,edition,isbn,description,
                image_asset_id,status,created,modified) VALUES (?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
                $values,
            );
            $id = (int)$this->db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
            $this->db->execute('INSERT INTO material_exam_versions (learning_purpose,sort_order,material_id,
                exam_version_id) VALUES (?,?,?,?)', [$purpose, $sort, $id, $exam]);
        }

        return $id;
    }

    /** @param array<string,mixed> $input Form data. */
    private static function field(array $input, string $key, int $limit, bool $required = false): string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value) || mb_strlen($value) > $limit || ($required && trim($value) === '')) {
            throw new AdminDenied('教材の入力項目を確認してください。', 422);
        }

        return trim($value);
    }
}
