<?php
declare(strict_types=1);

use App\Command\PurgeOperationReceiptsCommand;
use App\Test\Support\Dev008\OperationClockMysql;
use Cake\Console\ConsoleIo;
use Cake\Datasource\ConnectionManager;
use Cake\Event\EventManager;

if (getenv('APP_ENV') !== 'dev004-isolated') {
    throw new RuntimeException('This fixture requires the isolated browser runner.');
}

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

/** Set the time of the isolated MySQL session without touching the executor's clock. */
$configure = static function (int $at, bool $late = false): void {
    $config = ConnectionManager::getConfigOrFail('default');
    if ($config['database'] !== 'dev004_sandbox' || $config['unix_socket'] !== getenv('DEV004_MYSQL_SOCKET')) {
        throw new RuntimeException('The clock fixture needs the isolated MySQL database.');
    }
    ConnectionManager::drop('default');
    $config['persistent'] = false;
    $config['init'][] = 'SET timestamp = ' . $at;
    if ($late) {
        $config['driver'] = OperationClockMysql::class;
    }
    ConnectionManager::setConfig('default', $config);
};

if (PHP_SAPI === 'cli') {
    require dirname(__DIR__, 3) . '/config/bootstrap.php';
    $configure((int)$argv[1]);
    exit((new PurgeOperationReceiptsCommand())->run(array_slice($argv, 2), new ConsoleIo()));
}

$policy = $_SERVER['HTTP_X_GAP007_TEST_POLICY'] ?? '';
if (in_array($policy, ['rotate', 'retire', 'restore', 'epoch'], true)) {
    $existing = json_decode((string)getenv('OPERATION_CONTEXT_KEYS'), true, 4, JSON_THROW_ON_ERROR);
    $new = ['rotated' => getenv('OPERATION_TEST_SECOND_KEY')];
    if ($policy !== 'epoch') {
        putenv('OPERATION_CONTEXT_ACTIVE_KEY=rotated');
        putenv('OPERATION_CONTEXT_KEYS=' . json_encode($policy === 'rotate' ? $new + $existing : $new));
    }
    if ($policy === 'restore' || $policy === 'epoch') {
        putenv('OPERATION_CONTEXT_EPOCH=' . getenv('OPERATION_TEST_RESTORE_EPOCH'));
    }
    if ($policy === 'restore') {
        putenv('LEARNING_SESSION_EPOCH=' . getenv('OPERATION_TEST_RESTORE_EPOCH'));
    }
} elseif ($policy === 'missing') {
    putenv('OPERATION_CONTEXT_KEYS');
}

$at = filter_var($_SERVER['HTTP_X_GAP007_TEST_TIME'] ?? null, FILTER_VALIDATE_INT);
if ($at !== false) {
    EventManager::instance()->on('Server.buildMiddleware', static function () use ($at, $configure): void {
        $configure($at, isset($_SERVER['HTTP_X_GAP007_TEST_END']));
    });
}
