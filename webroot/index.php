<?php
declare(strict_types=1);

use App\Application;
use App\Http\RestoreDrainServer;
use App\Middleware\RestoreDrainMiddleware;
use App\Service\Deletion\MemberAdmission;
use App\Service\Release\ReleaseMode;
use Cake\Http\ResponseEmitter;
use Cake\Http\Server;

require_once dirname(__DIR__) . '/vendor/autoload.php';
try {
    require_once dirname(__DIR__) . '/config/environment.php';
} catch (Throwable) {
    $path = explode('?', (string)($_SERVER['REQUEST_URI'] ?? ''), 2)[0];
    (new ResponseEmitter())->emit(RestoreDrainMiddleware::unavailable($path));

    return;
}
if (PHP_SAPI === 'cli-server') {
    $_SERVER['PHP_SELF'] = '/index.php';
}

$app = new Application(dirname(__DIR__) . '/config');
if (ReleaseMode::guarded() || MemberAdmission::drainRequired()) {
    (new RestoreDrainServer($app))->serve();

    return;
}
$server = new Server($app);
$server->emit($server->run());
