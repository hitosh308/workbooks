<?php
declare(strict_types=1);

use App\Service\Account\WithdrawalRecordStore;
use App\Service\Deletion\MemberAdmission;
use App\Service\Deletion\MemberDeletion;
use App\Service\Deletion\WithdrawalTransitionRejected;
use App\Test\Support\Deletion\DeletionMysqlFault;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'dev004-isolated') {
    exit(1);
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/config/bootstrap.php';

$config = ConnectionManager::getConfigOrFail('default');
if (getenv('GAP011_DELETE_FAULT') !== false) {
    $config['driver'] = DeletionMysqlFault::class;
}
$db = new Connection($config);
if (!MemberAdmission::isolatedDatabase($db)) {
    exit(1);
}
try {
    $store = new WithdrawalRecordStore($argv[3], $argv[4]);
    $result = (new MemberDeletion($db, $store))->execute($argv[1], $argv[2]);
} catch (WithdrawalTransitionRejected) {
    $result = 'denied';
} catch (Throwable) {
    $result = 'unavailable';
}

echo json_encode($result, JSON_THROW_ON_ERROR) . "\n";
