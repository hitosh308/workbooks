<?php
declare(strict_types=1);

use App\Test\Support\Dev008\CommitFailureMysql;
use App\Test\Support\Dev008\HistoryCommitMysql;
use Cake\Datasource\ConnectionManager;
use Cake\Event\EventManager;

if (
    PHP_SAPI === 'cli-server' && getenv('APP_ENV') === 'dev004-isolated'
    && ($_SERVER['HTTP_X_HISTORY_TEST_FAULT'] ?? '') === 'restore-epoch'
) {
    putenv('OPERATION_CONTEXT_EPOCH=restored-gap001-fixture');
    putenv('LEARNING_SESSION_EPOCH=restored-gap001-fixture');
}

if (
    PHP_SAPI === 'cli-server' && getenv('APP_ENV') === 'dev004-isolated'
    && getenv('WITHDRAWAL_TEST_AUTH_EPOCH') !== false
    && ($_SERVER['REQUEST_URI'] ?? '') === '/account/withdrawal/confirm'
    && ($_SERVER['HTTP_X_HISTORY_TEST_FAULT'] ?? '') === 'withdrawal-auth-epoch'
) {
    putenv('WITHDRAWAL_TEST_AUTH_EPOCH=' . str_repeat('f', 32));
}

$testRequest = getenv('GAP002_MOCK') === '1' && preg_match(
    '~\A/api/v1/learning-sessions/[a-f0-9-]{36}/(?:drafts/[0-9]+|submit|pause|terminate)\z~',
    $_SERVER['REQUEST_URI'] ?? '',
);
$reviewRequest = getenv('GAP003_REVIEW') === '1' && (
    (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && preg_match(
        '~\A/api/v1/learning-sessions(?:/[a-f0-9-]{36}/(?:answers|submit))?\z~',
        $_SERVER['REQUEST_URI'] ?? '',
    ))
    || (($_SERVER['REQUEST_METHOD'] ?? '') === 'DELETE' && preg_match(
        '~\A/api/v1/bookmarks/[a-z0-9-]+\z~',
        $_SERVER['REQUEST_URI'] ?? '',
    ))
);
if (
    PHP_SAPI === 'cli-server' && getenv('APP_ENV') === 'dev004-isolated'
    && ($reviewRequest || $testRequest || (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
        && ($_SERVER['REQUEST_URI'] ?? '') === '/api/v1/history-migrations')
        || (getenv('WITHDRAWAL_TEST_STATE') !== false && in_array(parse_url(
            (string)($_SERVER['REQUEST_URI'] ?? ''),
            PHP_URL_PATH,
        ), ['/account/login/callback', '/account/withdrawal/confirm'], true)
            && ($_SERVER['HTTP_X_HISTORY_TEST_FAULT'] ?? '') === 'operation-deadline'))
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
    if ($fault === 'operation-deadline') {
        require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

        EventManager::instance()->on('Server.buildMiddleware', static function (): void {
            $config = ConnectionManager::getConfigOrFail('default');
            $clock = filter_var($_SERVER['HTTP_X_HISTORY_TEST_TIME'] ?? null, FILTER_VALIDATE_INT);
            if (
                $clock === false || $config['database'] !== 'dev004_sandbox'
                || $config['unix_socket'] !== getenv('DEV004_MYSQL_SOCKET')
            ) {
                throw new RuntimeException('History deadline fixture requires the isolated MySQL socket.');
            }
            ConnectionManager::drop('default');
            $config['init'][] = 'SET timestamp = ' . $clock;
            ConnectionManager::setConfig('default', $config);
        });
    }
    if (in_array($fault, ['observe-worker', 'observe-replay'], true)) {
        $socket = (string)getenv('DEV004_MYSQL_SOCKET');
        touch(dirname($socket, 2) . '/history-' . $fault);
    }
}
