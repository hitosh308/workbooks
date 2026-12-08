<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Service\Release\GuestMaintenance;
use App\Service\Release\ReleaseMode;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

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

        if (
            ReleaseMode::productionGuest() && $request instanceof ServerRequest
            && str_starts_with((string)$request->getParam('controller'), 'Admin')
        ) {
            $entered = false;
            try {
                $dispatch = static function () use ($handler, $request, &$entered): ResponseInterface {
                    $entered = true;

                    return $handler->handle($request);
                };

                return GuestMaintenance::media($dispatch);
            } catch (RuntimeException $error) {
                if ($entered) {
                    throw $error;
                }

                return RestoreDrainMiddleware::unavailable($request->getPath());
            }
        }

        return $handler->handle($request);
    }
}
