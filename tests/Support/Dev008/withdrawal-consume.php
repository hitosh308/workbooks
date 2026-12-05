<?php
declare(strict_types=1);

use App\Poc\GoogleOidc;
use App\Service\Account\MemberSessions;
use App\Service\Account\WithdrawalReauthentication;
use App\Service\Deletion\DeletionLedger;
use App\Service\Deletion\IsolatedLedgerStorage;
use App\Service\Deletion\WithdrawalTransitions;
use App\Service\Practice\OperationContext;
use App\Test\Support\Dev008\WithdrawalLogoutMysql;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Exception\HttpException;
use function App\Test\Support\Dev008\withdrawalCrashPoint;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'dev004-isolated') {
    exit(1);
}
require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/config/bootstrap.php';
$crash = getenv('WITHDRAWAL_CRASH_POINT');
if ($crash !== false) {
    require __DIR__ . '/withdrawal-crash-hooks.php';
}

if ($crash === 'R') {
    $config = ConnectionManager::getConfigOrFail('default');
    ConnectionManager::drop('default');
    $config['driver'] = WithdrawalLogoutMysql::class;
    ConnectionManager::setConfig('default', $config);
}
$db = ConnectionManager::get('default');
$members = $db instanceof Connection ? new MemberSessions($db) : null;
$service = $db instanceof Connection && $members !== null ? WithdrawalReauthentication::isolated($db, $members) : null;
if ($service === null) {
    exit(1);
}

$fixture = json_decode((string)fgets(STDIN), true, 8, JSON_THROW_ON_ERROR);
if ($crash === 'L' && $db instanceof Connection && is_int($fixture['handoff']['expires'] ?? null)) {
    $GLOBALS['withdrawalDeadlineClock'] = static function () use ($db, $fixture): void {
        $db->execute('SET timestamp = ' . $fixture['handoff']['expires']);
    };
}
echo "ready\n";
fgets(STDIN);
try {
    if (($fixture['mode'] ?? null) === 'logout' && $members !== null) {
        $members->revoke($fixture['cookie']);
        echo "revoked\n";
        exit;
    }
    if (($fixture['mode'] ?? null) === 'cancel') {
        $service->start($fixture['cookie'], $fixture['browser'], GoogleOidc::forMembers(), true);
        echo "cancelled\n";
        exit;
    }
    if (($fixture['mode'] ?? null) === 'restart' && $db instanceof Connection) {
        // Advance only this isolated connection beyond the shared start rate window.
        $db->execute('SET timestamp = ' . (OperationContext::now($db) + 61));
        $result = $service->start($fixture['cookie'], $fixture['browser'], GoogleOidc::forMembers(), false);
        echo $result === null ? "absent\n" : "started\n";
        exit;
    }
    if (($fixture['mode'] ?? null) === 'read') {
        echo $service->confirmation($fixture['cookie'], $fixture['browser']) === null ? "absent\n" : "verified\n";
        exit;
    }
    if ($crash !== false) {
        withdrawalCrashPoint('A');
    }
    $service->confirm(
        $fixture['cookie'],
        $fixture['browser'],
        $fixture['operation'],
        $fixture['context'],
        static function (array $handoff) use ($fixture, $crash, $db): void {
            if (isset($fixture['ledger']) && $db instanceof Connection) {
                putenv('APP_ENV=gap011-isolated');
                try {
                    $storage = new IsolatedLedgerStorage($fixture['ledger'][0], $fixture['ledger'][1]);
                    $ledger = new DeletionLedger($storage, 'fixture', 'withdrawals', 1, [1 => str_repeat('a', 32)]);
                    if (!(new WithdrawalTransitions($ledger, $db))->confirmConsumed($handoff)) {
                        throw new RuntimeException('Withdrawal handoff did not authorize');
                    }
                } finally {
                    putenv('APP_ENV=dev004-isolated');
                }
            }
            if (isset($fixture['handoff']) && $handoff !== $fixture['handoff']) {
                throw new RuntimeException('Invalid continuation handoff.');
            }
            file_put_contents($fixture['marker'], "continued\n", FILE_APPEND | LOCK_EX);
            if ($crash !== false) {
                withdrawalCrashPoint('E');
            }
        },
    );
    echo "consumed\n";
} catch (HttpException $error) {
    echo $error->getCode() . "\n";
}
