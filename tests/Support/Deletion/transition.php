<?php
declare(strict_types=1);

use App\Service\Account\MemberAuthException;
use App\Service\Deletion\DeletionLedger;
use App\Service\Deletion\IsolatedLedgerStorage;
use App\Service\Deletion\LedgerCommit;
use App\Service\Deletion\LedgerStorage;
use App\Service\Deletion\LedgerWriteUnknown;
use App\Service\Deletion\MemberAdmission;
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
if (($request['boundary'] ?? null) === 'business') {
    try {
        $outcome = MemberAdmission::run($db, static function () use ($db, $request): bool {
            $scope = MemberAdmission::current() ?? throw new RuntimeException('Missing isolated admission');
            if (($request['probe'] ?? null) === 'publication') {
                return $scope->withdrawalFinalization(static function () use ($db): bool {
                    $storage = new IsolatedLedgerStorage(
                        (string)getenv('WITHDRAWAL_ADMISSION_OBJECTS'),
                        (string)getenv('WITHDRAWAL_ADMISSION_WITNESS'),
                        $db,
                    );
                    $head = $storage->latest();

                    return $storage->compareAndSwap($head, $head);
                });
            }
            if (($request['reverse'] ?? false) === true) {
                $scope->hold($request['generation']);
            }

            if (($request['barrier'] ?? null) === 'entry') {
                echo "entry\n";
                fgets(STDIN);
            }

            return $scope->withdrawalFinalization(static function () use ($db, $request, $scope): bool {
                if (($request['barrier'] ?? null) === 'upper') {
                    echo "upper\n";
                    fgets(STDIN);
                }
                $identity = $db->execute(
                    'SELECT id, google_sub FROM members WHERE incarnation_uuid = ?',
                    [$request['generation']],
                )->fetch('assoc');
                if (!$identity) {
                    throw new WithdrawalTransitionRejected('Missing synthetic member');
                }
                if (($request['barrier'] ?? null) === 'upper') {
                    echo "waiting-member\n";
                }
                $scope->subject($identity['google_sub']);
                $scope->hold($request['generation']);
                if (($request['barrier'] ?? null) === 'generation') {
                    echo "generation\n";
                    fgets(STDIN);
                }
                if (($request['exception'] ?? false) === true) {
                    throw new WithdrawalTransitionRejected('Injected exception inside the permit');
                }
                $db->begin();
                try {
                    $db->execute('SELECT id FROM members WHERE id = ? FOR UPDATE', [$identity['id']]);
                    $db->execute('SELECT id FROM member_sessions WHERE member_id = ? FOR UPDATE', [$identity['id']])
                        ->fetchAll();
                    $result = $scope->confirmWithdrawal([
                        'operation' => $request['operation'], 'generation' => $request['generation'],
                        'authenticated' => $request['authenticated'], 'expires' => $request['expires'],
                        'purpose' => 'withdrawal-reauth', 'member' => (int)$identity['id'],
                    ]);
                    $db->commit();

                    return $result;
                } catch (Throwable $error) {
                    if ($db->inTransaction()) {
                        $db->rollback();
                    }
                    throw $error;
                }
            });
        });
    } catch (WithdrawalTransitionRejected) {
        $outcome = 'rejected';
    } catch (MemberAuthException) {
        $outcome = 'unavailable';
    } catch (LedgerWriteUnknown) {
        $outcome = 'unknown';
    }
    if (($request['barrier'] ?? null) === 'committed' && $outcome === true) {
        echo "committed\n";
        fgets(STDIN);
    }
    echo json_encode($outcome, JSON_THROW_ON_ERROR) . "\n";
    exit(0);
}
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
if (($request['boundary'] ?? null) === 'registration-fixture') {
    putenv('APP_ENV=dev004-isolated');
    $outcome = MemberAdmission::run($db, static function () use ($ledger, $request, $db): bool {
        $scope = MemberAdmission::current() ?? throw new RuntimeException('Missing isolated admission');

        return $scope->withdrawalFinalization(static fn(): bool => $ledger->advance(
            DeletionLedger::commit($request['root']),
            $request['generation'],
            $request['operation'],
            'authorize',
            $request['version'],
            $db,
        ));
    });
    echo json_encode($outcome, JSON_THROW_ON_ERROR) . "\n";
    exit(0);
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
        case 'complete':
            $outcome = $ledger->complete($request['generation'], $request['operation'], $db);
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
