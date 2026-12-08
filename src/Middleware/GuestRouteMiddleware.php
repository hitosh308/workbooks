<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Service\Release\ReleaseMode;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class GuestRouteMiddleware implements MiddlewareInterface
{
    /** Permit only explicitly classified routes before request parsing, CSRF and dispatch. */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (
            ReleaseMode::guest() && (!$request instanceof ServerRequest
            || $request->getParam('guestRelease') !== true
            || ($request->getPath() === '/contact' && !in_array(
                $_SERVER['REQUEST_METHOD'] ?? $request->getMethod(),
                ['GET', 'HEAD'],
                true,
            )))
        ) {
            throw new NotFoundException();
        }

        return $handler->handle($request);
    }
}
