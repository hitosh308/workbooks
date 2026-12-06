<?php
declare(strict_types=1);

use App\Application;
use App\Http\RestoreDrainServer;
use App\Service\Deletion\MemberAdmission;
use Cake\Http\Server;

require_once dirname(__DIR__) . '/config/environment.php';
require dirname(__DIR__) . '/vendor/autoload.php';

if (PHP_SAPI === 'cli-server') {
    $_SERVER['PHP_SELF'] = '/index.php';
}

$app = new Application(dirname(__DIR__) . '/config');
if (MemberAdmission::drainRequired()) {
    (new RestoreDrainServer($app))->serve();

    return;
}
$server = new Server($app);
$server->emit($server->run());
