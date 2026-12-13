<?php
declare(strict_types=1);

namespace App\Service;

use App\Service\Question\QuestionMarkdown;
use Cake\Core\Configure;
use Cake\Database\Connection;

final class Materials
{
    /** Use the same catalog database as the learning screen. */
    public function __construct(private readonly Connection $db)
    {
    }

    public const SCREENS = ['S005', 'S006', 'S011', 'S014'];

    /**
     * Require a record for the exact provider, host, URL, material code and surface.
     *
     * @return list<string>
     */
    public static function approvedScreens(string $provider, string $url, string $code, ?string $html): array
    {
        if (
            !preg_match('/\A[A-Za-z0-9_-]{1,32}\z/', $provider)
            || strlen($url) > RakutenTextLink::URL_LIMIT || !QuestionMarkdown::isAllowedLink($url)
        ) {
            return [];
        }
        $campaign = Configure::read('Materials.campaigns.' . $provider);
        $parts = parse_url($url);
        if (
            !is_array($campaign) || !is_array($parts) || isset($parts['pass']) || isset($parts['port'])
            || isset($parts['fragment']) || !is_array($campaign['hosts'] ?? null)
            || !in_array($parts['host'] ?? '', $campaign['hosts'], true)
            || !is_array($campaign['placements'] ?? null)
        ) {
            return [];
        }
        $rakuten = RakutenTextLink::requiresHtml($provider, $url);
        if (
            $rakuten ? ($provider !== RakutenTextLink::PROVIDER || $html === null
            || RakutenTextLink::href($html) !== $url) : $html !== null
        ) {
            return [];
        }
        $allowed = $rakuten ? ['S005', 'S006'] : self::SCREENS;
        $screens = [];
        foreach ($campaign['placements'] as $placement) {
            if (
                is_array($placement) && ($placement['url'] ?? null) === $url
                && ($placement['material_code'] ?? null) === $code
                && is_array($placement['screens'] ?? null) && array_is_list($placement['screens'])
                && !array_filter($placement['screens'], static fn($screen) => !in_array($screen, self::SCREENS, true))
            ) {
                foreach ($placement['screens'] as $screen) {
                    $screens[$screen] = true;
                }
            }
        }

        return array_values(array_filter($allowed, static fn($screen) => isset($screens[$screen])));
    }

    /** Check an individual placement, including the existing public-only Rakuten restriction. */
    public static function approved(string $provider, string $url, string $code, string $screen, ?string $html): bool
    {
        if (
            $html !== null && (
            getenv('APP_ENV') === 'staging'
            || isset($_SERVER['PHP_AUTH_USER']) || strcasecmp($_SERVER['AUTH_TYPE'] ?? '', 'Basic') === 0
            || strncasecmp($_SERVER['HTTP_AUTHORIZATION'] ?? '', 'Basic ', 6) === 0
            )
        ) {
            return false;
        }

        return in_array($screen, self::approvedScreens($provider, $url, $code, $html), true);
    }

    /**
     * Look up only the selected published edition and never expose a book without an approved offer.
     *
     * @return array<int,array<string,mixed>>
     */
    public function forExam(int $exam, string $screen): array
    {
        if (!Configure::read('Materials.campaigns')) {
            return [];
        }
        $rows = $this->db->execute("SELECT m.id,m.code,m.title,m.material_type,m.publisher,m.edition,m.isbn,
            m.description,map.learning_purpose,l.provider,l.affiliate_url,l.affiliate_html,
            c.code AS certification_code,c.name AS certification,e.code AS exam_code,e.name AS version,
            a.alt_text,a.id AS image_id,m.material_image_id,i.alt_text AS approved_alt_text
            FROM material_exam_versions map JOIN exam_versions e ON e.id=map.exam_version_id
            JOIN certifications c ON c.id=e.certification_id JOIN materials m ON m.id=map.material_id
            JOIN material_links l ON l.material_id=m.id
            LEFT JOIN media_assets a ON a.id=m.image_asset_id AND a.status='PUBLISHED' AND a.media_type='IMAGE'
                AND TRIM(a.rights_notes)<>'' AND TRIM(a.alt_text)<>''
            LEFT JOIN material_images i ON i.id=m.material_image_id
            WHERE e.id=? AND c.status='PUBLISHED' AND e.status='PUBLISHED' AND m.status='PUBLISHED'
                AND m.material_type IN ('REFERENCE','WORKBOOK')
                AND l.status='PUBLISHED' AND l.checked_at<=UTC_TIMESTAMP(6)
            ORDER BY map.sort_order,m.id,l.sort_order,l.id", [$exam])->fetchAll('assoc');
        $books = [];
        $images = new MaterialImages($this->db);
        foreach ($rows as $row) {
            $provider = $row['provider'];
            $url = $row['affiliate_url'];
            $html = $row['affiliate_html'];
            if (!self::approved($provider, $url, $row['code'], $screen, $html)) {
                continue;
            }
            $id = (int)$row['id'];
            if (!isset($books[$id])) {
                if ($row['material_image_id'] !== null) {
                    $valid = $images->publishedPath($id) !== null;
                    $row['image_id'] = $valid ? $row['material_image_id'] : null;
                    $row['alt_text'] = $valid ? $row['approved_alt_text'] : null;
                }
                $books[$id] = $row + ['links' => [], 'exam' => $exam];
            }
            $books[$id]['links'][] = ['label' => $provider, 'url' => $url, 'html' => $html];
        }

        return $books;
    }
}
