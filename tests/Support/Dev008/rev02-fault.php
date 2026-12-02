<?php
declare(strict_types=1);

use App\Test\Support\Dev008\CommitFailureMysql;
use Cake\Datasource\ConnectionManager;
use Cake\Event\EventManager;

// Loaded only by the isolated REV-02 server.
if (
    getenv('APP_ENV') === 'dev004-isolated'
    && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && preg_match('~\A/api/v1/learning-sessions/[a-f0-9-]{36}/answers\z~', $_SERVER['REQUEST_URI'] ?? '')
) {
    $fault = $_SERVER['HTTP_X_REV02_TEST_FAULT'] ?? '';
    if ($fault === 'after-answer' || $fault === 'member-commit') {
        require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
    }
    if ($fault === 'after-answer') {
        EventManager::instance()->on('Controller.shutdown', static function (): never {
            throw new RuntimeException('Injected failure before delivering the saved answer response.');
        });
    }
    if ($fault === 'member-commit') {
        EventManager::instance()->on('Server.buildMiddleware', static function (): void {
            $config = ConnectionManager::getConfigOrFail('default');
            ConnectionManager::drop('default');
            $config['driver'] = CommitFailureMysql::class;
            ConnectionManager::setConfig('default', $config);
        });
    }
}
