<?php
declare(strict_types=1);

namespace App\Http;

use App\Middleware\RestoreDrainMiddleware;
use App\Service\Release\GuestAssets;
use Cake\Http\ResponseEmitter;
use Cake\Http\Server;
use Cake\Http\ServerRequestFactory;
use Psr\Http\Message\ResponseInterface;
use Throwable;

final class RestoreDrainServer extends Server
{
    private bool $bootstrapped = false;

    /** Hold the permit through response streaming, session close and CakePHP termination callbacks. */
    public function serve(): void
    {
        try {
            $this->bootstrap();
        } catch (Throwable) {
            $path = explode('?', (string)($_SERVER['REQUEST_URI'] ?? ''), 2)[0];
            (new ResponseEmitter())->emit(RestoreDrainMiddleware::unavailable($path));

            return;
        }
        $request = ServerRequestFactory::fromGlobals();
        $emitted = false;
        $response = (new RestoreDrainMiddleware())->protect(
            $request,
            function () use ($request, &$emitted): ResponseInterface {
                $asset = GuestAssets::response($request);
                $response = $asset ?? $this->run($request);
                if ($asset === null) {
                    $this->emit($response);
                } else {
                    (new ResponseEmitter())->emit($response);
                }
                $emitted = true;

                return $response;
            },
        );
        if (!$emitted) {
            (new ResponseEmitter())->emit($response);
        }
    }

    /** Bootstrap once so the drain boundary can use the configured DB before dispatch. */
    protected function bootstrap(): void
    {
        if (!$this->bootstrapped) {
            parent::bootstrap();
            $this->bootstrapped = true;
        }
    }
}
