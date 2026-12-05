<?php
declare(strict_types=1);

use App\Command\PurgeHistoryMigrationsCommand;
use App\Command\PurgeOperationReceiptsCommand;
use App\Command\RecoverWithdrawalsCommand;
use App\Test\Support\Deletion\DeletionMysqlFault;
use Cake\Console\ConsoleIo;
use Cake\Datasource\ConnectionManager;

if (
    PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'dev004-isolated'
    || getenv('WITHDRAWAL_FINALIZATION') !== 'isolated'
) {
    exit(1);
}
require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/config/bootstrap.php';
$config = ConnectionManager::getConfigOrFail('default');
if ($config['database'] !== 'dev004_sandbox' || $config['unix_socket'] !== getenv('DEV004_MYSQL_SOCKET')) {
    exit(1);
}
if (getenv('GAP011_RESTART_FAULT') !== false) {
    require __DIR__ . '/withdrawal-restart-fault.php';
}
$clock = (int)$argv[1];
if ($clock > 0) {
    $config['init'][] = 'SET timestamp = ' . $clock;
}
if (getenv('GAP011_DELETE_FAULT') !== false) {
    $config['driver'] = DeletionMysqlFault::class;
}
ConnectionManager::drop('default');
ConnectionManager::setConfig('default', $config);
$command = match ($argv[2]) {
    'history' => new PurgeHistoryMigrationsCommand(),
    'receipts' => new PurgeOperationReceiptsCommand(),
    'recover' => new RecoverWithdrawalsCommand(),
};
exit($command->run(array_slice($argv, 3), new ConsoleIo()));
