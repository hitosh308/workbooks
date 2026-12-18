<?php
declare(strict_types=1);

namespace App\Middleware;

use Cake\Core\Configure;
use Cake\Http\Middleware\CsrfProtectionMiddleware;
use Cake\Http\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class Poc02AccessMiddleware implements MiddlewareInterface
{
    /**
     * Require both environment signals for the isolated PoC.
     */
    public static function enabled(): bool
    {
        return getenv('POC02_ENABLED') === '1' && getenv('APP_ENV') === 'poc02-isolated';
    }

    /**
     * Require HTTPS from server configuration and keep debug tooling outside the PoC.
     */
    public static function allows(ServerRequestInterface $request): bool
    {
        $https = strtolower((string)($request->getServerParams()['HTTPS'] ?? ''));

        return self::enabled() && !Configure::read('debug') && $request->getUri()->getScheme() === 'https' &&
            in_array($https, ['on', '1'], true) && $request->getAttribute('webroot') === '/';
    }

    /**
     * Enforce the PoC gate and select the appropriate CakePHP CSRF middleware.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $controller = $request->getAttribute('params')['controller'] ?? null;
        if ($controller === 'AdminCatalogImport' && $request->getMethod() === 'POST') {
            // PHP discards the entire form, including the CSRF token, when post_max_size is exceeded.
            $limit = ini_parse_quantity((string)ini_get('post_max_size'));
            if ($limit > 0 && (int)$request->getHeaderLine('Content-Length') > $limit) {
                return (new Response())->withStatus(413)->withType('text')
                    ->withStringBody('送信サイズが上限を超えました。JSONは2 MiBまでです。');
            }
        }
        $adminControllers = [
            'AdminAnnouncements', 'AdminAuth', 'AdminAutProduction', 'AdminCatalogImport', 'AdminCategories',
            'AdminContent', 'AdminImports', 'AdminOperations',
        ];
        if (in_array($controller, $adminControllers, true)) {
            return (new CsrfProtectionMiddleware([
                'cookieName' => '__Host-workbooks-admin-csrf',
                'secure' => true,
                'httponly' => true,
                'samesite' => 'Strict',
            ]))->process($request, $handler);
        }

        if (($request->getAttribute('params')['prefix'] ?? null) === 'Poc03') {
            return (new CsrfProtectionMiddleware([
                'cookieName' => '__Host-poc03-csrf',
                'secure' => true,
                'httponly' => true,
                'samesite' => 'Lax',
            ]))->process($request, $handler);
        }

        if (($request->getAttribute('params')['prefix'] ?? null) !== 'Poc02') {
            $response = (new CsrfProtectionMiddleware([
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => $request->getUri()->getScheme() === 'https',
            ]))->process($request, $handler);
            // A first visit to a public page can issue a browser-specific CSRF cookie.
            if (
                $response instanceof Response && $response->getCookieCollection()->has('csrfToken')
                && !str_contains($response->getHeaderLine('Cache-Control'), 'no-store')
            ) {
                return $response->withHeader('Cache-Control', 'private, no-store');
            }

            return $response;
        }

        if (!self::allows($request)) {
            return new Response(['status' => 404, 'headers' => ['Cache-Control' => 'no-store']]);
        }

        $response = (new CsrfProtectionMiddleware([
            'cookieName' => '__Host-poc02-csrf',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]))->process($request, $handler);

        return $response->withHeader('Cache-Control', 'no-store, private');
    }
}
