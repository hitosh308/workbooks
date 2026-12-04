<?php
declare(strict_types=1);

use App\Test\Support\Dev008\HistoryCommitMysql;
use Cake\Datasource\ConnectionManager;
use Cake\Event\EventManager;

if (
    PHP_SAPI !== 'cli-server' || getenv('APP_ENV') !== 'dev004-isolated'
    || getenv('GAP001_EXIT_WORKER_FIXTURE') !== '1'
) {
    exit(2);
}
require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

$_SERVER['HTTP_X_HISTORY_TEST_FAULT'] = 'exit-after-commit';
EventManager::instance()->on('Server.buildMiddleware', static function (): void {
    $config = ConnectionManager::getConfigOrFail('default');
    $socket = getenv('DEV004_MYSQL_SOCKET');
    if (
        $config['database'] !== 'dev004_sandbox' || $config['unix_socket'] !== $socket
        || !is_string($socket) || !preg_match('~\A/tmp/dev008-ci\.[A-Za-z0-9]+/socket/mysql\.sock\z~', $socket)
    ) {
        exit(2);
    }
    ConnectionManager::drop('default');
    $config['driver'] = HistoryCommitMysql::class;
    ConnectionManager::setConfig('default', $config);
});
