<?php
declare(strict_types=1);

namespace App\Service;

use App\Service\Question\QuestionMarkdown;
use Cake\Database\Connection;
use DateTimeImmutable;
use DateTimeZone;

final class Announcements
{
    public const CATEGORIES = [
        'catalog' => '資格・問題集',
        'features' => '機能改善',
        'maintenance' => 'メンテナンス',
        'other' => 'その他',
    ];
    public const PAGE_SIZE = 20;

    private const PUBLIC_PERIOD = "status='PUBLISHED' AND starts_at<=UTC_TIMESTAMP()
        AND (ends_at IS NULL OR ends_at>UTC_TIMESTAMP())";

    /** Use the default writer so publication and suspension are visible immediately after commit. */
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return list<array<string,mixed>> */
    public function publicPage(?string $category, int $page): array
    {
        $offset = ($page - 1) * self::PAGE_SIZE;
        $conditions = self::PUBLIC_PERIOD;
        $params = [];
        if ($category !== null) {
            $conditions .= ' AND category=?';
            $params[] = $category;
        }

        return array_values($this->db->execute(
            'SELECT id, category, title, starts_at, COUNT(*) OVER () AS total FROM announcements
            WHERE ' . $conditions . ' ORDER BY starts_at DESC, id DESC LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . $offset,
            $params,
        )->fetchAll('assoc'));
    }

    /** @return array<string,mixed>|null */
    public function published(string $id): ?array
    {
        $row = $this->db->execute(
            'SELECT id, category, title, starts_at, body, related_url FROM announcements WHERE id=? AND '
            . self::PUBLIC_PERIOD,
            [$id],
        )->fetch('assoc');

        return $row === false ? null : $row;
    }

    /** Convert a stored UTC datetime for display or use in a datetime-local input. */
    public static function jst(?string $utc, string $format = 'Y/m/d H:i:s'): string
    {
        return $utc === null ? '' : (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('Asia/Tokyo'))->format($format);
    }

    /** Permit a root-relative path on this site or a validated HTTPS URL. */
    public static function safeLink(string $url): bool
    {
        $decoded = rawurldecode($url);
        if (
            !mb_check_encoding($url, 'UTF-8')
            || preg_match('/[\x00-\x20\x7f]/', $decoded)
            || str_contains($decoded, '\\')
        ) {
            return false;
        }

        return (str_starts_with($url, '/') && !str_starts_with($decoded, '//'))
            || QuestionMarkdown::isAllowedLink($url);
    }
}
