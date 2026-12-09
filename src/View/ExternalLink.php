<?php
declare(strict_types=1);

namespace App\View;

use Cake\Routing\Router;

final class ExternalLink
{
    /**
     * @param string $url Destination already accepted by the caller's URL policy.
     * @param string $rel Existing link relationship tokens.
     * @return array<string, string>
     */
    public static function attributes(string $url, string $rel = ''): array
    {
        $destination = parse_url($url);
        $scheme = $destination['scheme'] ?? null;
        $attributes = $rel === '' ? [] : ['rel' => $rel];
        if (!isset($destination['host']) || !in_array($scheme, ['http', 'https'], true)) {
            return $attributes;
        }

        $site = parse_url(Router::fullBaseUrl());
        $defaultPort = $scheme === 'https' ? 443 : 80;
        if (
            isset($site['host']) && $scheme === ($site['scheme'] ?? null)
            && strcasecmp(rtrim($destination['host'], '.'), rtrim($site['host'], '.')) === 0
            && ($destination['port'] ?? $defaultPort) === ($site['port'] ?? $defaultPort)
        ) {
            return $attributes;
        }

        $tokens = preg_split('/\s+/', $rel, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return [
            'target' => '_blank',
            'rel' => implode(' ', array_unique([...$tokens, 'noopener'])),
            'class' => 'ui-external-link',
            'aria-description' => '別タブで開きます',
        ];
    }
}
