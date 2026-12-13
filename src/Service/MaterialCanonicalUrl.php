<?php
declare(strict_types=1);

namespace App\Service;

use App\Service\Question\QuestionMarkdown;
use Cake\Core\Configure;
use Cake\Database\Connection;
use GuzzleHttp\Psr7\UriResolver;

final class MaterialCanonicalUrl
{
    private const TRACKING_HOSTS = [
        'a8.net', 'accesstrade.net', 'afi-b.com', 'affiliate-b.com', 'afl.rakuten.co.jp', 'al.dmm.com',
        'amazon-adsystem.com', 'amzn.asia', 'amzn.to', 'awin1.com', 'bit.ly', 'doubleclick.net', 'geni.us',
        'goo.gl', 'googleadservices.com', 'j-a-net.jp',
        'linksynergy.com', 'moshimo.com', 'partnerize.com', 'prf.hn', 'pxf.io', 'r10.to', 'sjv.io',
        't.co', 'tinyurl.com', 'valuecommerce.com', 'valuecommerce.ne.jp', 'viglink.com',
    ];

    /** Check the established Udemy course URL format. */
    public static function isUdemyCourse(string $url): bool
    {
        return preg_match('~\Ahttps://(?:www\.)?udemy\.com/course/[A-Za-z0-9_-]+/?\z~', $url) === 1;
    }

    /** Validate a direct product or course link without making an outbound request. */
    public static function isAllowed(string $type, string $url): bool
    {
        if (strlen($url) > RakutenTextLink::URL_LIMIT || !QuestionMarkdown::isAllowedLink($url)) {
            return false;
        }
        $direct = match ($type) {
            'REFERENCE', 'WORKBOOK' => self::isBookPage($url),
            'UDEMY' => self::isUdemyCourse($url),
            default => false,
        };
        if (!$direct) {
            return false;
        }

        foreach ((array)Configure::read('Materials.campaigns') as $campaign) {
            if (!is_array($campaign)) {
                continue;
            }
            $known = array_merge(
                (array)($campaign['urls'] ?? []),
                array_column((array)($campaign['placements'] ?? []), 'url'),
            );
            foreach ($known as $offer) {
                if (is_string($offer) && self::matchesOffer($url, $offer)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Compare a canonical URL with a candidate or configured advertisement. */
    public static function matchesOffer(string $canonical, string $offer): bool
    {
        return self::comparisonKey($canonical) === self::comparisonKey($offer);
    }

    /**
     * Find canonical URLs that match any saved seller, including suspended and unapproved sellers.
     *
     * @param array<int,string> $urls Validated canonical URLs, keyed by material ID when available.
     * @return array<int,string>
     */
    public static function registeredOffers(Connection $db, array $urls): array
    {
        if (!$urls) {
            return [];
        }
        $origins = array_values(array_unique(array_map(
            static fn(string $url): string => 'https://' . strtolower((string)parse_url($url, PHP_URL_HOST)),
            $urls,
        )));
        $parameters = implode(',', array_fill(0, count($origins), '?'));
        $rows = $db->execute(
            "SELECT affiliate_url FROM material_links
             WHERE TRIM(TRAILING '.' FROM SUBSTRING_INDEX(affiliate_url, '/', 3)) IN ($parameters)",
            $origins,
        );
        $known = [];
        while ($row = $rows->fetch('assoc')) {
            $known[self::comparisonKey($row['affiliate_url'])] = true;
        }

        return array_filter($urls, static fn(string $url): bool => isset($known[self::comparisonKey($url)]));
    }

    /** Align case, encoded paths and optional trailing slashes for advertisement comparisons. */
    private static function comparisonKey(string $url): string
    {
        $parts = parse_url($url);
        $host = rtrim($parts['host'] ?? '', '.');
        $path = UriResolver::removeDotSegments(rawurldecode($parts['path'] ?? ''));
        $query = isset($parts['query']) ? '?' . rawurldecode($parts['query']) : '';

        return strtolower($host . rtrim($path, '/') . $query);
    }

    /** Require a page path and allow only a product identifier when a publisher uses a query. */
    private static function isBookPage(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';
        if (
            isset($parts['port']) || isset($parts['fragment'])
            || !preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+(?:[a-z]{2,}|xn--[a-z0-9-]+)\z/', $host)
            || preg_match('/\A(?:adclick|ads|afl|affiliate|click|redirect|track|tracking|trk)\./', $host)
            || preg_match('/%(?:[0-7][0-9a-f]|(?![0-9a-f]{2}))/i', $path)
        ) {
            return false;
        }
        foreach (self::TRACKING_HOSTS as $tracking) {
            if ($host === $tracking || str_ends_with($host, '.' . $tracking)) {
                return false;
            }
        }
        $path = rawurldecode($path);

        return preg_match('#\A(?:/[\p{L}\p{M}\p{N}._~+,()-]+)+(?:/(?:id|isbn)=[A-Za-z0-9_-]+)?/?\z#u', $path) === 1
            && !preg_match('#/(?:\.{1,2}(?:/|\z)|(?:aclk|adclick|aff|affiliates?|click|go|link|out|r|redir(?:ect)?'
                . '|slredirect|track(?:ing)?)(?:[/.]|\z))#i', $path)
            && (!isset($parts['query']) || preg_match(
                '/\A(?:id|isbn(?:13)?|(?:book|goods|item|product)_?(?:id|code))=[A-Za-z0-9_-]+\z/i',
                $parts['query'],
            ));
    }
}
