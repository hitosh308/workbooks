<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Service\Deletion\MemberAdmission;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\Utility\Text;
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
        if (!MemberAdmission::required()) {
            return $handler->handle($request);
        }
        $entered = false;
        try {
            $db = ConnectionManager::get('default');
            if (!$db instanceof Connection) {
                throw new RuntimeException('Admission database unavailable');
            }

            return MemberAdmission::drainBoundary($db, static function () use ($request, $handler, &$entered) {
                $entered = true;

                return $handler->handle($request);
            });
        } catch (Throwable $error) {
            if ($entered) {
                throw $error;
            }

            $path = $request instanceof ServerRequest ? $request->getPath() : $request->getUri()->getPath();
            $response = (new Response())->withStatus(503)->withHeader('Cache-Control', 'private, no-store')
                ->withHeader('X-Content-Type-Options', 'nosniff');
            if (str_starts_with($path, '/api/v1/')) {
                return $response->withType('json')->withStringBody(json_encode([
                    'error' => [
                        'code' => 'SERVICE_UNAVAILABLE',
                        'message' => 'リクエストを処理できませんでした。',
                        'request_id' => Text::uuid(),
                    ],
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            }

            return $response->withType('text')->withStringBody('Service temporarily unavailable.');
        }
    }
}
