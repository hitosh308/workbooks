<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Service\Account\LoginSessionFiles;
use App\Service\Account\MemberSessions;
use App\Service\Deletion\MemberAdmission;
use App\Service\Release\GuestAdmission;
use App\Service\Release\ReleaseMode;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\Routing\Exception\MissingRouteException;
use Cake\Utility\Text;
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Throwable;

final class RestoreDrainMiddleware implements MiddlewareInterface
{
    /** Hold the existing publication permit around all requests handled by CakePHP. */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $this->protect($request, function () use ($request, $handler): ResponseInterface {
            if (!ReleaseMode::guest()) {
                return $handler->handle($request);
            }
            $cookies = $request->getCookieParams();
            unset($cookies[MemberSessions::COOKIE], $cookies[LoginSessionFiles::COOKIE]);
            $request = $request->withCookieParams($cookies)->withoutHeader('Cookie')
                ->withoutAttribute('memberAuthentication')->withoutAttribute('memberLogoutContext');
            try {
                return $handler->handle($request)->withHeader('Cache-Control', 'private, no-store');
            } catch (MissingRouteException | NotFoundException) {
                return self::denied($request->getUri()->getPath(), 404);
            }
        });
    }

    /**
     * Apply the same drain boundary to middleware and the HTTP entry point.
     *
     * @param \Closure():\Psr\Http\Message\ResponseInterface $work Entire protected response operation.
     */
    public function protect(ServerRequestInterface $request, Closure $work): ResponseInterface
    {
        $release = ReleaseMode::guarded();
        if (!$release && !MemberAdmission::drainRequired()) {
            return $work();
        }
        $entered = false;
        try {
            if ($release) {
                if (!ReleaseMode::productionGuest()) {
                    ReleaseMode::requireGuestFixture();
                }
            }
            $db = ConnectionManager::get('default');
            if (!$db instanceof Connection) {
                throw new RuntimeException('Admission database unavailable');
            }

            $admit = static function () use ($work, &$entered): ResponseInterface {
                $entered = true;

                return $work();
            };

            return $release ? GuestAdmission::run($db, $admit) : MemberAdmission::drainBoundary($db, $admit);
        } catch (Throwable $error) {
            if ($entered) {
                throw $error;
            }

            $path = $request instanceof ServerRequest ? $request->getPath() : $request->getUri()->getPath();

            return self::unavailable($path);
        }
    }

    /** Use the same private response when configuration could not finish bootstrapping. */
    public static function unavailable(string $path): ResponseInterface
    {
        return self::denied($path, 503);
    }

    /** Return the generic application error contract without exposing an admission failure. */
    private static function denied(string $path, int $status): ResponseInterface
    {
        $response = (new Response())->withStatus($status)->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff')->withHeader('X-Robots-Tag', 'noindex');
        if (preg_match('~\A/(?:admin/)?api(?:/|$)~', $path)) {
            return $response->withType('json')->withStringBody(json_encode([
                'error' => [
                    'code' => $status === 404 ? 'NOT_FOUND' : 'SERVICE_UNAVAILABLE',
                    'message' => 'リクエストを処理できませんでした。',
                    'request_id' => Text::uuid(),
                ],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        }

        return $response->withType('text')
            ->withStringBody($status === 404 ? 'Not found.' : 'Service temporarily unavailable.');
    }
}
