<?php
declare(strict_types=1);

namespace App\Service;

final class RakutenTextLink
{
    public const PROVIDER = 'rakuten';
    public const HTML_LIMIT = 8192;
    public const URL_LIMIT = 2048;

    private const HOST = 'hb.afl.rakuten.co.jp';

    /** The public URL renderer must not regenerate legacy Rakuten links. */
    public static function requiresHtml(string $provider, string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);

        return strcasecmp($provider, self::PROVIDER) === 0
            || (is_string($host) && strcasecmp(rtrim($host, '.'), self::HOST) === 0);
    }

    /**
     * Recognize the supported text-only source syntax without an HTML parser's error recovery.
     * Return the browser's href for campaign checks. The caller retains the original source.
     */
    public static function href(string $html): ?string
    {
        if (
            strlen($html) > self::HTML_LIMIT || preg_match('/\p{Cc}/u', $html) !== 0
            || !preg_match('/\A<a((?: +(?:href|target|rel|style)="[^"<>]*"){4}) *>([^<>]+)<\/a>\z/u', $html, $tag)
        ) {
            return null;
        }

        preg_match_all('/ (href|target|rel|style)="([^"]*)"/', $tag[1], $attributes, PREG_SET_ORDER);
        $attributes = array_column($attributes, 2, 1);
        if (
            count($attributes) !== 4 || $attributes['target'] !== '_blank'
            || $attributes['rel'] !== 'nofollow sponsored noopener'
            || $attributes['style'] !== 'word-wrap:break-word;'
        ) {
            return null;
        }

        $sourceText = $tag[2];
        $title = html_entity_decode($sourceText, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (
            preg_match('/&(?=[A-Za-z0-9#])(?!(?:[A-Za-z][A-Za-z0-9]*|#[0-9]+|#[xX][0-9A-Fa-f]+);)/', $sourceText)
            || str_contains($title, '&#') || preg_match('/\p{Cc}/u', $title) !== 0
            || !preg_match('/[^\p{Z}\p{C}]/u', $title)
        ) {
            return null;
        }

        $url = str_replace('&amp;', '&', $attributes['href']);
        if (
            strlen($url) > self::URL_LIMIT || preg_match('/[\x00-\x1f\x7f]/', rawurldecode($url))
            || !preg_match(
                '~\Ahttps://hb\.afl\.rakuten\.co\.jp/ichiba/[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*/?\?(.+)\z~',
                $url,
                $link,
            )
        ) {
            return null;
        }

        $pattern = "#\A([A-Za-z0-9_]+)=((?:[-A-Za-z0-9._~!$'()*+,=:@/?]|%[A-Fa-f0-9]{2})*)\z#";
        $query = [];
        foreach (explode('&', $link[1]) as $parameter) {
            if (!preg_match($pattern, $parameter, $pair) || isset($query[$pair[1]])) {
                return null;
            }
            $query[$pair[1]] = $pair[2];
        }

        return ($query['link_type'] ?? null) === 'text' ? $url : null;
    }
}
