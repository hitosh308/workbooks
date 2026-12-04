<?php
declare(strict_types=1);

use App\Test\Support\Dev008\CommitFailureMysql;
use App\Test\Support\Dev008\HistoryCommitMysql;
use Cake\Datasource\ConnectionManager;
use Cake\Event\EventManager;

if (
    PHP_SAPI === 'cli-server' && getenv('APP_ENV') === 'dev004-isolated'
    && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && ($_SERVER['REQUEST_URI'] ?? '') === '/api/v1/history-migrations'
) {
    $fault = $_SERVER['HTTP_X_HISTORY_TEST_FAULT'] ?? '';
    if (in_array($fault, ['fail-commit', 'lost-commit', 'hold-commit'], true)) {
        require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

        EventManager::instance()->on('Server.buildMiddleware', static function () use ($fault): void {
            $config = ConnectionManager::getConfigOrFail('default');
            ConnectionManager::drop('default');
            $config['driver'] = $fault === 'fail-commit' ? CommitFailureMysql::class : HistoryCommitMysql::class;
            ConnectionManager::setConfig('default', $config);
        });
    }
    if ($fault === 'restore-epoch') {
        putenv('OPERATION_CONTEXT_EPOCH=restored-gap001-fixture');
        putenv('LEARNING_SESSION_EPOCH=restored-gap001-fixture');
    }
    if (in_array($fault, ['observe-worker', 'observe-replay'], true)) {
        $socket = (string)getenv('DEV004_MYSQL_SOCKET');
        touch(dirname($socket, 2) . '/history-' . $fault);
    }
}
