<?php
declare(strict_types=1);

use App\Service\Account\MemberSessions;
use App\Service\Account\WithdrawalReauthentication;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Exception\HttpException;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'dev004-isolated') {
    exit(1);
}
require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/config/bootstrap.php';

$db = ConnectionManager::get('default');
$service = $db instanceof Connection ? WithdrawalReauthentication::isolated($db, new MemberSessions($db)) : null;
if ($service === null) {
    exit(1);
}

$fixture = json_decode((string)fgets(STDIN), true, 8, JSON_THROW_ON_ERROR);
echo "ready\n";
fgets(STDIN);
try {
    $service->confirm(
        $fixture['cookie'],
        $fixture['browser'],
        $fixture['operation'],
        $fixture['context'],
        static function () use ($fixture): void {
            file_put_contents($fixture['marker'], "continued\n", FILE_APPEND | LOCK_EX);
        },
    );
    echo "consumed\n";
} catch (HttpException $error) {
    echo $error->getCode() . "\n";
}
