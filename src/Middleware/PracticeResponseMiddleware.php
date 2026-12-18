<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Error\UiExceptionRenderer;
use App\Service\Account\LoginSessionFiles;
use App\Service\Account\MemberAuthException;
use App\Service\Account\MemberAuthStatus;
use App\Service\Account\MemberSessions;
use App\Service\Account\WithdrawalReauthentication;
use App\Service\Deletion\MemberAdmission;
use App\Service\Practice\DuplicateConflict;
use App\Service\Release\ReleaseMode;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Exception\HttpException;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\Log\Log;
use Cake\Utility\Text;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

final class PracticeResponseMiddleware implements MiddlewareInterface
{
    /**
     * Apply private response headers and suppress raw exercise URLs in error logs.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request Current request.
     * @param \Psr\Http\Server\RequestHandlerInterface $handler Downstream pipeline.
     * @return \Psr\Http\Message\ResponseInterface
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $pattern = '~^/(?:account|question-reports|certification-requests'
            . '|practice|mock-test|review|mypage|questions|learning(?:-bookmarks|-preferences)?'
            . '|api/v1/(?:question-reports|certification-requests'
            . '|learning-sessions|bookmarks|learning-preferences|analytics-consent'
            . '|operation-contexts|history-migrations|review))'
            . '(?:/|$)~';
        if (!$request instanceof ServerRequest) {
            return $handler->handle($request);
        }
        $catalog = $request->getParam('controller') === 'Catalog';
        $public = $catalog || $request->getParam('controller') === 'Announcements';
        $token = $request->getCookie(MemberSessions::COOKIE);
        if ($catalog && $token === null && (!MemberAdmission::required() || ReleaseMode::guest())) {
            return $handler->handle($request)->withAddedHeader('Vary', 'Cookie');
        }
        if (!$public && !preg_match($pattern, $request->getPath())) {
            return $handler->handle($request);
        }
        $login = $request->getParam('controller') === 'MemberAccess'
            && in_array($request->getParam('action'), ['index', 'start', 'callback', 'consent', 'logout'], true);
        try {
            $response = ReleaseMode::guest() ? $handler->handle($request) : (MemberAdmission::required()
                ? $this->admitted($request, $handler, $public, $token, $login)
                : ($login ? LoginSessionFiles::request($request->getSession(), fn() => $handler->handle($request))
                    : $handler->handle(
                        $public && $token !== null ? $this->memberNavigation($request, $token) : $request,
                    )));
        } catch (Throwable $exception) {
            $status = $exception instanceof HttpException ? $exception->getCode() : 500;
            if ($exception instanceof MemberAuthException) {
                MemberSessions::logFailure($exception->status);
            } elseif ($status >= 500 && $status !== 503) {
                Log::error('Learning or account request failed.', ['exceptionType' => $exception::class]);
            }
            if (str_starts_with($request->getPath(), '/api/v1/')) {
                $code = match ($status) {
                    400 => 'INVALID_REQUEST',
                    401 => 'AUTH_REQUIRED',
                    403 => 'ACCESS_DENIED',
                    404 => 'NOT_FOUND',
                    405 => 'METHOD_NOT_ALLOWED',
                    409 => $exception instanceof DuplicateConflict ? 'DUPLICATE_CONFLICT' : 'REVISION_CONFLICT',
                    410 => 'SESSION_EXPIRED',
                    422 => 'VALIDATION_ERROR',
                    429 => 'RATE_LIMIT_EXCEEDED',
                    503 => 'SERVICE_UNAVAILABLE',
                    default => 'INTERNAL_ERROR',
                };
                $response = (new Response())->withType('json')->withStatus($status)->withStringBody(json_encode([
                    'error' => ['code' => $code, 'message' => $exception instanceof MemberAuthException
                        ? $exception->getMessage() : 'リクエストを処理できませんでした。',
                        'request_id' => Text::uuid()],
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                if ($exception instanceof HttpException) {
                    foreach ($exception->getHeaders() as $name => $value) {
                        $response = $response->withHeader($name, $value);
                    }
                }
            } else {
                $response = (new UiExceptionRenderer(
                    $exception,
                    $request->withAttribute('practiceSafeError', $exception instanceof HttpException)
                        ->withAttribute('memberAuthError', $exception instanceof MemberAuthException),
                ))->render();
            }
            if (
                $exception instanceof MemberAuthException && $exception->clearCookie() && $response instanceof Response
            ) {
                $secure = $request->getUri()->getScheme() === 'https';
                $response = $response->withExpiredCookie(MemberSessions::cookie('', $secure));
            }
        }

        $response = $response->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
        if (str_starts_with($request->getPath(), '/account/')) {
            $response = $response->withHeader('Referrer-Policy', 'no-referrer');
        }

        return $public ? $response->withAddedHeader('Vary', 'Cookie')
            : $response->withHeader('X-Robots-Tag', 'noindex');
    }

    /** Keep the permit and generation lock across dispatch, rendering and commits. */
    private function admitted(
        ServerRequest $request,
        RequestHandlerInterface $handler,
        bool $public,
        mixed $token,
        bool $login,
    ): ResponseInterface {
        $db = ConnectionManager::get('default');
        if (!$db instanceof Connection) {
            throw new MemberAuthException(MemberAuthStatus::StorageUnavailable);
        }

        $dispatch = function () use ($request, $handler, $public, $token, $db): ResponseInterface {
            $path = $request->getPath();
            $deferred = ($path === '/account/withdrawal/confirm'
                && WithdrawalReauthentication::finalizationEnabled($db))
                || $request->getParam('controller') === 'HistoryMigrations'
                || in_array(
                    $path,
                    ['/account/login', '/account/login/callback', '/account/login/consent'],
                    true,
                );
            if (!$deferred) {
                $sessions = new MemberSessions($db);
                if ($path === '/account/withdrawal' || str_starts_with($path, '/account/withdrawal/')) {
                    $sessions->protectWithdrawal($token);
                } else {
                    $sessions->protectSession($token);
                }
            }

            $prepared = $public && $token !== null ? $this->memberNavigation($request, $token) : $request;

            return $handler->handle($prepared);
        };

        return MemberAdmission::run(
            $db,
            $login ? fn() => LoginSessionFiles::request($request->getSession(), $dispatch) : $dispatch,
        );
    }

    /**
     * Verify the account navigation on public pages, without renewing the session.
     *
     * @param \Cake\Http\ServerRequest $request Current catalog request.
     * @param mixed $token The untrusted member cookie.
     */
    private function memberNavigation(ServerRequest $request, mixed $token): ServerRequest
    {
        $db = ConnectionManager::get('default');
        if (!$db instanceof Connection) {
            throw new MemberAuthException(MemberAuthStatus::StorageUnavailable);
        }
        $auth = (new MemberSessions($db))->authenticate($token);
        $error = new MemberAuthException($auth->status);
        if ($error->getCode() === 503) {
            throw $error;
        }

        $request = $request->withAttribute('memberAuthentication', $auth);

        return $auth->status === MemberAuthStatus::Authenticated
            ? $request->withAttribute('memberLogoutContext', MemberSessions::browserContext($token)) : $request;
    }
}
