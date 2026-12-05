<?php
declare(strict_types=1);

use App\Middleware\RestoreDrainMiddleware;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

require 'vendor/autoload.php';
require 'config/bootstrap.php';

$handler = new class implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        fwrite(STDOUT, "entered\n");
        fgets(STDIN);

        return new Response();
    }
};
$response = (new RestoreDrainMiddleware())->process(new ServerRequest(['url' => '/pages/home']), $handler);
exit($response->getStatusCode() === 200 ? 0 : 1);
