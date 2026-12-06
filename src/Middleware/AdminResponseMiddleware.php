<?php
declare(strict_types=1);

namespace App\Middleware;

use Cake\Core\Configure;
use Cake\Core\Exception\HttpErrorCodeInterface;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

final class AdminResponseMiddleware implements MiddlewareInterface
{
    /** Protect responses including routing, CSRF and storage failures. */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request instanceof ServerRequest ? $request->getPath() : $request->getUri()->getPath();
        if (!preg_match('~^/(?:api/v1/)?admin(?:/|$)~', rawurldecode($path))) {
            return $handler->handle($request);
        }
        try {
            $https = strtolower((string)($request->getServerParams()['HTTPS'] ?? ''));
            $secure = in_array($https, ['on', '1'], true) && $request->getUri()->getScheme() === 'https';
            $response = $secure && !Configure::read('debug')
                ? $handler->handle($request) : (new Response())->withStatus(403);
        } catch (Throwable $error) {
            $code = $error instanceof HttpErrorCodeInterface ? $error->getCode() : 503;
            $response = (new Response())->withStatus($code >= 400 && $code <= 599 ? $code : 503)
                ->withType('text')->withStringBody('処理できませんでした。管理者ログイン画面からやり直してください。');
        }

        return $response->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('Referrer-Policy', 'no-referrer')->withHeader('X-Robots-Tag', 'noindex')
            ->withHeader('X-Frame-Options', 'DENY')->withHeader('X-Content-Type-Options', 'nosniff');
    }
}
