<?php
declare(strict_types=1);

use App\Service\Account\MemberAuthException;
use App\Service\Deletion\DeletionLedger;
use App\Service\Deletion\DeletionRecord;
use App\Service\Deletion\IsolatedBackupCatalog;
use App\Service\Deletion\IsolatedLedgerStorage;
use App\Service\Deletion\IsolatedReceiptKeys;
use App\Service\Deletion\IsolatedRestoreFence;
use App\Service\Deletion\MemberAdmission;
use App\Service\Deletion\WithdrawalDeletionReceipts;
use App\Service\Deletion\WithdrawalTransitionRejected;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Datasource\ConnectionManager;
use Migrations\Migrations;

require 'vendor/autoload.php';
require 'config/bootstrap.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function start(array $args, string $fault, int $clockOffset): array
{
    $environment = getenv();
    $environment['STEP5_TEST_FAULT'] = $fault;
    $environment['STEP5_TEST_CLOCK_OFFSET'] = (string)$clockOffset;
    $command = ['php', '-d', 'auto_prepend_file=' . __DIR__ . '/backup-media-fault.php',
        'bin/cake.php', 'isolated_backups', ...$args];
    $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $environment);
    check(is_resource($process), 'worker failed to start');
    stream_set_timeout($pipes[1], 10);
    stream_set_timeout($pipes[2], 10);

    return [$process, $pipes];
}

function finish(array $worker, int $expected): void
{
    [$process, $pipes] = $worker;
    fclose($pipes[0]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $deadline = hrtime(true) + 10_000_000_000;
    do {
        $status = proc_get_status($process);
        if (!$status['running']) {
            break;
        }
        usleep(1000);
    } while (hrtime(true) < $deadline);
    if ($status['running']) {
        proc_terminate($process, 9);
    }
    proc_close($process);
    check(!$status['running'], 'Worker did not exit');
    $actual = $status['signaled'] ? -$status['termsig'] : $status['exitcode'];
    check($actual === $expected, 'Unexpected worker status ' . $actual . ': ' . $error);
}

function operate(array $args, int $expected = 0, int $clockOffset = 0, string $fault = ''): void
{
    finish(start($args, $fault, $clockOffset), $expected);
}

function provision(array $roots, string $case): array
{
    [$base, $evidence] = $roots;
    $directory = $base . '/' . $case;
    foreach (['', '/root', '/objects', '/root/restore', '/root/restore/media'] as $suffix) {
        check(mkdir($directory . $suffix, 0700), 'Provision fixture directory');
    }
    $root = $directory . '/root';
    $witness = $evidence . '/' . $case;
    check(mkdir($witness, 0700), 'Provision independent witness');
    touch($root . '/gate.lock');
    touch($root . '/restore/lock');
    file_put_contents($root . '/publication', IsolatedReceiptKeys::PUBLICATION);
    file_put_contents($root . '/restore/generation', '0');
    file_put_contents($root . '/restore/catalog', '{}');
    file_put_contents($witness . '/backup-catalog.sha256', hash('sha256', '{}'));
    $keys = json_encode([
        'environment' => 'step5-fixture', 'boundary' => str_repeat('a', 32), 'generation' => 1,
        'current' => bin2hex(random_bytes(32)), 'previous' => null,
    ], JSON_THROW_ON_ERROR);
    file_put_contents($root . '/receipt-keys', $keys);
    file_put_contents($witness . '/receipt-keys.sha256', hash('sha256', $keys));
    putenv('WITHDRAWAL_ADMISSION=isolated');
    putenv('WITHDRAWAL_ADMISSION_ROOT=' . $root);
    putenv('WITHDRAWAL_ADMISSION_OBJECTS=' . $directory . '/objects');
    putenv('WITHDRAWAL_ADMISSION_WITNESS=' . $witness);
    putenv('WITHDRAWAL_ADMISSION_KEY=' . bin2hex(random_bytes(32)));
    putenv('WITHDRAWAL_RECEIPT_ENVIRONMENT=step5-fixture');
    putenv('WITHDRAWAL_RECEIPT_BOUNDARY=' . str_repeat('a', 32));
    putenv('WITHDRAWAL_RECEIPT_GENERATION=1');

    touch($witness . '/lock');
    $db = ConnectionManager::get('default');
    $genesis = MemberAdmission::managementLedger($db)->genesis();
    file_put_contents($witness . '/latest', json_encode($genesis->fields(), JSON_THROW_ON_ERROR));

    return [$root, $witness];
}

function entries(string $root, string $witness, Connection $db): array
{
    $fence = new IsolatedRestoreFence($root . '/restore', $db);
    $catalog = new IsolatedBackupCatalog($fence, $root . '/restore/catalog', $witness . '/backup-catalog.sha256');

    return $fence->run($catalog->read(...));
}

function reject(callable $action, string $message): void
{
    try {
        $action();
    } catch (WithdrawalTransitionRejected) {
        return;
    }
    throw new RuntimeException($message);
}

$db = ConnectionManager::get('default');
check($db instanceof Connection && MemberAdmission::isolatedDatabase($db), 'Isolated DB required');
$migrations = new Migrations();
check($migrations->migrate(), 'Apply existing migrations to disposable database');
$fixtureRoots = [$argv[2], $argv[1]];
$elapsed = IsolatedBackupCatalog::RETENTION_SECONDS + 60;
[$root, $witness] = provision($fixtureRoots, 'normal');
$keys = new IsolatedReceiptKeys($root, $witness);
$record = new DeletionRecord(
    'fefefefe-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
    'ffffffff-bbbb-bbbb-bbbb-bbbbbbbbbbbb',
    'AUTHORIZED',
    time() - 5,
    time(),
);
// Authorize synthetic evidence using fixture storage before creating the signed TB47 row.
putenv('APP_ENV=gap011-isolated');
try {
    $fixtureLedger = new DeletionLedger(
        new IsolatedLedgerStorage((string)getenv('WITHDRAWAL_ADMISSION_OBJECTS'), $witness),
        'fixture',
        'withdrawals',
        1,
        [1 => (string)hex2bin((string)getenv('WITHDRAWAL_ADMISSION_KEY'))],
    );
    $now = time();
    check($fixtureLedger->prepare(
        $fixtureLedger->latest(),
        $record->incarnation,
        $record->operation,
        $now - 5,
        $now + 60,
        $db,
    ), 'Prepare the acquisition ledger fixture');
    check($fixtureLedger->advance(
        $fixtureLedger->latest(),
        $record->incarnation,
        $record->operation,
        'pending',
        null,
        $db,
    ), 'Begin fixture authorization');
    $pending = $fixtureLedger->inspect($record->incarnation);
    check($fixtureLedger->advance(
        $pending['commit'],
        $record->incarnation,
        $record->operation,
        'authorize',
        $pending['pending'],
        $db,
    ), 'Authorize the acquisition ledger fixture');
    $record = $fixtureLedger->lookup($record->incarnation);
    check($record instanceof DeletionRecord, 'Read the authorized fixture');
} finally {
    putenv('APP_ENV=dev004-isolated');
}
$oldSigner = MemberAdmission::run($db, static function () use ($db, $record): WithdrawalDeletionReceipts {
    $receipts = WithdrawalDeletionReceipts::isolated($db);
    $db->transactional(static function () use ($receipts, $db, $record): void {
        $receipts->insert($db, $record);
        check($receipts->verifiedRow($db, $record) !== null, 'Verify actual TB47 row');
    });

    return $receipts;
});

operate(['acquire', 'base']);
operate(['copy', 'child', 'base']);
$catalog = entries($root, $witness, $db);
$dump = $root . '/restore/media/base.sql';
$copy = $root . '/restore/media/child.sql';
check(str_contains(file_get_contents($dump), $record->operation), 'Actual MySQL dump contains signed receipt');
check($catalog['base']['digest'] === hash_file('sha256', $dump), 'Dump digest corresponds to media bytes');
check($catalog['child']['digest'] === hash_file('sha256', $copy), 'Copied media bytes match');
check($catalog['child']['parents'] === ['base'], 'Copy source is tracked');
check($catalog['base']['acquisition']['backupId'] === 'base', 'Evidence binds the original backup ID');
check($catalog['child']['acquisition'] === $catalog['base']['acquisition'], 'Copy inherits evidence');
check(
    $catalog['base']['acquisition']['ledger'] === json_decode(file_get_contents($witness . '/latest'), true),
    'Evidence binds the independently committed root',
);
check($catalog['base']['acquisition']['receipts'] !== hash('sha256', ''), 'Evidence binds real TB47 rows');
check($catalog['child']['boundary'] === $catalog['base']['boundary'], 'Copy inherits acquisition boundary');
check($catalog['base']['keyGenerations'] === [1] && $catalog['child']['keyGenerations'] === [1], 'Required key');
check($catalog['base']['retainUntil'] - $catalog['base']['endedAt'] === 30 * 86400, '30 day lifetime');
$boundary = $catalog['base']['boundary'];
operate(['stage-restore', 'wrong-boundary', 'child', '--boundary', $boundary . '0'], 1);
operate(['stage-restore', 'restore-work', 'child', '--boundary', $boundary]);
$staged = entries($root, $witness, $db)['restore-work'];
check($staged['kind'] === 'restore' && $staged['parents'] === ['child'], 'Restore work lineage');
check($staged['boundary'] === $boundary && $staged['keyGenerations'] === [1], 'Restore work provenance');
check($staged['digest'] === hash_file('sha256', $root . '/restore/media/restore-work.sql'), 'Restore work digest');
operate(['erase', 'restore-work'], 1);
operate(['erase', 'base'], 1);
check(is_file($dump), 'Retention refusal preserves real media');

$keyPath = $root . '/receipt-keys';
$keyWitness = $witness . '/receipt-keys.sha256';
$initialKeys = file_get_contents($keyPath);
$missingKey = $keys->read();
$missingKey['generation']++;
$missingKey['current'] = bin2hex(random_bytes(32));
$missingKeyBytes = json_encode($missingKey, JSON_THROW_ON_ERROR);
file_put_contents($keyPath, $missingKeyBytes);
file_put_contents($keyWitness, hash('sha256', $missingKeyBytes));
operate(['stage-restore', 'missing-key', 'base', '--boundary', $boundary], 1);
file_put_contents($keyPath, $initialKeys);
file_put_contents($keyWitness, hash('sha256', $initialKeys));

operate(['rotate-key']);
check($keys->read()['generation'] === 2 && $keys->read()['previous'] !== null, 'First safe rotation');
MemberAdmission::run($db, static function () use ($db, $record, $oldSigner): void {
    reject(static fn() => WithdrawalDeletionReceipts::isolated($db), 'Stale worker created signer');
    reject(static fn() => $oldSigner->verifiedRow($db, $record), 'Stale worker verified row');
    $db->transactional(static function () use ($db, $oldSigner): void {
        $new = new DeletionRecord(
            'cccccccc-cccc-cccc-cccc-cccccccccccc',
            'dddddddd-dddd-dddd-dddd-dddddddddddd',
            'AUTHORIZED',
            time() - 5,
            time(),
        );
        reject(static fn() => $oldSigner->insert($db, $new), 'Stale worker signed row');
    });
});
file_put_contents($root . '/publication', 'ready');
try {
    MemberAdmission::run($db, static fn() => throw new RuntimeException('Publication downgrade was accepted'));
    throw new RuntimeException('Publication downgrade did not fail');
} catch (MemberAuthException) {
    file_put_contents($root . '/publication', IsolatedReceiptKeys::PUBLICATION);
}
putenv('WITHDRAWAL_RECEIPT_GENERATION=2');
MemberAdmission::run($db, static function () use ($db, $record, $oldSigner, $keys): void {
    reject(static fn() => $oldSigner->verifiedRow($db, $record), 'Cached signer used superseded keys');
    $db->transactional(static function () use ($db, $record, $keys): void {
        $signer = WithdrawalDeletionReceipts::isolated($db);
        check($signer->verifiedRow($db, $record) !== null, 'Old row verifies after rotation');
        $new = new DeletionRecord(
            'cccccccc-cccc-cccc-cccc-cccccccccccc',
            'dddddddd-dddd-dddd-dddd-dddddddddddd',
            'AUTHORIZED',
            time() - 5,
            time(),
        );
        $signer->insert($db, $new);
        $required = WithdrawalDeletionReceipts::requiredGenerations($db, $keys->read());
        sort($required);
        check($required === [1, 2], 'New worker signs with current key while old rows retain their prior key');
    });
});

operate(['erase', 'base'], 0, $elapsed);
check(!is_file($dump) && is_file($copy), 'Erasure removes only actual base file');
operate(['discard-previous-key'], 1, $elapsed);
operate(['rotate-key'], 1, $elapsed);
$db->execute('DELETE FROM withdrawal_deletion_receipts');
operate(['discard-previous-key'], 1, $elapsed);
operate(['rotate-key'], 1, $elapsed);
operate(['erase', 'child'], 0, $elapsed);
check(!is_file($copy), 'Erasure removes copy file');
$catalog = entries($root, $witness, $db);
check($catalog['child']['erasure']['digest'] === $catalog['child']['digest'], 'Erasure proof binds original media');
check($catalog['child']['erasure']['at'] >= $catalog['child']['retainUntil'], 'Proof binds retention');
operate(['erase', 'child'], 0, $elapsed);
operate(['discard-previous-key'], 1, $elapsed);
operate(['rotate-key'], 1, $elapsed);
operate(['erase', 'restore-work'], 0, $elapsed);
operate(['discard-previous-key'], 0, $elapsed);
check($keys->read()['previous'] === null, 'Safe discard changes authoritative key state');
operate(['rotate-key'], 0, $elapsed);
check($keys->read()['generation'] === 3, 'Safe subsequent rotation changes authoritative key state');

[$root, $witness] = provision($fixtureRoots, 'live-old-row');
MemberAdmission::run($db, static function () use ($db, $record): void {
    $db->transactional(static fn() => WithdrawalDeletionReceipts::isolated($db)->insert($db, $record));
});
operate(['rotate-key']);
operate(['discard-previous-key'], 1);
operate(['rotate-key'], 1);
$db->execute('UPDATE withdrawal_deletion_receipts SET verification_mac = UNHEX(REPEAT(\'AB\', 32))');
operate(['rotate-key'], 1);
operate(['acquire', 'unknown-keys'], 1);
$db->execute('DELETE FROM withdrawal_deletion_receipts');

[$root, $witness] = provision($fixtureRoots, 'corruption');
operate(['acquire', 'base']);
operate(['copy', 'child', 'base']);
$catalogPath = $root . '/restore/catalog';
$original = file_get_contents($catalogPath);
$witnessPath = $witness . '/backup-catalog.sha256';
$proofFixture = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
$proofBoundary = $proofFixture['base']['boundary'];
$ledgerWitness = file_get_contents($witness . '/latest');
unlink($witness . '/latest');
operate(['stage-restore', 'missing-root', 'base', '--boundary', $proofBoundary], 1);
file_put_contents($witness . '/latest', $ledgerWitness);
$legacy = $proofFixture;
unset($legacy['base']['acquisition'], $legacy['child']['acquisition']);
$legacyBytes = json_encode($legacy, JSON_THROW_ON_ERROR);
file_put_contents($catalogPath, $legacyBytes);
file_put_contents($witnessPath, hash('sha256', $legacyBytes));
operate(['stage-restore', 'legacy', 'child', '--boundary', $proofBoundary], 1);
check(file_get_contents($catalogPath) === $legacyBytes, 'Legacy media never receive retroactive evidence');
$tampered = $proofFixture;
$tampered['base']['acquisition']['ledger'][3] = str_repeat('0', 64);
$tampered['child']['acquisition'] = $tampered['base']['acquisition'];
$tamperedBytes = json_encode($tampered, JSON_THROW_ON_ERROR);
file_put_contents($catalogPath, $tamperedBytes);
operate(['stage-restore', 'changed-proof', 'child', '--boundary', $proofBoundary], 1);
file_put_contents($witnessPath, hash('sha256', $tamperedBytes));
operate(['stage-restore', 'wrong-root', 'child', '--boundary', $proofBoundary], 1);
file_put_contents($catalogPath, $original);
file_put_contents($witnessPath, hash('sha256', $original));
file_put_contents($catalogPath, '{}');
operate(['rotate-key'], 1);
check(file_get_contents($catalogPath) === '{}', 'Catalog mismatch must not trigger repair');
unlink($catalogPath);
operate(['stage-restore', 'missing-catalog', 'base', '--boundary', $boundary], 1);
operate(['acquire', 'another'], 1);
check(!is_file($catalogPath), 'Missing catalog must not trigger initialization');
$witnessPath = $witness . '/backup-catalog.sha256';
$fixtureCatalog = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
$fixtureCatalog['child']['parents'] = ['missing'];
$invalid = json_encode($fixtureCatalog, JSON_THROW_ON_ERROR);
file_put_contents($catalogPath, $invalid);
file_put_contents($witnessPath, hash('sha256', $invalid));
operate(['rotate-key'], 1);
$fixtureCatalog['child']['parents'] = ['base'];
$fixtureCatalog['child']['kind'] = 'snapshot';
$invalid = json_encode($fixtureCatalog, JSON_THROW_ON_ERROR);
file_put_contents($catalogPath, $invalid);
file_put_contents($witnessPath, hash('sha256', $invalid));
operate(['erase', 'child'], 1, $elapsed);
file_put_contents($catalogPath, $original);
file_put_contents($witnessPath, hash('sha256', $original));
file_put_contents($root . '/restore/media/unregistered.sql', 'unknown');
operate(['rotate-key'], 1);
unlink($root . '/restore/media/unregistered.sql');
file_put_contents($root . '/restore/media/base.sql', 'changed', FILE_APPEND);
operate(['copy', 'another', 'base'], 1);
$corruptBoundary = $fixtureCatalog['base']['boundary'];
operate(['stage-restore', 'changed-dump', 'base', '--boundary', $corruptBoundary], 1);
operate(['rotate-key'], 1);

[$root, $witness] = provision($fixtureRoots, 'acquisition-sigkill');
operate(['acquire', 'interrupted'], -9, 0, 'kill-acquisition');
$catalog = entries($root, $witness, $db);
check($catalog['interrupted']['recoverability'] === 'unknown', 'Interrupted acquisition remains unknown');
check(filesize($root . '/restore/media/interrupted.sql') === 1024, 'SIGKILL left actual partial MySQL bytes');
operate(['rotate-key'], 1);
operate(['copy', 'another', 'interrupted'], 1);

[$root, $witness] = provision($fixtureRoots, 'erase-sigkill');
operate(['acquire', 'base']);
operate(['erase', 'base'], -9, $elapsed, 'kill-erasure');
check(!is_file($root . '/restore/media/base.sql'), 'Interrupted erasure removed real file');
check(!isset(entries($root, $witness, $db)['base']['erasure']), 'Missing acknowledgement leaves no erasure proof');
operate(['rotate-key'], 1, $elapsed);
operate(['erase', 'base'], 1, $elapsed);

[$root, $witness] = provision($fixtureRoots, 'concurrency');
$acquisition = start(['acquire', 'base'], 'pause-acquisition', 0);
try {
    check(fgets($acquisition[1][1]) === "acquisition\n", 'Acquisition did not enter fenced copy');
    operate(['rotate-key'], 1);
    try {
        MemberAdmission::run($db, static fn() => throw new RuntimeException('Withdrawal permit entered acquisition'));
        throw new RuntimeException('Acquisition did not reject another publication permit');
    } catch (MemberAuthException) {
        // The acquisition worker owns the exclusive publication permit.
    }
    $config = $db->config();
    $config['driver'] = Mysql::class;
    $direct = new Connection($config);
    $direct->execute('SET SESSION lock_wait_timeout = 1');
    try {
        $direct->execute('DELETE FROM withdrawal_deletion_receipts');
        throw new RuntimeException('Direct writer entered the MySQL acquisition boundary');
    } catch (PDOException $error) {
        $cause = $error->getPrevious() ?? $error;
        check(
            $cause instanceof PDOException && (int)($cause->errorInfo[1] ?? 0) === 1205,
            'Direct writer times out on acquisition READ lock',
        );
    } finally {
        $direct->getWriteDriver()->disconnect();
    }
} finally {
    finish($acquisition, 0);
}
$boundary = entries($root, $witness, $db)['base']['boundary'];
$rotation = start(['rotate-key'], 'pause-rotation', 0);
try {
    check(fgets($rotation[1][1]) === "rotation\n", 'Rotation did not enter publication');
    operate(['acquire', 'collision'], 1);
    operate(['stage-restore', 'restore-collision', 'base', '--boundary', $boundary], 1);
    check(!file_exists($root . '/restore/media/collision.sql'), 'Racing acquisition changed storage');
} finally {
    finish($rotation, 0);
}
operate(['acquire', 'after']);
$staging = start(['stage-restore', 'restore-after', 'base', '--boundary', $boundary], 'pause-acquisition', 0);
try {
    check(fgets($staging[1][1]) === "acquisition\n", 'Restore staging did not enter fenced copy');
    operate(['rotate-key'], 1);
} finally {
    finish($staging, 0);
}
[$root, $witness] = provision($fixtureRoots, 'restore-closed');
$permit = fopen($root . '/gate.lock', 'rb');
check(is_resource($permit) && flock($permit, LOCK_SH), 'Hold existing worker permit');
$closure = start(['close-restore'], '', 0);
try {
    $deadline = hrtime(true) + 5_000_000_000;
    do {
        $publication = file_get_contents($root . '/publication');
        if ($publication === 'CLOSED') {
            break;
        }
        usleep(1000);
    } while (hrtime(true) < $deadline);
    check($publication === 'CLOSED', 'Closure is published before drain');
    check(proc_get_status($closure[0])['running'], 'Closer waits for existing worker to exit');
    operate(['acquire', 'closed-dump'], 1);
    check(proc_terminate($closure[0], 9), 'Kill closer after CLOSED');
} finally {
    fclose($permit);
    finish($closure, -9);
}
try {
    MemberAdmission::run($db, static fn() => throw new RuntimeException('Closed worker was admitted'));
    throw new RuntimeException('Admission bypassed CLOSED');
} catch (MemberAuthException) {
    check(file_get_contents($root . '/publication') === 'CLOSED', 'CLOSED survived closer death');
}
$session = file_get_contents($witness . '/restore-closed');
operate(['close-restore']);
check(file_get_contents($witness . '/restore-closed') === $session, 'Retry preserves restore session');
file_put_contents($root . '/publication', IsolatedReceiptKeys::PUBLICATION);
operate(['acquire', 'rolled-back-publication'], 1);
try {
    MemberAdmission::run($db, static fn() => throw new RuntimeException('Rolled-back worker was admitted'));
    throw new RuntimeException('Publication rollback bypassed CLOSED');
} catch (MemberAuthException) {
    operate(['close-restore']);
}

echo "STEP5-A isolated MySQL backup media, receipt keys and STEP5-B restore staging PASS\n";
