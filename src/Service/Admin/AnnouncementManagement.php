<?php
declare(strict_types=1);

namespace App\Service\Admin;

use App\Service\Announcements;
use Cake\Database\Connection;
use DateTimeImmutable;
use DateTimeZone;

final class AnnouncementManagement
{
    public const STATUSES = [
        'DRAFT' => '下書き', 'PUBLISHED' => '公開中', 'STOPPED' => '公開停止',
        'SCHEDULED' => '予約公開', 'ENDED' => '公開終了',
    ];

    /** Share the transaction with the existing administrator authentication and audit service. */
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return list<array<string,mixed>> */
    public function listing(): array
    {
        return array_values($this->db->execute("SELECT id, category, title, starts_at, ends_at,
            CASE WHEN status='PUBLISHED' AND starts_at>UTC_TIMESTAMP() THEN 'SCHEDULED'
                WHEN status='PUBLISHED' AND ends_at<=UTC_TIMESTAMP() THEN 'ENDED'
                ELSE status END AS display_status
            FROM announcements ORDER BY id DESC")->fetchAll('assoc'));
    }

    /** @return array<string,mixed> */
    public function form(string $id): array
    {
        $row = $id === '' ? null : $this->find($id);
        $fields = [
            'category' => '', 'title' => '', 'body' => '', 'related_url' => '', 'starts_at' => '', 'ends_at' => '',
        ];
        if ($row !== null) {
            $fields = array_replace($fields, array_intersect_key($row, $fields), [
                'starts_at' => Announcements::jst($row['starts_at'], 'Y-m-d\TH:i:s'),
                'ends_at' => Announcements::jst($row['ends_at'], 'Y-m-d\TH:i:s'),
            ]);
        }

        return $fields + [
            'id' => $id,
            'status' => $row['status'] ?? 'DRAFT',
            'revision' => $row === null ? '' : PresentationCatalog::digest($row),
        ];
    }

    /**
     * Apply the transition after authorization. The row lock makes the status and revision checks atomic.
     *
     * @param string $operation Requested transition.
     * @param string $id Announcement ID or an empty string for creation.
     * @param array<string,mixed> $input Submitted form.
     * @return array{id:int}
     */
    public function apply(string $operation, string $id, array $input): array
    {
        $before = $id === '' ? null : $this->find($id, true);
        $status = $before['status'] ?? 'DRAFT';
        if ($operation === 'draft' && $status !== 'DRAFT') {
            throw new AdminDenied('下書きのみこの操作で保存できます。', 409);
        }
        if (
            $before !== null && (!is_string($input['revision'] ?? null)
            || !hash_equals(PresentationCatalog::digest($before), $input['revision']))
        ) {
            throw new AdminDenied('別の操作で更新されました。一覧から開き直してください。', 409);
        }

        if ($operation === 'stop') {
            if ($status !== 'PUBLISHED') {
                throw new AdminDenied('公開・予約中のお知らせを選んでください。', 409);
            }
            $values = ['status' => 'STOPPED'];
        } else {
            $values = $this->fields($input);
            $values['status'] = $operation === 'draft' ? 'DRAFT' : 'PUBLISHED';
            if ($operation === 'publish') {
                $now = (string)$this->db->execute('SELECT UTC_TIMESTAMP()')->fetchColumn(0);
                $values['starts_at'] ??= $now;
                if ($status !== 'PUBLISHED' && $values['ends_at'] !== null && $values['ends_at'] <= $now) {
                    throw new AdminDenied('公開終了日時には未来の日時を指定してください。', 422);
                }
            }
            if (
                $values['ends_at'] !== null && $values['starts_at'] !== null
                && $values['ends_at'] <= $values['starts_at']
            ) {
                throw new AdminDenied('公開終了日時は公開開始日時より後にしてください。', 422);
            }
        }
        $values['modified'] = $this->db->execute('SELECT UTC_TIMESTAMP(6)')->fetchColumn(0);
        if ($before === null) {
            $id = $this->db->insert('announcements', $values)->lastInsertId();
        } else {
            $this->db->update('announcements', $values, ['id' => $id]);
        }

        return ['id' => (int)$id];
    }

    /** @return array<string,mixed> */
    private function find(string $id, bool $lock = false): array
    {
        $row = $this->db->execute(
            'SELECT * FROM announcements WHERE id=?' . ($lock ? ' FOR UPDATE' : ''),
            [$id],
        )->fetch('assoc');
        if ($row === false) {
            throw new AdminDenied('お知らせが見つかりません。', 404);
        }

        return $row;
    }

    /**
     * @param array<string,mixed> $input Submitted form.
     * @return array{category:string,title:string,body:string,starts_at:?string,ends_at:?string,related_url:?string}
     */
    private function fields(array $input): array
    {
        $category = $input['category'] ?? null;
        if (!is_string($category) || !isset(Announcements::CATEGORIES[$category])) {
            throw new AdminDenied('カテゴリを選択してください。', 422);
        }

        $link = $input['related_url'] ?? '';
        if (!is_string($link) || strlen($link) > 2048 || ($link !== '' && !Announcements::safeLink($link))) {
            throw new AdminDenied('関連リンクにはサイト内のパスまたはHTTPSのURLを入力してください。', 422);
        }

        return [
            'category' => $category,
            'title' => self::text($input['title'] ?? null, 160, 'タイトル'),
            'body' => str_replace(["\r\n", "\r"], "\n", self::text($input['body'] ?? null, 8000, '本文')),
            'starts_at' => self::date($input['starts_at'] ?? '', '公開開始日時'),
            'ends_at' => self::date($input['ends_at'] ?? '', '公開終了日時'),
            'related_url' => $link === '' ? null : $link,
        ];
    }

    /** Validate plain text before storing it. */
    private static function text(mixed $value, int $length, string $label): string
    {
        if (
            !is_string($value) || trim($value) === '' || !mb_check_encoding($value, 'UTF-8')
            || mb_strlen($value) > $length || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)
            || preg_match('~<(?:/?[a-z][a-z0-9:-]*(?=[\s/>])|[!?])~i', $value)
        ) {
            throw new AdminDenied($label . 'をHTMLを含まない' . $length . '文字以内のテキストで入力してください。', 422);
        }

        return trim($value);
    }

    /** Parse the exact datetime-local syntax in JST and store it in UTC. */
    private static function date(mixed $value, string $label): ?string
    {
        if ($value === '') {
            return null;
        }
        if (is_string($value) && preg_match('/\A[1-9][0-9]{3}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?\z/', $value)) {
            $format = strlen($value) === 16 ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s';
            $jst = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('Asia/Tokyo'));
            if ($jst !== false && $jst->format($format) === $value && $value >= '1000-01-02') {
                return $jst->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
        }

        throw new AdminDenied($label . 'を正しい日時（JST）で入力してください。', 422);
    }
}
