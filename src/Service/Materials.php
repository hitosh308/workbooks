<?php
declare(strict_types=1);

namespace App\Service;

use App\Service\Question\QuestionMarkdown;
use App\Service\Question\QuestionMedia;
use Cake\Core\Configure;
use Cake\Database\Connection;

final class Materials
{
    /** Use the same catalog database as the learning screen. */
    public function __construct(private readonly Connection $db)
    {
    }

    public const DETAIL_SCREENS = ['S005', 'S006'];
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
        $allowed = $rakuten ? self::DETAIL_SCREENS : self::SCREENS;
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
     * Choose the first eligible book, course and video in placement order.
     *
     * @return array<int,array<string,mixed>>
     */
    public function forResult(int $exam, string $screen): array
    {
        $selected = ['BOOK' => null, 'UDEMY' => null, 'YOUTUBE' => null];
        foreach ($this->forPlacement($exam, $screen) as $material) {
            $type = match ($material['material_type']) {
                'REFERENCE', 'WORKBOOK' => 'BOOK',
                default => $material['material_type'],
            };
            $selected[$type] ??= $material;
        }

        return array_column(array_filter($selected), null, 'id');
    }

    /**
     * Read eligible materials for the requested placement before presentation limits.
     * When serving an image, repeat the same checks for that material only.
     *
     * @return array<int,array<string,mixed>>
     */
    public function forPlacement(int $exam, string $screen, ?int $material = null): array
    {
        if (!in_array($screen, self::SCREENS, true)) {
            return [];
        }

        return $this->published($exam, $screen, $material);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function published(int $exam, string $screen, ?int $material): array
    {
        $standard = $screen === 'S005' ? 'AND e.id=c.default_exam_version_id' : '';
        $onlyMaterial = $material === null ? '' : 'AND m.id=?';
        $rows = $this->db->execute("SELECT m.id,m.code,m.title,m.material_type,m.publisher,m.edition,m.isbn,
            m.description,m.presenter_name,m.duration_seconds,m.provider_item_key,m.canonical_url,m.source_url,
            m.checked_on,DATE(UTC_TIMESTAMP() + INTERVAL 9 HOUR) AS today,
            map.learning_purpose,l.provider,l.affiliate_url,l.affiliate_html,
            c.code AS certification_code,c.name AS certification,e.code AS exam_code,e.name AS version,
            a.alt_text,a.id AS image_id,a.storage_path,a.mime_type,a.content_hash,
            m.material_image_id,i.alt_text AS approved_alt_text,i.mime_type AS approved_mime_type
            FROM material_exam_versions map JOIN exam_versions e ON e.id=map.exam_version_id
            JOIN certifications c ON c.id=e.certification_id JOIN materials m ON m.id=map.material_id
            LEFT JOIN material_links l ON l.material_id=m.id AND m.material_type<>'YOUTUBE'
                AND l.status='PUBLISHED' AND l.checked_at<=UTC_TIMESTAMP(6)
            LEFT JOIN media_assets a ON a.id=m.image_asset_id AND a.status='PUBLISHED' AND a.media_type='IMAGE'
                AND TRIM(a.rights_notes)<>'' AND TRIM(a.alt_text)<>'' AND m.material_type IN ('REFERENCE','WORKBOOK')
            LEFT JOIN material_images i ON i.id=m.material_image_id
            WHERE e.id=? AND c.status='PUBLISHED' AND e.status='PUBLISHED' AND m.status='PUBLISHED'
                AND m.material_type IN ('REFERENCE','WORKBOOK','UDEMY','YOUTUBE')
                AND (l.id IS NOT NULL OR m.canonical_url IS NOT NULL)
                $standard $onlyMaterial
            ORDER BY map.sort_order,m.id,l.sort_order,l.id", $material === null ? [$exam] : [$exam, $material])
            ->fetchAll('assoc');
        $materials = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $materials[$id] ??= $row + ['links' => [], 'exam' => $exam];
            $provider = $row['provider'];
            $url = $row['affiliate_url'];
            $html = $row['affiliate_html'];
            if (
                is_string($provider) && is_string($url) && self::approved($provider, $url, $row['code'], $screen, $html)
            ) {
                $materials[$id]['links'][] = ['label' => $provider, 'url' => $url, 'html' => $html];
            }
        }
        $products = [];
        foreach ($materials as $id => $row) {
            $type = $row['material_type'];
            if (in_array($type, ['UDEMY', 'YOUTUBE'], true) && !self::confirmedVideo($row)) {
                unset($materials[$id]);
            } elseif ($type !== 'YOUTUBE' && !$row['links']) {
                if (self::confirmedProduct($row)) {
                    $products[$id] = $row['canonical_url'];
                } else {
                    unset($materials[$id]);
                }
            }
        }
        $materials = array_diff_key($materials, MaterialCanonicalUrl::registeredOffers($this->db, $products));
        $images = new MaterialImages($this->db);
        foreach ($materials as $id => $row) {
            if ($row['material_image_id'] !== null) {
                $row['image_path'] = $images->publishedPath($id);
                $row['image_id'] = $row['image_path'] !== null ? $row['material_image_id'] : null;
                $row['alt_text'] = $row['image_path'] !== null ? $row['approved_alt_text'] : null;
                $row['mime_type'] = $row['approved_mime_type'];
            } elseif ($row['image_id'] !== null) {
                $row['image_path'] = QuestionMedia::imagePath(
                    $row['storage_path'],
                    $row['mime_type'],
                    $row['content_hash'],
                );
                if ($row['image_path'] === null) {
                    $row['image_id'] = $row['alt_text'] = null;
                }
            }
            $materials[$id] = $row;
        }

        return $materials;
    }

    /**
     * @param array<string,mixed> $row Material whose publication was approved.
     */
    private static function confirmedVideo(array $row): bool
    {
        $key = $row['provider_item_key'];
        $canonical = $row['canonical_url'];
        if (!self::confirmedSource($row) || !is_string($key)) {
            return false;
        }

        return $row['material_type'] === 'YOUTUBE'
            ? preg_match('/\A[A-Za-z0-9_-]{11}\z/', $key) === 1
                && $canonical === 'https://www.youtube.com/watch?v=' . $key
            : preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $key) === 1
                && ($canonical === null || MaterialCanonicalUrl::isUdemyCourse($canonical));
    }

    /** @param array<string,mixed> $row Material whose publication was approved. */
    private static function confirmedProduct(array $row): bool
    {
        return is_string($row['canonical_url']) && self::confirmedSource($row)
            && MaterialCanonicalUrl::isAllowed($row['material_type'], $row['canonical_url']);
    }

    /** @param array<string,mixed> $row Material whose publication was approved. */
    private static function confirmedSource(array $row): bool
    {
        return $row['checked_on'] !== null && $row['checked_on'] <= $row['today']
            && is_string($row['source_url']) && QuestionMarkdown::isAllowedLink($row['source_url']);
    }
}
