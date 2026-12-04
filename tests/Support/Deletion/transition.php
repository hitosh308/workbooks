<?php
declare(strict_types=1);

use App\Service\Deletion\DeletionLedger;
use App\Service\Deletion\IsolatedLedgerStorage;
use App\Service\Deletion\LedgerCommit;
use App\Service\Deletion\LedgerStorage;
use App\Service\Deletion\LedgerWriteUnknown;
use App\Service\Deletion\WithdrawalTransitionRejected;
use App\Service\Deletion\WithdrawalTransitions;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'dev004-isolated') {
    exit(1);
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/config/bootstrap.php';

$db = ConnectionManager::get('default');
if (
    !$db instanceof Connection || $db->config()['database'] !== 'dev004_sandbox'
    || $db->config()['unix_socket'] !== getenv('DEV004_MYSQL_SOCKET')
) {
    exit(1);
}
$request = json_decode((string)fgets(STDIN), true, 12, JSON_THROW_ON_ERROR);
putenv('APP_ENV=gap011-isolated');
$inner = new IsolatedLedgerStorage($argv[1], $argv[2]);
$storage = new class ($inner, $db, $request) implements LedgerStorage {
    public function __construct(
        private readonly IsolatedLedgerStorage $inner,
        private readonly Connection $db,
        private readonly array $request,
    ) {
    }

    public function latest(): LedgerCommit
    {
        return $this->inner->latest();
    }

    public function object(string $digest): string
    {
        return $this->inner->object($digest);
    }

    public function put(string $digest, string $bytes): void
    {
        $this->inner->put($digest, $bytes);
    }

    public function compareAndSwap(LedgerCommit $expected, LedgerCommit $replacement, ?Closure $beforeCommit = null): bool
    {
        if (($this->request['pause'] ?? null) === 'before') {
            echo "paused\n";
            fgets(STDIN);
        }
        if (isset($this->request['late'])) {
            $this->db->execute('SET timestamp = ' . (int)$this->request['late']);
        }
        $committed = $this->inner->compareAndSwap($expected, $replacement, $beforeCommit);
        if (($this->request['pause'] ?? null) === 'after') {
            echo "paused\n";
            fgets(STDIN);
        }
        if (($this->request['unknown'] ?? false) && $committed) {
            throw new RuntimeException('Injected loss after durable commit');
        }

        return $committed;
    }
};
$ledger = new DeletionLedger($storage, 'fixture', 'withdrawals', 1, [1 => str_repeat('a', 32)]);
$transitions = new WithdrawalTransitions($ledger, $db);
if (isset($request['now'])) {
    $db->execute('SET timestamp = ' . (int)$request['now']);
}
try {
    switch ($request['action']) {
        case 'init':
            touch($argv[2] . '/lock');
            $genesis = $ledger->genesis();
            file_put_contents($argv[2] . '/latest', json_encode($genesis->fields(), JSON_THROW_ON_ERROR));
            $outcome = $genesis->fields();
            break;
        case 'inspect':
            $snapshot = $ledger->inspect($request['generation']);
            $outcome = [
                'root' => $snapshot['commit']->fields(), 'record' => $snapshot['record']?->fields(),
                'pending' => $snapshot['pending'], 'access' => $transitions->access($request['generation']),
            ];
            break;
        case 'flow':
            try {
                $outcome = $ledger->authenticationFlow();
            } catch (Throwable) {
                $outcome = 'unavailable';
            }
            break;
        case 'access':
            $outcome = $transitions->access($request['generation']);
            break;
        case 'prepare':
            $outcome = $ledger->prepare(
                DeletionLedger::commit($request['root']),
                $request['generation'],
                $request['operation'],
                $request['authenticated'],
                $request['expires'],
                $db,
            );
            break;
        default:
            $outcome = $ledger->advance(
                DeletionLedger::commit($request['root']),
                $request['generation'],
                $request['operation'],
                $request['action'],
                $request['version'] ?? null,
                $db,
            );
    }
} catch (LedgerWriteUnknown) {
    $outcome = 'unknown';
} catch (WithdrawalTransitionRejected) {
    $outcome = 'rejected';
}
echo json_encode($outcome, JSON_THROW_ON_ERROR) . "\n";
