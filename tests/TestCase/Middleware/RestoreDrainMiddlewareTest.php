<?php
declare(strict_types=1);

namespace App\Test\TestCase\Middleware;

use App\Middleware\RestoreDrainMiddleware;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\TestSuite\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class RestoreDrainMiddlewareTest extends TestCase
{
    public function testUnavailableApiKeepsTheServiceUnavailableResponseContract(): void
    {
        $previous = getenv('WITHDRAWAL_ADMISSION');
        putenv('WITHDRAWAL_ADMISSION=invalid');
        try {
            $handler = new class implements RequestHandlerInterface {
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return new Response();
                }
            };
            $response = (new RestoreDrainMiddleware())->process(
                new ServerRequest(['url' => '/api/v1/learning-sessions']),
                $handler,
            );
            $payload = json_decode((string)$response->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(503, $response->getStatusCode());
            $this->assertStringContainsString('application/json', $response->getHeaderLine('Content-Type'));
            $this->assertSame('SERVICE_UNAVAILABLE', $payload['error']['code']);
            $this->assertNotEmpty($payload['error']['request_id']);
        } finally {
            putenv($previous === false ? 'WITHDRAWAL_ADMISSION' : 'WITHDRAWAL_ADMISSION=' . $previous);
        }
    }
}
