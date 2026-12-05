<?php
declare(strict_types=1);

use App\Test\Support\Deletion\DeletionMysqlFault;
use Cake\Datasource\ConnectionManager;
use Cake\Event\EventManager;

$fault = $_SERVER['HTTP_X_WITHDRAWAL_TEST_FAULT'] ?? '';
if (in_array($fault, ['disconnect', 'lost-commit', 'receipt-insert', 'receipt-cleanup', 'receipt-cleanup-commit'], true)) {
    require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
    EventManager::instance()->on('Server.buildMiddleware', static function (): void {
        $config = ConnectionManager::getConfigOrFail('default');
        ConnectionManager::drop('default');
        $config['driver'] = DeletionMysqlFault::class;
        ConnectionManager::setConfig('default', $config);
    });
}
if (in_array($fault, ['prepared', 'pending', 'authorized', 'completed'], true)) {
    require __DIR__ . '/withdrawal-ledger-fault.php';
}
if ($fault === 'session-unlink') {
    require __DIR__ . '/withdrawal-session-fault.php';
}
