<?php
declare(strict_types=1);

namespace App\Service\Release;

use Cake\Http\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class GuestAssets
{
    public const ALLOW = '~\A(?:css/[a-zA-Z0-9_/-]+\.css|js/[a-zA-Z0-9_/-]+\.js|'
        . 'img/[a-zA-Z0-9_/-]+\.(?:png|webp|jpe?g)|'
        . 'vendor/[a-zA-Z0-9_-]+-[0-9.]+/(?:[a-zA-Z0-9_-]+(?:\.min)?\.(?:css|js)|LICENSE))\z~';

    /** Stream only files on the deployment allowlist, under the same permit as the application. */
    public static function response(ServerRequestInterface $request): ?ResponseInterface
    {
        if (!ReleaseMode::productionGuest()) {
            return null;
        }
        $path = ltrim($request->getUri()->getPath(), '/');
        if (!preg_match(self::ALLOW, $path)) {
            return null;
        }
        $response = (new Response())->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
        $file = WWW_ROOT . $path;
        if (
            !in_array($request->getMethod(), ['GET', 'HEAD'], true)
            || realpath($file) !== $file || !is_file($file) || (lstat($file)['nlink'] ?? 0) !== 1
        ) {
            return $response->withStatus(404);
        }

        return $response->withFile($file);
    }
}
