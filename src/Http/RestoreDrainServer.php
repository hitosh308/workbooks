<?php
declare(strict_types=1);

namespace App\Http;

use App\Middleware\RestoreDrainMiddleware;
use Cake\Http\ResponseEmitter;
use Cake\Http\Server;
use Cake\Http\ServerRequestFactory;
use Psr\Http\Message\ResponseInterface;

final class RestoreDrainServer extends Server
{
    private bool $bootstrapped = false;

    /** Hold the permit through response streaming, session close and CakePHP termination callbacks. */
    public function serve(): void
    {
        $this->bootstrap();
        $request = ServerRequestFactory::fromGlobals();
        $emitted = false;
        $response = (new RestoreDrainMiddleware())->protect(
            $request,
            function () use ($request, &$emitted): ResponseInterface {
                $response = $this->run($request);
                $this->emit($response);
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
