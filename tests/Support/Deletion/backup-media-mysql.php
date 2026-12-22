<?php
declare(strict_types=1);

use App\Middleware\RestoreDrainMiddleware;
use App\Service\Account\MemberAuthException;
use App\Service\Account\MemberAuthStatus;
use App\Service\Account\MemberSessions;
use App\Service\Admin\AdminAuth;
use App\Service\Admin\AdminDenied;
use App\Service\Deletion\DeletionLedger;
use App\Service\Deletion\DeletionRecord;
use App\Service\Deletion\IsolatedBackupCatalog;
use App\Service\Deletion\IsolatedBackupMedia;
use App\Service\Deletion\IsolatedLedgerStorage;
use App\Service\Deletion\IsolatedReceiptKeys;
use App\Service\Deletion\IsolatedRestoreFence;
use App\Service\Deletion\MemberAdmission;
use App\Service\Deletion\WithdrawalDeletionReceipts;
use App\Service\Deletion\WithdrawalTransitionRejected;
use App\Service\MaterialImages;
use App\Service\Practice\GuestStore;
use App\Service\Practice\OperationContext;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\ServiceUnavailableException;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\Utility\Text;
use Migrations\Migrations;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

require 'vendor/autoload.php';
require 'config/bootstrap.php';

// This CLI fixture must not render the application's generic HTTP error page on failure.
// Report locations and validated constraint names only: messages and arguments may contain fixture secrets.
$diagnosticCase = 'setup';
set_exception_handler(static function (Throwable $exception) use (&$diagnosticCase): void {
    fwrite(STDERR, 'STEP5 media case: ' . $diagnosticCase . PHP_EOL);
    do {
        fwrite(STDERR, $exception::class . ' at ' . basename($exception->getFile()) . ':' . $exception->getLine() . PHP_EOL);
        if (
            $exception instanceof PDOException && is_array($exception->errorInfo)
            && is_string($exception->errorInfo[2] ?? null)
            && preg_match("/\\ACheck constraint '[A-Za-z0-9_]+' is violated\\.\\z/", $exception->errorInfo[2])
        ) {
            fwrite(STDERR, $exception->errorInfo[2] . PHP_EOL);
        }
        foreach ($exception->getTrace() as $frame) {
            if (isset($frame['file'], $frame['line'])) {
                fwrite(STDERR, '  at ' . basename($frame['file']) . ':' . $frame['line'] . PHP_EOL);
            }
        }
        $exception = $exception->getPrevious();
    } while ($exception !== null);
    exit(1);
});

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function start(array $args, string $fault, int $clockOffset, string $commandName = 'isolated_backups'): array
{
    $environment = getenv();
    $environment['STEP5_TEST_FAULT'] = $fault;
    $environment['STEP5_TEST_CLOCK_OFFSET'] = (string)$clockOffset;
    $command = ['php', '-d', 'auto_prepend_file=' . __DIR__ . '/backup-media-fault.php',
        'bin/cake.php', $commandName, ...$args];
    $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $environment);
    check(is_resource($process), 'worker failed to start');
    stream_set_timeout($pipes[1], 10);
    stream_set_timeout($pipes[2], 10);

    return [$process, $pipes];
}

function finish(array $worker, int $expected): string
{
    [$process, $pipes] = $worker;
    fclose($pipes[0]);
    $error = stream_get_contents($pipes[2]);
    $output = stream_get_contents($pipes[1]);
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
    if ($actual !== $expected) {
        fwrite(STDERR, 'STEP5 worker exit: expected ' . $expected . ', actual ' . $actual . PHP_EOL);
    }
    check($actual === $expected, 'Unexpected worker status ' . $actual . ': ' . $error);

    return $output . $error;
}

function operate(array $args, int $expected = 0, int $clockOffset = 0, string $fault = ''): void
{
    finish(start($args, $fault, $clockOffset), $expected);
}

function provision(array $roots, string $case): array
{
    global $diagnosticCase;
    $diagnosticCase = $case;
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

/** Copy a synthetic isolated fixture while preserving private file permissions. */
function copyTree(string $source, string $target): void
{
    if (is_link($source)) {
        throw new RuntimeException('Fixture link is not expected');
    }
    if (is_dir($source)) {
        check(mkdir($target, 0700), 'Create copied fixture directory');
        foreach (array_diff(scandir($source) ?: [], ['.', '..']) as $entry) {
            copyTree($source . '/' . $entry, $target . '/' . $entry);
        }

        return;
    }
    check(copy($source, $target), 'Copy isolated fixture file');
    chmod($target, fileperms($source) & 0777);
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
$bookUrl = 'https://hb.afl.rakuten.co.jp/ichiba/restore-fixture/?link_type=text&ut=fixture';
$bookHtml = '<a href="' . str_replace('&', '&amp;', $bookUrl) . '" target="_blank" rel="nofollow sponsored noopener"'
    . ' style="word-wrap:break-word;">復元用の架空教材</a>';
$db->execute("INSERT INTO materials (code,material_type,title,status,created,modified)
    VALUES ('restore-book','WORKBOOK','Restore fixture','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
$db->execute(
    "INSERT INTO material_links (material_id,provider,affiliate_url,affiliate_html,status,created,modified)
    SELECT id,'rakuten',?,?,'DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) FROM materials WHERE code='restore-book'",
    [$bookUrl, $bookHtml],
);
$catalogMedia = $argv[1] . '/catalog-media';
putenv("QUESTION_MEDIA_ROOT=$catalogMedia");
$cover = imagecreatetruecolor(1, 1);
check($cover !== false, 'Synthetic catalog cover');
ob_start();
imagepng($cover);
$coverBytes = (string)ob_get_clean();
$coverId = (new MaterialImages($db))->store('restore-cover', $coverBytes, 'Cover', 'Fixture license', true);
$db->execute("UPDATE materials SET material_image_id=? WHERE code='restore-book'", [$coverId]);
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
operate(['compact-ledger'], 1);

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
    operate(['compact-ledger'], 1);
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
    operate(['compact-ledger'], 1);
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
$handler = new class implements RequestHandlerInterface {
    public int $calls = 0;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->calls++;

        return new Response();
    }
};
$middleware = new RestoreDrainMiddleware();
check(
    $middleware->process(new ServerRequest(['url' => '/pages/home']), $handler)->getStatusCode() === 200,
    'An ordinary HTTP handler is admitted before closure',
);
$latestBytes = file_get_contents($witness . '/latest');
check(is_string($latestBytes), 'Read the independent ledger witness');
file_put_contents($witness . '/latest', 'corrupt');
try {
    check(
        $middleware->process(new ServerRequest(['url' => '/pages/home']), $handler)->getStatusCode() === 200,
        'A public handler remains available during an unrelated member ledger failure',
    );
    $rejected = false;
    try {
        MemberAdmission::run($db, static fn() => MemberAdmission::current()?->withdrawalRecords());
    } catch (JsonException) {
        $rejected = true;
    }
    check($rejected, 'A corrupt ledger rejects member authorization');
} finally {
    file_put_contents($witness . '/latest', $latestBytes);
}
$witnessLock = fopen($witness . '/lock', 'rb');
check(is_resource($witnessLock) && flock($witnessLock, LOCK_EX), 'Hold independent witness lock');
try {
    check(
        $middleware->process(new ServerRequest(['url' => '/pages/home']), $handler)->getStatusCode() === 200,
        'An unrelated public handler remains available during a member witness timeout',
    );
    $rejected = false;
    try {
        MemberAdmission::run($db, static fn() => MemberAdmission::current()?->withdrawalRecords());
    } catch (RuntimeException) {
        $rejected = true;
    }
    check($rejected, 'Witness timeout rejects member authorization instead of using a cached permit');
} finally {
    fclose($witnessLock);
}
$objects = (string)getenv('WITHDRAWAL_ADMISSION_OBJECTS');
check(rename($objects, $objects . '-parked'), 'Hide the independent ledger objects');
try {
    check(
        $middleware->process(new ServerRequest(['url' => '/pages/home']), $handler)->getStatusCode() === 200,
        'A public handler remains available when member ledger objects are missing',
    );
    $rejected = false;
    try {
        MemberAdmission::run($db, static fn() => MemberAdmission::current()?->withdrawalRecords());
    } catch (MemberAuthException) {
        $rejected = true;
    }
    check($rejected, 'Missing ledger objects reject member authorization');
} finally {
    check(rename($objects . '-parked', $objects), 'Restore the independent ledger objects');
}
$worker = proc_open(
    ['php', 'tests/Support/Deletion/drain-worker.php'],
    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
    $pipes,
    null,
    getenv(),
);
check(is_resource($worker), 'HTTP drain worker failed to start');
stream_set_timeout($pipes[1], 10);
check(fgets($pipes[1]) === "entered\n", 'HTTP worker did not enter the publication gate');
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
    check(proc_get_status($closure[0])['running'], 'Closer waits for the admitted HTTP worker to exit');
    foreach (['/pages/home', '/api/v1/learning-sessions', '/poc/example'] as $path) {
        check(
            $middleware->process(new ServerRequest(['url' => $path]), $handler)->getStatusCode() === 503,
            'HTTP entry is unavailable after closure',
        );
    }
    check($handler->calls === 4, 'Closed HTTP requests never reach their handlers');
    check(
        str_contains(finish(start([], '', 0, 'poc02_purge'), 1), 'Restore admission unavailable.'),
        'Ordinary maintenance CLI is rejected by the shared drain gate',
    );
    check(
        str_contains(finish(start(['--apply'], '', 0, 'purge_guest_sessions'), 1), 'Restore admission unavailable.'),
        'Guest maintenance CLI is rejected by the shared drain gate',
    );
    operate(['acquire', 'closed-dump'], 1);
    check(proc_terminate($closure[0], 9), 'Kill closer after CLOSED');
} finally {
    fclose($pipes[0]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    check(proc_close($worker) === 0, 'HTTP drain worker exits after release');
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
check(
    substr((string)file_get_contents($witness . '/restore-closed'), 0, 32) === $session,
    'Retry preserves restore session',
);
file_put_contents($root . '/publication', IsolatedReceiptKeys::PUBLICATION);
operate(['acquire', 'rolled-back-publication'], 1);
check(
    $middleware->process(new ServerRequest(['url' => '/pages/home']), $handler)->getStatusCode() === 503,
    'Independent closure rejects rolled-back HTTP publication',
);
try {
    MemberAdmission::run($db, static fn() => throw new RuntimeException('Rolled-back worker was admitted'));
    throw new RuntimeException('Publication rollback bypassed CLOSED');
} catch (MemberAuthException) {
    operate(['close-restore']);
}

function selectRestoreTarget(string $runDir, string $phase, bool $keepSource = false): PDO
{
    $process = proc_open(
        ["$runDir/start-restore-target", $runDir, $phase, $keepSource ? 'keep-source' : ''],
        [STDIN, STDOUT, STDERR],
        $pipes,
    );
    check(is_resource($process) && proc_close($process) === 0, 'Provision restore target ' . $phase);
    $socket = "$runDir/restore-$phase/mysql.sock";
    $target = new PDO(
        'mysql:unix_socket=' . $socket . ';dbname=dev004_sandbox',
        'restore_sandbox',
        getenv('WITHDRAWAL_RESTORE_PASSWORD'),
    );
    putenv('WITHDRAWAL_RESTORE_SOCKET=' . $socket);
    putenv('WITHDRAWAL_RESTORE_SERVER_UUID=' . $target->query('SELECT @@server_uuid')->fetchColumn());

    return $target;
}

[$root, $witness] = provision($fixtureRoots, 'restore-apply');
$live = 'feaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
$control = 'fdaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
$operation = 'fbaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
$second = 'f7aaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
$secondOperation = 'f6aaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
$db->execute(
    "INSERT INTO members (id,incarnation_uuid,google_sub,email,status,created,modified)
    VALUES (9101,?,'synthetic-restore-target','target@example.invalid','ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)),
    (9102,?,'synthetic-restore-control','control@example.invalid','ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)),
    (9103,?,'synthetic-restore-second','second@example.invalid','ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
    [$live, $control, $second],
);
$db->execute(
    "INSERT INTO operation_receipts
    (operation_uuid,member_id,operation_type,request_hash,result_reference,expires_at,created,modified)
    VALUES ('f5aaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',9101,'START',UNHEX(REPEAT('11',32)),JSON_OBJECT(),
      UTC_TIMESTAMP(6) + INTERVAL 30 DAY,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
);
$db->execute(
    "INSERT INTO certifications (code,name,status,created,modified)
    VALUES ('restore-control','Synthetic shared certification','ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
);
$admin = new AdminAuth($db);
$adminPassword = bin2hex(random_bytes(24));
$adminTemp = $admin->provision('init', 'restore-control');
$admin->change($admin->login('restore-control', $adminTemp), '', $adminPassword);
$oldAdminToken = $admin->login('restore-control', $adminPassword);
check($admin->screen($oldAdminToken)['role'] === 'OWNER', 'Source administrator session is valid');
$db->execute("INSERT INTO publication_events (target_type,target_id,action,previous_status,new_status,
    admin_id,reason,created) SELECT 'certifications',c.id,'stop-certification','PUBLISHED','SUSPENDED',
    a.id,'restore fixture',UTC_TIMESTAMP(6) FROM certifications c JOIN admins a ON a.login_id='restore-control'
    WHERE c.code='restore-control'");
$oldAdminHash = $db->execute('SELECT HEX(token_hash) FROM admin_sessions WHERE revoked_at IS NULL')->fetchColumn(0);
$db->execute(
    "INSERT INTO member_sessions
    (member_id,token_hash,authenticated_at,last_accessed_at,expires_at,revoked_at,created,modified)
    VALUES (9101,UNHEX(REPEAT('dd',32)),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),
      UTC_TIMESTAMP(6) + INTERVAL 30 DAY,NULL,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
);
check(
    (int)$db->execute('SELECT COUNT(*) FROM member_sessions WHERE member_id = 9101
        AND expires_at = authenticated_at + INTERVAL 30 DAY AND revoked_at IS NULL')->fetchColumn(0) === 1,
    'The media fixture contains an unrevoked session satisfying the existing 30-day constraint',
);
$expiry = gmdate('Y-m-d\TH:i:s\Z', time() + 12 * 3600);
$db->execute(
    "INSERT INTO history_migrations
    (migration_uuid,source_snapshot_uuid,member_id,snapshot_hash,source_guest_hash,
     migrated_counts,completed_at,expires_at,created)
    VALUES (?, ?, 9101, UNHEX(REPEAT('ab',32)), UNHEX(REPEAT('bc',32)), ?, UTC_TIMESTAMP(6),
     UTC_TIMESTAMP(6) + INTERVAL 7 DAY, UTC_TIMESTAMP(6))",
    ['fcaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'f9aaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
        json_encode(['guest_absolute_expires_at' => $expiry, 'member_incarnation_uuid' => $live], JSON_THROW_ON_ERROR)],
);
$seeds = ['DevelopmentMastersSeed', 'DevelopmentCatalogSeed', 'DevelopmentPracticeSeed', 'DevelopmentQuestionMetadataSeed'];
foreach ($seeds as $seed) {
    check($migrations->seed(['seed' => $seed]), 'Seed synthetic learning data for restored HTTP');
}
$db->execute('SET @target=9101,@control=9102');
foreach (explode(';', trim(file_get_contents(__DIR__ . '/operations-fixture.sql'), ";\n")) as $statement) {
    $db->execute($statement);
}

$policyDirectory = dirname($root) . '/policies';
check(mkdir($policyDirectory, 0700), 'Create external synthetic policy directory');
foreach (['restore-terms', 'restore-privacy'] as $document) {
    $path = $policyDirectory . '/' . hash('sha256', $document) . '.txt';
    check(file_put_contents($path, $document) === strlen($document), 'Write synthetic policy document');
}
putenv('MEMBER_POLICY_ROOT=' . $policyDirectory);
$db->execute(
    "INSERT INTO policy_versions (policy_type,version_no,effective_from,requires_reconsent,content_hash,created,modified)
     VALUES ('TERMS','restore-1',UTC_TIMESTAMP(6),1,UNHEX(SHA2('restore-terms',256)),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)),
        ('PRIVACY','restore-1',UTC_TIMESTAMP(6),1,UNHEX(SHA2('restore-privacy',256)),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
);
touch($root . '/auth-flow.lock');
$controlProfile = ['subject' => 'synthetic-restore-control', 'email' => 'control@example.invalid'];
$signIn = static function (Connection $connection, array $profile): ?string {
    return MemberAdmission::run($connection, static fn() => MemberAdmission::oauthFinalization(
        static function () use ($connection, $profile): ?string {
            $members = new MemberSessions($connection);

            return $members->signIn($profile, array_column($members->policies(), 'id'));
        },
    ));
};
$oldControlCookie = $signIn($db, $controlProfile);
check(is_string($oldControlCookie), 'Issue a genuine member cookie before any restore');
$dependencies = [
    'answers' => 'member_id',
    'bookmarks' => 'member_id',
    'learning_preferences' => 'member_id',
    'member_consents' => 'member_id',
    'operation_receipts' => 'member_id',
    'member_sessions' => 'member_id',
    'learning_sessions' => 'member_id',
    'learning_session_items' => 'learning_session_id',
    'test_draft_answers' => 'learning_session_item_id',
    'test_results' => 'learning_session_id',
    'test_domain_results' => 'test_result_id',
];
$originalDependencies = [];
foreach ([9101, 9102] as $memberId) {
    $learning = Text::uuid();
    $result = Text::uuid();
    $question = $db->execute(
        'SELECT id,exam_version_id,question_id,question_version_id FROM exam_questions ORDER BY id LIMIT 1',
    )->fetch('assoc');
    $db->execute(
        "INSERT INTO learning_sessions (id,member_id,exam_version_id,mode,settings,status,started_at,created,modified)
        VALUES (?,?,?,'MOCK_TEST',JSON_OBJECT(),'COMPLETED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
        [$learning, $memberId, $question['exam_version_id']],
    );
    $db->execute(
        "INSERT INTO learning_session_items
        (learning_session_id,exam_question_id,question_version_id,position,choice_order,status,created,modified)
        VALUES (?,?,?,1,JSON_ARRAY(),'UNANSWERED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
        [$learning, $question['id'], $question['question_version_id']],
    );
    $item = $db->execute('SELECT id FROM learning_session_items WHERE learning_session_id = ?', [$learning])
        ->fetchColumn(0);
    $db->execute(
        'INSERT INTO answers
        (id,learning_session_item_id,member_id,learning_session_id,exam_version_id,question_id,question_version_id,
        selected_choices,is_correct,answered_at,created)
        VALUES (?,?,?,?,?,?,?,JSON_ARRAY(),0,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
        [Text::uuid(), $item, $memberId, $learning,
            $question['exam_version_id'], $question['question_id'], $question['question_version_id']],
    );
    $db->execute(
        'INSERT INTO bookmarks (member_id,question_id,created,modified) VALUES (?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
        [$memberId, $question['question_id']],
    );
    $db->execute(
        'INSERT INTO learning_preferences (member_id,exam_version_id,settings,created,modified)
        VALUES (?,?,JSON_OBJECT(),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
        [$memberId, $question['exam_version_id']],
    );
    $db->execute(
        'INSERT IGNORE INTO member_consents (member_id,policy_version_id,consented_at,created)
        SELECT ?,id,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) FROM policy_versions',
        [$memberId],
    );
    if ($memberId === 9102) {
        $db->execute(
            "INSERT INTO operation_receipts
            (operation_uuid,member_id,operation_type,request_hash,result_reference,expires_at,created,modified)
            VALUES (?,?,'START',UNHEX(REPEAT('11',32)),JSON_OBJECT(),
            UTC_TIMESTAMP(6)+INTERVAL 30 DAY,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
            [Text::uuid(), $memberId],
        );
    }
    $db->execute(
        'INSERT INTO test_draft_answers (learning_session_item_id,selected_choices,created,modified)
        VALUES (?,JSON_ARRAY(),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
        [$item],
    );
    $db->execute(
        'INSERT INTO test_results VALUES (?,?,1,1,0,0,0,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
        [$result, $learning],
    );
    $db->execute(
        'INSERT INTO test_domain_results
        (test_result_id,exam_domain_id,question_count,answered_count,correct_count,unanswered_count,excluded_count,created)
        SELECT ?,id,1,1,0,0,0,UTC_TIMESTAMP(6) FROM exam_domains WHERE exam_version_id = ? ORDER BY id LIMIT 1',
        [$result, $question['exam_version_id']],
    );
    $parents = [
        'member_id' => $memberId, 'learning_session_id' => $learning,
        'learning_session_item_id' => $item, 'test_result_id' => $result,
    ];
    foreach ($dependencies as $table => $parent) {
        $rows = $db->execute("SELECT * FROM $table WHERE $parent = ? ORDER BY id", [$parents[$parent]])
            ->fetchAll('assoc');
        check($rows !== [], 'The fixture contains ' . $table . ' for ' . $memberId);
        $originalDependencies[$memberId][$table] = $rows;
    }
}
$verifyDependencies = static function (PDO $target) use ($originalDependencies): void {
    foreach ($originalDependencies as $memberId => $tables) {
        foreach ($tables as $table => $rows) {
            $read = $target->prepare("SELECT * FROM $table WHERE id = ?");
            foreach ($rows as $row) {
                $read->execute([$row['id']]);
                $expected = $memberId === 9101 || $table === 'member_sessions' ? false : $row;
                check($read->fetch(PDO::FETCH_ASSOC) === $expected, 'Restore dependency comparison for ' . $table);
            }
        }
    }
};
$oldControlHash = $db->execute('SELECT HEX(token_hash) FROM member_sessions WHERE member_id = 9102')->fetchColumn(0);
check(is_string($oldControlHash), 'Capture the valid synthetic token hash before restoration');
$oldBrowserContext = MemberSessions::browserContext(null);
$guestBody = str_repeat('c', 64) . '.' . (time() + 3600);
$guestSign = new ReflectionMethod(GuestStore::class, 'sign');
$oldGuest = $guestBody . '.' . $guestSign->invoke(null, 'identity', $guestBody);
check(GuestStore::boundActor($oldGuest) !== null, 'Old Guest identity was valid before restoration');
putenv('OPERATION_CONTEXT_ACTIVE_KEY=k1');
putenv('OPERATION_CONTEXT_EPOCH=' . str_repeat('b', 32));
putenv('OPERATION_CONTEXT_KEYS=' . json_encode(['k1' => str_repeat('c', 64)], JSON_THROW_ON_ERROR));
$contextActor = ['member', '9102', $control];
$contextTarget = ['sample-ai', '2026', 'SINGLE_QUESTION', 'practice-example-1', null, null];
$oldOperation = (new OperationContext($db))->issue($contextActor, 'start', $contextTarget);
$oldSnapshot = Text::uuid();
$oldMigration = (new OperationContext($db))->issue(
    $contextActor,
    'history-migration',
    [$oldSnapshot, MemberSessions::actorContext($oldControlCookie)],
);
$oldWithdrawalId = Text::uuid();
$oldWithdrawalClaims = [$control, 'synthetic-session', $oldWithdrawalId, time()];
$oldWithdrawal = (new OperationContext($db))->issueWithdrawal($oldWithdrawalClaims);
check((new OperationContext($db))->matchesWithdrawal($oldWithdrawal, $oldWithdrawalClaims), 'Original proof is valid');
operate(['acquire', 'base']);
$boundary = entries($root, $witness, $db)['base']['boundary'];
operate(['stage-restore', 'staged', 'base', '--boundary', $boundary]);
$before = file_get_contents($witness . '/latest');
putenv('APP_ENV=gap011-isolated');
try {
    $ledger = new DeletionLedger(
        new IsolatedLedgerStorage((string)getenv('WITHDRAWAL_ADMISSION_OBJECTS'), $witness),
        'fixture',
        'withdrawals',
        1,
        [1 => (string)hex2bin((string)getenv('WITHDRAWAL_ADMISSION_KEY'))],
    );
    $now = time();
    check($ledger->prepare(
        $ledger->latest(),
        $control,
        'f8aaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
        $now - 5,
        $now + 60,
        $db,
    ), 'Prepare control');
    foreach ([[$live, $operation], [$second, $secondOperation]] as [$generation, $op]) {
        check($ledger->prepare($ledger->latest(), $generation, $op, $now - 5, $now + 60, $db), 'Prepare target');
        check($ledger->advance($ledger->latest(), $generation, $op, 'pending', null, $db), 'Begin authorization');
        $pending = $ledger->inspect($generation);
        check(
            $ledger->advance($pending['commit'], $generation, $op, 'authorize', $pending['pending'], $db),
            'Authorize target',
        );
    }
} finally {
    putenv('APP_ENV=dev004-isolated');
}
$proofDirectory = dirname($root) . '/proofs';
$proofWitness = $witness . '/proofs';
mkdir($proofDirectory, 0700);
mkdir($proofWitness, 0700);
mkdir(dirname($root) . '/member-login', 0700);
touch($root . '/auth-flow.lock');
touch($proofWitness . '/lock');
$emptyProofs = '{"version":0,"records":{}}';
file_put_contents($proofDirectory . '/records', $emptyProofs);
file_put_contents($proofWitness . '/latest', hash('sha256', $emptyProofs));
putenv('MEMBER_LOGIN_SESSION_BASE=' . dirname($root));
putenv('WITHDRAWAL_TEST_STATE=' . $proofDirectory);
putenv('WITHDRAWAL_TEST_WITNESS=' . $proofWitness);
putenv('WITHDRAWAL_TEST_AUTH_EPOCH=' . str_repeat('a', 32));
putenv('OPERATION_CONTEXT_ACTIVE_KEY=k1');
putenv('OPERATION_CONTEXT_EPOCH=' . str_repeat('b', 32));
putenv('OPERATION_CONTEXT_KEYS=' . json_encode(['k1' => str_repeat('c', 64)], JSON_THROW_ON_ERROR));
putenv('WITHDRAWAL_FINALIZATION=isolated');
putenv('WITHDRAWAL_RECOVERY=isolated');
putenv('LEARNING_SESSION_EPOCH=' . str_repeat('d', 32));
$recovery = ['--target', $live, '--apply'];
$replacement = 'f4aaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
foreach (['b', 'c', 'd', 'e'] as $phase) {
    $diagnosticCase = 'restore-apply-' . $phase;
    if ($phase === 'c' || $phase === 'd') {
        $fault = $phase === 'c' ? 'kill-before-completion' : 'kill-completion';
        finish(start($recovery, $fault, 0, 'recover_withdrawals'), -9);
        check(
            (int)$db->execute('SELECT COUNT(*) FROM withdrawal_deletion_receipts')->fetchColumn(0) === 1,
            'Real withdrawal receipt retained at phase ' . $phase,
        );
        $state = MemberAdmission::managementLedger($db)->lookup($live)?->state;
        check($state === ($phase === 'c' ? 'AUTHORIZED' : 'COMPLETED'), 'Ledger state at phase ' . $phase);
    }
    if ($phase === 'e') {
        finish(start([...$recovery, '--cleanup-receipts'], '', 0, 'recover_withdrawals'), 0);
        check(
            (int)$db->execute('SELECT COUNT(*) FROM withdrawal_deletion_receipts')->fetchColumn(0) === 0,
            'E acquired after ordinary TB47 cleanup',
        );
        $db->execute(
            "INSERT INTO members (id,incarnation_uuid,google_sub,email,status,created,modified)
            VALUES (9101,?,'synthetic-restore-replacement','replacement@example.invalid',
                    'ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
            [$replacement],
        );
    }
    operate(['acquire', 'media-' . $phase]);
    $phaseBoundary = entries($root, $witness, $db)['media-' . $phase]['boundary'];
    operate(['stage-restore', 'work-' . $phase, 'media-' . $phase, '--boundary', $phaseBoundary]);

    if ($phase === 'b' || $phase === 'c') {
        // Fork the fully acquired fixture before the next source-side recovery advances its ledger.
        $branchDirectory = $fixtureRoots[0] . '/restore-' . ($phase === 'b' ? 'live-b' : 'live-c');
        $branchRoot = $branchDirectory . '/root';
        $branchObjects = $branchDirectory . '/objects';
        $branchWitness = $fixtureRoots[1] . '/restore-' . ($phase === 'b' ? 'live-b' : 'live-c');
        check(mkdir($branchDirectory, 0700), 'Create isolated restore branch');
        copyTree($root, $branchRoot);
        copyTree(dirname($root) . '/objects', $branchObjects);
        copyTree($witness, $branchWitness);
        putenv('WITHDRAWAL_ADMISSION_ROOT=' . $branchRoot);
        putenv('WITHDRAWAL_ADMISSION_OBJECTS=' . $branchObjects);
        putenv('WITHDRAWAL_ADMISSION_WITNESS=' . $branchWitness);
        putenv('MEMBER_LOGIN_SESSION_BASE=' . dirname($branchRoot));
        check(mkdir(dirname($branchRoot) . '/member-login', 0700), 'Create branch login session namespace');

        if ($phase === 'b') {
            // B replays a live member and clears every old authentication surface before completion.
            file_put_contents(dirname($branchRoot) . '/member-login/sess_old-consent', 'old-oauth-and-consent');
            $guestDirectory = TMP . 'sessions' . DIRECTORY_SEPARATOR . 'guest-practice';
            $guestDirectoryCreated = false;
            if (!is_dir($guestDirectory)) {
                check(mkdir($guestDirectory, 0700, true), 'Create isolated guest session directory');
                $guestDirectoryCreated = true;
            }
            check((scandir($guestDirectory) ?: []) === ['.', '..'], 'Guest test namespace is empty');
            $guestId = str_repeat('e', 64);
            $guestPending = str_repeat('f', 32);
            file_put_contents($guestDirectory . '/sess_' . $guestId, 'old-guest-session');
            file_put_contents($guestDirectory . '/pending-' . $guestPending, 'old-pending-session');

            $oldToken = str_repeat('1', 64);
            $tokenHash = new ReflectionMethod(MemberSessions::class, 'tokenHash');
            $oldTokenHash = $tokenHash->invoke(null, $oldToken);
            $context = new OperationContext($db);
            $oldOperationEpoch = $context->configuration()[1];
            $sign = new ReflectionMethod(GuestStore::class, 'sign');
            $identity = new ReflectionMethod(GuestStore::class, 'identity');
            $guestIdentity = str_repeat('2', 64) . '.' . sprintf('%010d', time() + 300);
            $guestCookie = $guestIdentity . '.' . $sign->invoke(null, 'identity', $guestIdentity);
            check($identity->invoke(null, $guestCookie) === $guestCookie, 'Old guest cookie is initially valid');

            $proofState = '{"version":1,"records":{"old-proof":{"purpose":"withdrawal-reauth"}}}';
            file_put_contents($proofDirectory . '/records', $proofState);
            file_put_contents($proofWitness . '/latest', hash('sha256', $proofState));
            operate(['close-restore']);

            // CLOSED authorizes only a restore completion, not an ordinary ledger CAS;
            // the restore permit must also stop working as soon as its fence is released.
            $closedStorage = new IsolatedLedgerStorage($branchObjects, $branchWitness, $db);
            $closedLedger = MemberAdmission::managementLedger($db);
            $closedHead = $closedLedger->latest();
            $earlierHead = DeletionLedger::commit(json_decode($before, true, flags: JSON_THROW_ON_ERROR));
            $detachedFence = null;
            $detachedGeneration = null;
            MemberAdmission::manageClosedRestore($db, static function (
                string $directory,
                string $witness,
                string $session,
                IsolatedRestoreFence $fence,
                int $generation,
            ) use (
                $closedStorage,
                $closedHead,
                &$detachedFence,
                &$detachedGeneration,
            ): void {
                $rejected = false;
                try {
                    $closedStorage->compareAndSwap($closedHead, $closedHead);
                } catch (MemberAuthException) {
                    $rejected = true;
                }
                check($rejected, 'Ordinary ledger CAS is rejected while the restore gate is CLOSED');
                $detachedFence = $fence;
                $detachedGeneration = $generation;
            });
            check($detachedFence instanceof IsolatedRestoreFence && is_int($detachedGeneration), 'Capture test fence');
            $rejected = false;
            try {
                $closedStorage->compareAndSwapForRestore($closedHead, $closedHead, $detachedFence, $detachedGeneration);
            } catch (MemberAuthException) {
                $rejected = true;
            }
            check($rejected, 'Restore CAS is rejected after the closed fence is released');

            $epochPath = $branchWitness . '/restore-auth-epoch';
            $epochBytes = file_get_contents($epochPath);
            check(is_string($epochBytes) && strlen($epochBytes) === 65, 'Read the isolated restore epoch');
            $wrongEpoch = ($epochBytes[0] === '0' ? '1' : '0') . substr($epochBytes, 1);
            check(file_put_contents($epochPath, $wrongEpoch) === strlen($wrongEpoch), 'Alter isolated epoch fixture');
            try {
                foreach (
                    [
                        static fn() => $tokenHash->invoke(null, $oldToken),
                        static fn() => $sign->invoke(null, 'identity', $guestIdentity),
                        static fn() => $context->configuration(),
                    ] as $authentication
                ) {
                    $rejected = false;
                    try {
                        $authentication();
                    } catch (Throwable $error) {
                        if (!$error instanceof RuntimeException && !$error instanceof ServiceUnavailableException) {
                            throw $error;
                        }
                        $rejected = true;
                    }
                    check($rejected, 'A restore epoch not bound to CLOSED is rejected');
                }
            } finally {
                check(file_put_contents($epochPath, $epochBytes) === strlen($epochBytes), 'Restore epoch fixture');
            }

            $newOperationEpoch = $context->configuration()[1];
            $newTokenHash = $tokenHash->invoke(null, $oldToken);
            check($newOperationEpoch !== $oldOperationEpoch, 'Restore invalidated old operation context');
            check($newTokenHash !== $oldTokenHash, 'Restore invalidated old member token namespace');
            check($identity->invoke(null, $guestCookie) === null, 'Restore invalidated old guest cookie');

            $branchTarget = selectRestoreTarget($argv[3], 'live-b');
            $branchApply = ['apply-restore', 'restored-live-b', 'work-b'];
            operate($branchApply, -9, 0, 'kill-after-replay');
            check(
                (int)$branchTarget->query('SELECT COUNT(*) FROM withdrawal_deletion_receipts')->fetchColumn() === 2
                && MemberAdmission::managementLedger($db)->lookup($live)?->state === 'AUTHORIZED'
                && entries($branchRoot, $branchWitness, $db)['restored-live-b']['keyGenerations'] === [1]
                && is_file(dirname($branchRoot) . '/member-login/sess_old-consent'),
                'B stopped after the deletion and new TB47 committed, with completion and login purge still pending',
            );
            $emptyProof = '{"version":1,"records":[]}';
            check(file_put_contents($proofDirectory . '/records', $emptyProof) === strlen($emptyProof), 'Alter proof fixture');
            operate($branchApply, 1);
            check(
                entries($branchRoot, $branchWitness, $db)['restored-live-b']['result'] === 'sql-verified'
                && (int)$branchTarget->query('SELECT COUNT(*) FROM member_sessions')->fetchColumn() === 0,
                'Proof mismatch is rejected after SQL verification and session invalidation',
            );
            check(
                file_get_contents($proofDirectory . '/records') === $emptyProof
                && file_get_contents($proofWitness . '/latest') === hash('sha256', $proofState),
                'A mismatched empty proof and independent witness are not silently repaired',
            );
            check(file_get_contents($branchRoot . '/publication') === 'CLOSED', 'Proof mismatch remains CLOSED');
            check(file_put_contents($proofDirectory . '/records', $proofState) === strlen($proofState), 'Restore proof fixture');
            operate($branchApply, -9, 0, 'kill-proof-clear');
            check(
                str_starts_with((string)file_get_contents($proofWitness . '/latest'), 'restore-clear:'),
                'SIGKILL left the idempotent proof-clear marker',
            );

            $branchCatalogPath = $branchRoot . '/restore/catalog';
            $branchCatalogWitness = $branchWitness . '/backup-catalog.sha256';
            $catalogBytes = file_get_contents($branchCatalogPath);
            check(is_string($catalogBytes), 'Read the restore catalog fixture');
            $catalog = json_decode($catalogBytes, true, flags: JSON_THROW_ON_ERROR);
            $catalog['restored-live-b']['ledger'] = $earlierHead->fields();
            $changedCatalog = json_encode($catalog, JSON_THROW_ON_ERROR);
            file_put_contents($branchCatalogPath, $changedCatalog);
            file_put_contents($branchCatalogWitness, hash('sha256', $changedCatalog));
            try {
                operate($branchApply, 1);
                check(
                    str_starts_with((string)file_get_contents($proofWitness . '/latest'), 'restore-clear:'),
                    'A non-completion ledger change cannot advance the interrupted restore',
                );
            } finally {
                file_put_contents($branchCatalogPath, $catalogBytes);
                file_put_contents($branchCatalogWitness, hash('sha256', $catalogBytes));
            }
            foreach (['old-receipt', 'different-epoch'] as $invalidEvidence) {
                $worker = start($branchApply, 'pause-receipt-check', 0);
                check(fgets($worker[1][1]) === "receipt-check\n", 'B reached the receipt readback');
                try {
                    if ($invalidEvidence === 'old-receipt') {
                        $ledger = MemberAdmission::managementLedger($db);
                        $ring = (new IsolatedReceiptKeys($branchRoot, $branchWitness))->read();
                        $oldSigner = WithdrawalDeletionReceipts::managedWorker($ring);
                        $mac = new ReflectionMethod(WithdrawalDeletionReceipts::class, 'mac');
                        $replace = $branchTarget->prepare(
                            'UPDATE withdrawal_deletion_receipts SET verification_mac = UNHEX(?) WHERE operation_uuid = ?',
                        );
                        foreach ($branchTarget->query('SELECT * FROM withdrawal_deletion_receipts')->fetchAll() as $row) {
                            $signed = $mac->invoke(
                                $oldSigner,
                                $ledger->lookup($row['incarnation_uuid']),
                                $row['verified_at'],
                                $ring['current'],
                            );
                            $replace->execute([$signed, $row['operation_uuid']]);
                        }
                    } else {
                        file_put_contents($epochPath, substr($epochBytes, 0, 33) . str_repeat('a', 32));
                    }
                    finish($worker, 1);
                } finally {
                    file_put_contents($epochPath, $epochBytes);
                }
                check(
                    MemberAdmission::managementLedger($db)->lookup($live)?->state === 'AUTHORIZED',
                    'B rejects ' . $invalidEvidence . ' before completion',
                );
            }
            operate($branchApply, -9, 0, 'kill-before-completion');
            check(
                MemberAdmission::managementLedger($db)->lookup($live)?->state === 'AUTHORIZED'
                && (int)$branchTarget->query('SELECT COUNT(*) FROM withdrawal_deletion_receipts')->fetchColumn() === 2,
                'B interrupted before completion CAS retains both committed receipts',
            );
            operate($branchApply, -9, 0, 'kill-completion');
            $ledger = MemberAdmission::managementLedger($db);
            $confirmed = $ledger->lookup($live)?->state === 'COMPLETED' ? $live : $second;
            $committed = $ledger->lookup($confirmed)?->fields();
            check(($committed[2] ?? null) === 'COMPLETED', 'B CAS committed before SIGKILL');
            operate($branchApply);
            check(
                $ledger->lookup($live)?->state === 'COMPLETED' && $ledger->lookup($second)?->state === 'COMPLETED'
                && $ledger->lookup($confirmed)?->fields() === $committed
                && (int)$branchTarget->query('SELECT COUNT(*) FROM withdrawal_deletion_receipts')->fetchColumn() === 0,
                'B retry completes remaining targets, preserves the confirmed CAS and cleans TB47',
            );
            $verifyDependencies($branchTarget);
            check(
                entries($branchRoot, $branchWitness, $db)['restored-live-b']['result'] === 'replayed',
                'Normal B media is accepted after proof-clear retry',
            );
            check(
                (int)$branchTarget->query('SELECT COUNT(*) FROM member_sessions')->fetchColumn() === 0,
                'Restored old member sessions were physically erased',
            );
            check(
                !is_file(dirname($branchRoot) . '/member-login/sess_old-consent'),
                'Old OAuth and pending-consent session file was erased',
            );
            check(
                !is_file($guestDirectory . '/sess_' . $guestId)
                && !is_file($guestDirectory . '/pending-' . $guestPending),
                'Old Guest session and pending file were erased',
            );
            if ($guestDirectoryCreated) {
                check(rmdir($guestDirectory), 'Remove empty guest test namespace');
            }
            $clearedProofs = json_decode((string)file_get_contents($proofDirectory . '/records'), true);
            check(($clearedProofs['records'] ?? null) === [], 'Short-lived reauthentication proof was erased');
            check(file_get_contents($branchRoot . '/publication') === 'CLOSED', 'B restore remains CLOSED');
            check(unlink($branchWitness . '/restore-closed'), 'Open simulation removes the CLOSED marker');
            file_put_contents($branchRoot . '/publication', IsolatedReceiptKeys::PUBLICATION);
            check(
                $middleware->process(new ServerRequest(['url' => '/pages/home']), $handler)->getStatusCode() === 503,
                'Removing CLOSED without an independent OPEN cannot admit HTTP requests',
            );
            check(
                $tokenHash->invoke(null, $oldToken) === $newTokenHash,
                'External member epoch stays active after the future publication boundary',
            );
            check(
                $context->configuration()[1] === $newOperationEpoch,
                'External operation epoch stays active after the future publication boundary',
            );
        } else {
            // C is captured after the deletion transaction while the independent ledger is AUTHORIZED.
            $mismatchDirectory = $fixtureRoots[0] . '/restore-live-c-mismatch';
            $mismatchRoot = $mismatchDirectory . '/root';
            $mismatchObjects = $mismatchDirectory . '/objects';
            $mismatchWitness = $fixtureRoots[1] . '/restore-live-c-mismatch';
            check(mkdir($mismatchDirectory, 0700), 'Create mismatched-evidence branch');
            copyTree($root, $mismatchRoot);
            copyTree(dirname($root) . '/objects', $mismatchObjects);
            copyTree($witness, $mismatchWitness);
            $mismatchCatalogPath = $mismatchRoot . '/restore/catalog';
            $mismatchCatalog = json_decode((string)file_get_contents($mismatchCatalogPath), true, flags: JSON_THROW_ON_ERROR);
            $oldSqlExpiry = str_replace(['T', 'Z'], [' ', '.000000'], $expiry);
            $newSqlExpiry = str_replace(['T', 'Z'], [' ', '.000000'], gmdate('Y-m-d\\TH:i:s\\Z', time() + 13 * 3600));
            foreach (['media-c', 'work-c'] as $assetId) {
                $sqlPath = $mismatchRoot . '/restore/media/' . $assetId . '.sql';
                $sql = (string)file_get_contents($sqlPath);
                check(str_contains($sql, $oldSqlExpiry), 'C dump contains the minimized original TB26 expiry');
                $sql = str_replace($oldSqlExpiry, $newSqlExpiry, $sql);
                file_put_contents($sqlPath, $sql);
                $mismatchCatalog[$assetId]['digest'] = hash_file('sha256', $sqlPath);
            }
            $mismatchCatalogBytes = json_encode($mismatchCatalog, JSON_THROW_ON_ERROR);
            file_put_contents($mismatchCatalogPath, $mismatchCatalogBytes);
            file_put_contents(
                $mismatchWitness . '/backup-catalog.sha256',
                hash('sha256', $mismatchCatalogBytes),
            );
            putenv('WITHDRAWAL_ADMISSION_ROOT=' . $mismatchRoot);
            putenv('WITHDRAWAL_ADMISSION_OBJECTS=' . $mismatchObjects);
            putenv('WITHDRAWAL_ADMISSION_WITNESS=' . $mismatchWitness);
            putenv('MEMBER_LOGIN_SESSION_BASE=' . $mismatchDirectory);
            check(mkdir($mismatchDirectory . '/member-login', 0700), 'Create mismatch login namespace');
            operate(['close-restore']);
            $mismatchTarget = selectRestoreTarget($argv[3], 'live-c-mismatch');
            operate(['apply-restore', 'restored-live-c-mismatch', 'work-c'], 1);
            check(
                entries($mismatchRoot, $mismatchWitness, $db)['restored-live-c-mismatch']['result']
                    === 'evidence-insufficient',
                'TB26 acquisition and restored current rows mismatch is rejected',
            );
            check(
                (int)$mismatchTarget->query('SELECT COUNT(*) FROM withdrawal_deletion_receipts')->fetchColumn() === 1,
                'Mismatch refusal keeps the old TB47 in place',
            );
            check(
                MemberAdmission::managementLedger($db)->lookup($live)?->state === 'AUTHORIZED',
                'Mismatch refusal does not complete the independent ledger',
            );
            check(file_get_contents($mismatchRoot . '/publication') === 'CLOSED', 'Mismatch refusal remains CLOSED');

            $legacyDirectory = $fixtureRoots[0] . '/restore-live-c-no-tb26';
            $legacyRoot = $legacyDirectory . '/root';
            $legacyObjects = $legacyDirectory . '/objects';
            $legacyWitness = $fixtureRoots[1] . '/restore-live-c-no-tb26';
            check(mkdir($legacyDirectory, 0700), 'Create legacy-evidence branch');
            copyTree($root, $legacyRoot);
            copyTree(dirname($root) . '/objects', $legacyObjects);
            copyTree($witness, $legacyWitness);
            $legacyCatalogPath = $legacyRoot . '/restore/catalog';
            $legacyCatalog = json_decode((string)file_get_contents($legacyCatalogPath), true, flags: JSON_THROW_ON_ERROR);
            foreach (['media-c', 'work-c'] as $assetId) {
                unset($legacyCatalog[$assetId]['acquisition']['tb26']);
            }
            $legacyCatalogBytes = json_encode($legacyCatalog, JSON_THROW_ON_ERROR);
            file_put_contents($legacyCatalogPath, $legacyCatalogBytes);
            file_put_contents($legacyWitness . '/backup-catalog.sha256', hash('sha256', $legacyCatalogBytes));
            putenv('WITHDRAWAL_ADMISSION_ROOT=' . $legacyRoot);
            putenv('WITHDRAWAL_ADMISSION_OBJECTS=' . $legacyObjects);
            putenv('WITHDRAWAL_ADMISSION_WITNESS=' . $legacyWitness);
            putenv('MEMBER_LOGIN_SESSION_BASE=' . $legacyDirectory);
            check(mkdir($legacyDirectory . '/member-login', 0700), 'Create legacy login namespace');
            operate(['close-restore']);
            $legacyTarget = selectRestoreTarget($argv[3], 'live-c-no-tb26');
            operate(['apply-restore', 'restored-live-c-no-tb26', 'work-c'], 1);
            check(
                entries($legacyRoot, $legacyWitness, $db)['restored-live-c-no-tb26']['result']
                    === 'evidence-insufficient',
                'C media without an acquired TB26 digest is rejected',
            );
            check(
                (int)$legacyTarget->query('SELECT COUNT(*) FROM withdrawal_deletion_receipts')->fetchColumn() === 1,
                'Legacy-evidence refusal keeps the old TB47 in place',
            );
            check(file_get_contents($legacyRoot . '/publication') === 'CLOSED', 'Legacy-evidence refusal remains CLOSED');

            putenv('WITHDRAWAL_ADMISSION_ROOT=' . $branchRoot);
            putenv('WITHDRAWAL_ADMISSION_OBJECTS=' . $branchObjects);
            putenv('WITHDRAWAL_ADMISSION_WITNESS=' . $branchWitness);
            putenv('MEMBER_LOGIN_SESSION_BASE=' . dirname($branchRoot));
            $branchTarget = selectRestoreTarget($argv[3], 'live-c');
            operate(['close-restore']);
            $branchApply = ['apply-restore', 'restored-live-c', 'work-c'];
            operate($branchApply, -9, 0, 'kill-completion');
            check(
                MemberAdmission::managementLedger($db)->lookup($live)?->state === 'COMPLETED',
                'C restore CAS completed before the interrupted catalog result',
            );
            operate($branchApply);
            check(
                entries($branchRoot, $branchWitness, $db)['restored-live-c']['result'] === 'replayed',
                'Normal C media is accepted after completion-CAS retry',
            );
            check(
                (int)$branchTarget->query('SELECT COUNT(*) FROM withdrawal_deletion_receipts')->fetchColumn() === 0,
                'C old TB47 was safely cleaned under the restore fence',
            );
            $cMigration = $branchTarget->query(
                "SELECT member_id,migrated_counts,HEX(snapshot_hash),expires_at FROM history_migrations
                 WHERE migration_uuid = 'fcaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa'",
            )->fetch(PDO::FETCH_NUM);
            check(
                $cMigration === [null, '{}', str_repeat('0', 64), str_replace(['T', 'Z'], [' ', '.000000'], $expiry)],
                'C TB26 retains the original absolute Guest expiry and minimized fields',
            );
            check(file_get_contents($branchRoot . '/publication') === 'CLOSED', 'C restore remains CLOSED');
        }

        putenv('WITHDRAWAL_ADMISSION_ROOT=' . $root);
        putenv('WITHDRAWAL_ADMISSION_OBJECTS=' . dirname($root) . '/objects');
        putenv('WITHDRAWAL_ADMISSION_WITNESS=' . $witness);
        putenv('MEMBER_LOGIN_SESSION_BASE=' . dirname($root));
    }
}

// Use an isolated copy of A–E before any restored DB becomes an additional unconfirmed medium.
$diagnosticCase = 'step5d-compaction';
$compaction = $fixtureRoots[0] . '/step5d-compaction';
$compactRoot = $compaction . '/root';
$compactObjects = $compaction . '/objects';
$compactWitness = $fixtureRoots[1] . '/step5d-compaction';
check(mkdir($compaction, 0700), 'Create compact fixture');
copyTree($root, $compactRoot);
copyTree(dirname($root) . '/objects', $compactObjects);
copyTree($witness, $compactWitness);
putenv('WITHDRAWAL_ADMISSION_ROOT=' . $compactRoot);
putenv('WITHDRAWAL_ADMISSION_OBJECTS=' . $compactObjects);
putenv('WITHDRAWAL_ADMISSION_WITNESS=' . $compactWitness);
try {
    $ledger = MemberAdmission::managementLedger($db);
    $catalog = entries($compactRoot, $compactWitness, $db);
    $acquiredB = DeletionLedger::commit($catalog['media-b']['acquisition']['ledger']);
    $preCompact = $ledger->latest();
    $generationLock = $compactRoot . '/generation-' . $live . '.lock';
    touch($generationLock);
    $flow = $ledger->authenticationFlow();
    check($ledger->lookup($live)?->state === 'COMPLETED', 'Fixture has a completed retirement before compaction');
    operate(['compact-ledger'], 0, $elapsed);
    check($ledger->lookup($live)?->state === 'COMPLETED', 'Elapsed retention alone never retires the record');
    check($ledger->scan($acquiredB)[$live]->state === 'AUTHORIZED', 'Fixed acquisition B survives logical compaction');
    check($ledger->authenticationFlow() === $flow, 'Checkpoint preserves authentication flow generation');
    $remaining = ['work-b', 'work-e'];
    foreach (array_diff(array_keys($catalog), $remaining) as $id) {
        operate(['erase', $id], 0, $elapsed);
    }
    operate(['compact-ledger'], 0, $elapsed);
    check($ledger->lookup($live)?->state === 'COMPLETED', 'Derived B and E media hold the ledger after base deletion');
    operate(['erase', 'work-b'], 0, $elapsed);
    operate(['compact-ledger'], -9, $elapsed, 'kill-ledger-reclaim');
    check($ledger->lookup($live) === null, 'Logical retirement committed before interrupted reclamation');
    check($ledger->authenticationFlow() === $flow, 'Authentication generation survives interrupted reclamation');
    $acquiredE = DeletionLedger::commit($catalog['work-e']['acquisition']['ledger']);
    check($ledger->scan($acquiredE)[$live]->state === 'COMPLETED', 'Unrelated E retains its fixed acquisition proof');
    $currentBytes = file_get_contents($compactWitness . '/latest');
    file_put_contents($compactWitness . '/latest', json_encode($preCompact->fields(), JSON_THROW_ON_ERROR));
    try {
        $ledger->latest();
        throw new LogicException('Old latest survived the independent generation floor');
    } catch (RuntimeException) {
        check(file_get_contents($compactWitness . '/minimum') === $currentBytes, 'Minimum live root remains independent');
    } finally {
        file_put_contents($compactWitness . '/latest', $currentBytes);
    }
    operate(['compact-ledger'], 0, $elapsed);
    check($ledger->resolve($operation) === null, 'No live record identifies the discarded operation');
    clearstatcache(true, $generationLock);
    check(!is_file($generationLock), 'Drained generation lock does not keep the registration UUID');
    operate(['erase', 'work-e'], 0, $elapsed);
    operate(['compact-ledger'], 0, $elapsed);
    check(!file_exists($compactObjects . '/' . $acquiredE->root), 'Unused E proof is reclaimed after media erasure');
    check($ledger->lookup($second)?->state === 'AUTHORIZED', 'Uncompleted withdrawal remains held');
    check(!file_exists($compactObjects . '/' . $acquiredB->root), 'Released acquisition root was physically reclaimed');
    foreach (glob($compactObjects . '/*') ?: [] as $file) {
        check(!str_contains(file_get_contents($file), $operation), 'No old ledger object retains retired operation');
    }
} finally {
    putenv('WITHDRAWAL_ADMISSION_ROOT=' . $root);
    putenv('WITHDRAWAL_ADMISSION_OBJECTS=' . dirname($root) . '/objects');
    putenv('WITHDRAWAL_ADMISSION_WITNESS=' . $witness);
}

$mainAdmissionKey = (string)getenv('WITHDRAWAL_ADMISSION_KEY');
[, $intentWitness] = provision($fixtureRoots, 'step5d-intent');
$intentObjects = (string)getenv('WITHDRAWAL_ADMISSION_OBJECTS');
$ledger = MemberAdmission::managementLedger($db);
$flow = $ledger->authenticationFlow();
try {
    // Expire a consumed intent by advancing only this connection's authoritative MySQL clock.
    $expiring = Text::uuid();
    $expiringOperation = Text::uuid();
    $missingProof = Text::uuid();
    $now = OperationContext::now($db);
    putenv('APP_ENV=gap011-isolated');
    try {
        $writer = new DeletionLedger(
            new IsolatedLedgerStorage($intentObjects, $intentWitness),
            'fixture',
            'withdrawals',
            1,
            [1 => (string)hex2bin((string)getenv('WITHDRAWAL_ADMISSION_KEY'))],
        );
        check($writer->publish(
            $writer->latest(),
            new DeletionRecord(Text::uuid(), $missingProof, 'PREPARED', null, $now),
        ), 'Write a PREPARED fixture without usable evidence');
        check($writer->prepare($writer->latest(), $expiring, $expiringOperation, $now - 5, $now + 60, $db), 'Prepare');
        check($writer->advance($writer->latest(), $expiring, $expiringOperation, 'pending', null, $db), 'Pending');
        $delayed = $writer->inspect($expiring);
    } finally {
        putenv('APP_ENV=dev004-isolated');
    }
    operate(['compact-ledger']);
    check($ledger->inspect($expiring)['pending'] !== null, 'Valid pending authorization is held');
    $db->execute('SET timestamp = ' . ($now + 120));
    try {
        $result = (new IsolatedBackupMedia($db))->compactLedger();
    } finally {
        $db->execute('SET timestamp = 0');
    }
    check($result['prepared'] > 0 && $ledger->lookup($expiring) === null, 'Expired consumed intent was retired');
    check($ledger->lookup($missingProof)?->state === 'PREPARED', 'Intent evidence missing, so PREPARED is held');
    check(
        !$writer->advance($delayed['commit'], $expiring, $expiringOperation, 'authorize', $delayed['pending'], $db),
        'A delayed request cannot authorize from a retired intent root',
    );
    check($ledger->authenticationFlow() === $flow, 'D01 compaction leaves the flow monotonic');
    $fresh = Text::uuid();
    $freshOperation = Text::uuid();
    $now = OperationContext::now($db);
    check($writer->prepare($writer->latest(), $fresh, $freshOperation, $now - 5, $now + 60, $db), 'Prepare new intent');
    check($writer->advance($writer->latest(), $fresh, $freshOperation, 'pending', null, $db), 'Fence new intent');
    $pending = $writer->inspect($fresh);
    check(
        $writer->advance($pending['commit'], $fresh, $freshOperation, 'authorize', $pending['pending'], $db),
        'Authorize new intent against compacted ledger',
    );
    check($ledger->authenticationFlow()['generation'] === $flow['generation'] + 1, 'New authorization advances flow');
} finally {
    putenv('WITHDRAWAL_ADMISSION_ROOT=' . $root);
    putenv('WITHDRAWAL_ADMISSION_OBJECTS=' . dirname($root) . '/objects');
    putenv('WITHDRAWAL_ADMISSION_WITNESS=' . $witness);
    putenv('WITHDRAWAL_ADMISSION_KEY=' . $mainAdmissionKey);
    putenv('MEMBER_LOGIN_SESSION_BASE=' . dirname($root));
}

$diagnosticCase = 'restore-apply-a';
$target = selectRestoreTarget($argv[3], 'a');
$apply = ['apply-restore', 'restored', 'staged'];
operate($apply, 1);
operate(['close-restore']);
$server = getenv('WITHDRAWAL_RESTORE_SERVER_UUID');
putenv('WITHDRAWAL_RESTORE_SERVER_UUID=00000000-0000-0000-0000-000000000000');
operate($apply, 1);
check(!isset(entries($root, $witness, $db)['restored']), 'Wrong server must not register an asset');
putenv('WITHDRAWAL_RESTORE_SERVER_UUID=' . $server);
$sourceUuid = $db->execute('SELECT @@server_uuid')->fetchColumn(0);
check($target->query('SELECT @@server_uuid')->fetchColumn() !== $sourceUuid, 'Separate MySQL server');
operate($apply, -9, 0, 'kill-apply');
$asset = entries($root, $witness, $db)['restored'];
check($asset['recoverability'] === 'unknown' && $asset['result'] === 'applying', 'Partial DB stays tracked');
check((int)$target->query('SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()')->fetchColumn() > 0, 'SIGKILL left real partial SQL on target');
check(file_get_contents($root . '/publication') === 'CLOSED', 'Interrupted import stays closed');
$latest = file_get_contents($witness . '/latest');
foreach ([null, 'tampered', $before] as $badLedger) {
    if ($badLedger === null) {
        unlink($witness . '/latest');
    } else {
        file_put_contents($witness . '/latest', $badLedger);
    }
    operate($apply, 1);
    check(entries($root, $witness, $db)['restored'] === $asset, 'Invalid ledger must not advance restore attempt');
    file_put_contents($witness . '/latest', $latest);
}
$replay = start($apply, 'pause-replay', 0);
try {
    check(fgets($replay[1][1]) === "replay\n", 'Restore reached real deletion readback');
    operate($apply, 1);
    operate(['rotate-key'], 1);
    operate(['compact-ledger'], 1);
    putenv('WITHDRAWAL_MAINTENANCE=isolated');
    finish(start(['--apply'], '', 0, 'purge_history_migrations'), 1);
} finally {
    proc_terminate($replay[0], 9);
    finish($replay, -9);
}
check(
    (int)$target->query('SELECT COUNT(*) FROM members WHERE id = 9101')->fetchColumn() === 1,
    'Killed replay rolled back the removal transaction',
);
check(
    (int)$target->query('SELECT COUNT(*) FROM withdrawal_deletion_receipts')->fetchColumn() === 0,
    'Killed replay left no committed receipt',
);
check(
    entries($root, $witness, $db)['restored']['result'] === 'sql-verified',
    'Interrupted replay must not be recorded as replayed',
);
operate($apply);
$asset = entries($root, $witness, $db)['restored'];
check($asset['result'] === 'replayed', 'Verified replay recorded');
check(
    (int)$target->query('SELECT COUNT(*) FROM admin_sessions')->fetchColumn() === 0,
    'Restored administrator sessions erased before reopening',
);
check(
    $asset['location'] === $server . '/dev004_sandbox/' . hash('sha256', (string)getenv('WITHDRAWAL_RESTORE_SOCKET')),
    'Verified target identity tracked',
);
$restoredShape = $target->query(
    "SELECT COUNT(DISTINCT TABLE_NAME), COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME NOT IN ('cake_migrations','cake_seeds')",
)->fetch(PDO::FETCH_NUM);
check(array_map('intval', $restoredShape) === [64, 591], 'Imported current application schema');
$restoredCover = $target->query("SELECT i.content_hash FROM material_images i JOIN materials m
    ON m.material_image_id=i.id WHERE m.code='restore-book'")->fetchColumn();
check($restoredCover === hash('sha256', $coverBytes, true), 'Material image and related row retained after restore');
check(
    $target->query("SELECT affiliate_url,affiliate_html FROM material_links WHERE provider='rakuten'")
        ->fetch(PDO::FETCH_NUM) === [$bookUrl, $bookHtml],
    'Restored shared catalog retains the original affiliate HTML and href',
);
check(
    (int)$target->query("SELECT COUNT(*) FROM publication_events e JOIN admins a ON a.id=e.admin_id
        JOIN certifications c ON c.id=e.target_id WHERE a.login_id='restore-control' AND c.code='restore-control'
        AND e.target_type='certifications' AND e.action='stop-certification' AND e.reason='restore fixture'")
        ->fetchColumn() === 1,
    'Publication event and original actor retained across restore',
);
check(file_get_contents($root . '/publication') === 'CLOSED', 'Verified import stays closed');
check(
    (int)$target->query('SELECT COUNT(*) FROM members WHERE id = 9101')->fetchColumn() === 0,
    'Authorized generation removed',
);
check(
    $target->query('SELECT incarnation_uuid FROM members WHERE id = 9102')->fetchColumn() === $control,
    'Prepared control remains unchanged',
);
$target->exec('SET @target=9101,@control=9102,@generation=' . $target->quote($live));
check(
    (int)$target->query(file_get_contents(__DIR__ . '/operations-verified.sql'))->fetchColumn() === 1,
    'Restored operations data removes only the withdrawn generation',
);
$minimized = $target->query("SELECT member_id, migrated_counts, HEX(snapshot_hash), expires_at
    FROM history_migrations WHERE migration_uuid = 'fcaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa'")->fetch(PDO::FETCH_NUM);
check(
    $minimized === [null, '{}', str_repeat('0', 64), str_replace(['T', 'Z'], [' ', '.000000'], $expiry)],
    'TB26 minimized with original Guest expiry',
);
check(
    (int)$db->execute('SELECT COUNT(*) FROM members WHERE id = 9101')->fetchColumn(0) === 1,
    'Source server unchanged',
);
$ledger = MemberAdmission::managementLedger($db);
check(
    $ledger->lookup($live)?->state === 'COMPLETED' && $ledger->lookup($second)?->state === 'COMPLETED'
    && $ledger->lookup($control)?->state === 'PREPARED'
    && (int)$target->query('SELECT COUNT(*) FROM withdrawal_deletion_receipts')->fetchColumn() === 0,
    'A completed both re-deletions, cleaned TB47 and preserved PREPARED',
);
$verifyDependencies($target);
$latest = file_get_contents($witness . '/latest');
$inspection = json_decode(finish(start(['inspect-restore', 'restored'], '', 0), 0), true, flags: JSON_THROW_ON_ERROR);
check(
    is_array($inspection) && $inspection['status'] === 'review-required' && $inspection['openAuthorized'] === false
    && $inspection['asset'] === 'restored' && $inspection['target'] === $asset['location']
    && $inspection['ledger'] === json_decode((string)$latest, true, flags: JSON_THROW_ON_ERROR)
    && preg_match('/\A[0-9a-f]{64}\z/', $inspection['databaseDigest']) === 1,
    'Read-only restore inspection identifies the fenced target without authorizing OPEN',
);
check(file_get_contents($root . '/publication') === 'CLOSED', 'Inspection leaves the gate closed');
$target->exec("UPDATE certifications SET name = 'Synthetic changed value' WHERE code = 'restore-control'");
$changed = json_decode(finish(start(['inspect-restore', 'restored'], '', 0), 0), true, flags: JSON_THROW_ON_ERROR);
check($changed['databaseDigest'] !== $inspection['databaseDigest'], 'Target data changes alter the snapshot fingerprint');
$target->exec("UPDATE certifications SET name = 'Synthetic shared certification' WHERE code = 'restore-control'");
$restored = json_decode(finish(start(['inspect-restore', 'restored'], '', 0), 0), true, flags: JSON_THROW_ON_ERROR);
check($restored['databaseDigest'] === $inspection['databaseDigest'], 'The same target contents give the same fingerprint');
putenv('WITHDRAWAL_RESTORE_SERVER_UUID=00000000-0000-0000-0000-000000000000');
operate(['inspect-restore', 'restored'], 1);
putenv('WITHDRAWAL_RESTORE_SERVER_UUID=' . $server);
operate(['apply-restore', 'duplicate', 'staged'], 1);
operate(['rotate-key'], 1);

foreach (['b', 'c', 'd', 'e'] as $phase) {
    $diagnosticCase = 'restore-apply-' . $phase;
    $target = selectRestoreTarget($argv[3], $phase);
    $id = 'restored-' . $phase;
    operate(['apply-restore', $id, 'work-' . $phase]);
    $result = entries($root, $witness, $db)[$id]['result'];
    check($result === 'replayed', 'Normal restore media is accepted at phase ' . $phase);
    $remaining = $target->prepare('SELECT COUNT(*) FROM members WHERE incarnation_uuid IN (?,?)');
    $remaining->execute([$live, $second]);
    check((int)$remaining->fetchColumn() === 0, 'Both effective generations absent at phase ' . $phase);
    if ($phase === 'e') {
        check(
            $target->query('SELECT incarnation_uuid FROM members WHERE id = 9101')->fetchColumn() === $replacement,
            'Replacement with the same numeric ID is preserved',
        );
    }
    check(
        $target->query('SELECT incarnation_uuid FROM members WHERE id = 9102')->fetchColumn() === $control,
        'PREPARED control held at phase ' . $phase,
    );
    $receiptCount = 0;
    check(
        (int)$target->query('SELECT COUNT(*) FROM withdrawal_deletion_receipts')->fetchColumn() === $receiptCount,
        'Old TB47 physical state at phase ' . $phase,
    );
    check(
        (int)$target->query('SELECT COUNT(*) FROM operation_receipts WHERE member_id = 9101')->fetchColumn() === 0,
        'TB23 removed at phase ' . $phase,
    );
    check($target->query("SELECT name FROM certifications WHERE code = 'restore-control'")->fetchColumn()
        === 'Synthetic shared certification', 'Shared data held at phase ' . $phase);
    check(file_get_contents($witness . '/latest') === $latest, 'Latest ledger unchanged at phase ' . $phase);
    check(file_get_contents($root . '/publication') === 'CLOSED', 'CLOSED held at phase ' . $phase);
}
$diagnosticCase = 'restore-open';
$id = 'restored-e';
$epochPath = $witness . '/restore-auth-epoch';
$inspect = static fn(): array => json_decode(
    finish(start(['inspect-restore', $id], '', 0), 0),
    true,
    flags: JSON_THROW_ON_ERROR,
);
$approve = static fn(array $review): array => [
    'open-restore', $id, '--approve', $review['approval'], '--fence', (string)$review['fence'],
];
operate(['inspect-restore', $id], -9, 0, 'kill-inspection');
check(file_get_contents($witness . '/latest') === $latest, 'Killed inspection never commits OPEN');
$review = $inspect();
operate(['open-restore', $id], 1);
check(file_get_contents($witness . '/latest') === $latest, 'Inspection and missing approval never commit OPEN');
$target->exec("UPDATE certifications SET name = 'Changed after approval' WHERE code = 'restore-control'");
operate($approve($review), 1);
$target->exec("UPDATE certifications SET name = 'Synthetic shared certification' WHERE code = 'restore-control'");
operate($approve($review), 1);
$review = $inspect();
$epoch = file_get_contents($epochPath);
check(is_string($epoch), 'Read current epoch');
file_put_contents($epochPath, substr($epoch, 0, 33) . str_repeat('f', 32));
operate($approve($review), 1);
file_put_contents($epochPath, $epoch);
$review = $inspect();
$prior = $inspect();
operate($approve($review), 1);
file_put_contents($witness . '/latest', $before);
try {
    operate($approve($prior), 1);
    check(file_get_contents($witness . '/latest') === $before, 'Old ledger cannot commit a reviewed OPEN');
} finally {
    file_put_contents($witness . '/latest', $latest);
}
$review = $inspect();
$server = getenv('WITHDRAWAL_RESTORE_SERVER_UUID');
putenv('WITHDRAWAL_RESTORE_SERVER_UUID=00000000-0000-0000-0000-000000000000');
operate($approve($review), 1);
putenv('WITHDRAWAL_RESTORE_SERVER_UUID=' . $server);
$review = $inspect();
$originalReceiptKeys = file_get_contents($root . '/receipt-keys');
$sourceSocket = (string)getenv('DEV004_MYSQL_SOCKET');
$restoreSocket = (string)getenv('WITHDRAWAL_RESTORE_SOCKET');
$reader = new Connection([
    'driver' => Mysql::class,
    'database' => 'dev004_sandbox',
    'unix_socket' => $restoreSocket,
    'username' => 'restore_sandbox',
    'password' => (string)getenv('WITHDRAWAL_RESTORE_PASSWORD'),
    'timezone' => 'UTC',
]);
$attempt = static function (Connection $candidate): bool {
    $entered = false;
    try {
        MemberAdmission::drainBoundary($candidate, static function () use (&$entered): void {
            $entered = true;
        });
    } catch (Throwable) {
        return false;
    }

    return $entered;
};
$configureWorker = static function (array $review) use ($restoreSocket): void {
    putenv('DEV004_MYSQL_SOCKET=' . $restoreSocket);
    putenv('WITHDRAWAL_RESTORE_APPROVAL=' . $review['approval']);
    putenv('WITHDRAWAL_RECEIPT_BOUNDARY=' . $review['epochDigest']);
};
$configureSource = static function () use ($sourceSocket): void {
    putenv('DEV004_MYSQL_SOCKET=' . $sourceSocket);
    putenv('WITHDRAWAL_RESTORE_APPROVAL');
    putenv('WITHDRAWAL_RECEIPT_BOUNDARY=' . str_repeat('a', 32));
};
$configureWorker($review);
check(!$attempt($reader), 'Background worker cannot use inspected state before CAS');
$configureSource();
operate($approve($review), -9, 0, 'kill-before-completion');
check(file_get_contents($witness . '/latest') === $latest, 'SIGKILL before witness CAS leaves CLOSED');
$review = $inspect();
operate($approve($review), -9, 0, 'kill-completion');
check(file_get_contents($witness . '/latest') !== $latest, 'OPEN CAS survived loss of command response');
operate($approve($review));
check(file_get_contents($root . '/receipt-keys') === $originalReceiptKeys, 'OPEN preserves the old backup key ring');
operate(['inspect-restore', $id], 1);
operate(['apply-restore', $id, 'work-e'], 1);
check(!$attempt($db), 'Old source configuration remains closed');
$configureWorker($review);
try {
    check($attempt($reader), 'Approved application connection accepted');
    putenv('DEV004_MYSQL_SOCKET=' . $sourceSocket);
    check(!$attempt($db), 'Approved token cannot select the previous MySQL');
    $configureWorker($review);
    $split = new Connection(['driver' => Mysql::class, 'read' => ['unix_socket' => $sourceSocket]] + $reader->config());
    check(!$attempt($split), 'An old read endpoint cannot accompany the approved writer');
    putenv('WITHDRAWAL_RECEIPT_BOUNDARY=' . str_repeat('a', 32));
    check(!$attempt($reader), 'Stale worker boundary rejected');
    $configureWorker($review);
    $openBytes = file_get_contents($witness . '/latest');
    check(is_string($openBytes), 'Read committed OPEN witness');
    foreach (['restore-closed', 'restore-auth-epoch', 'latest'] as $file) {
        $path = $witness . '/' . $file;
        $bytes = file_get_contents($path);
        check(is_string($bytes) && unlink($path), 'Remove isolated witness fixture');
        try {
            check(!$attempt($reader), 'Missing restore evidence blocks new requests');
        } finally {
            file_put_contents($path, $bytes);
        }
    }
    file_put_contents($witness . '/latest', $latest);
    try {
        check(!$attempt($reader), 'Old signed ledger cannot publish OPEN');
    } finally {
        file_put_contents($witness . '/latest', $openBytes);
    }
    $lock = fopen($witness . '/lock', 'rb');
    check(is_resource($lock) && flock($lock, LOCK_EX), 'Suspend independent witness on OPEN');
    try {
        check(!$attempt($reader), 'An earlier OPEN permit is not cached on timeout');
    } finally {
        fclose($lock);
    }
    check($attempt($reader), 'Restored witness permits the verified target again');
    check(MemberAdmission::run($reader, static fn() => count(MemberAdmission::current()?->withdrawalRecords() ?? []))
        > 0, 'Normal member admission inherits the latest ledger on the restored MySQL');
    $rejected = false;
    try {
        MemberAdmission::run($reader, static fn() => MemberAdmission::current()?->authorize($live, $reader));
    } catch (MemberAuthException $error) {
        $rejected = $error->getCode() === 403;
    }
    check($rejected, 'A withdrawn generation is still barred after OPEN');
    check(GuestStore::boundActor($oldGuest) === null, 'The old Guest cookie does not bind an actor after OPEN');
    check(MemberSessions::browserContext(null) !== $oldBrowserContext, 'Old OAuth and consent use a stale browser context');
    $rejected = false;
    try {
        (new OperationContext($reader))->authorize(
            $oldOperation['operation_context'],
            $oldOperation['operation_id'],
            $contextActor,
            'start',
            $contextTarget,
        );
    } catch (ForbiddenException) {
        $rejected = true;
    }
    check($rejected, 'Old operation context is rejected after OPEN for the same registration generation');
    check(
        !(new OperationContext($reader))->matchesWithdrawal($oldWithdrawal, $oldWithdrawalClaims),
        'The same reauthentication proof claims no longer validate after OPEN',
    );
    // Even a reintroduced, unexpired row from the old dump cannot authenticate in the new epoch.
    $reader->execute(
        'INSERT INTO admin_sessions (admin_id,token_hash,authenticated_at,last_accessed_at,expires_at,created,modified)
        VALUES (1,UNHEX(?),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 8 HOUR,
        UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
        [$oldAdminHash],
    );
    $restoredAdmin = new AdminAuth($reader);
    try {
        $restoredAdmin->screen($oldAdminToken);
        throw new RuntimeException('Old administrator session crossed restore boundary');
    } catch (AdminDenied $error) {
        check($error->getCode() === 401, 'Old administrator session rejected after OPEN');
    }
    $freshAdmin = $restoredAdmin->login('restore-control', $adminPassword);
    check($restoredAdmin->screen($freshAdmin)['role'] === 'OWNER', 'New administrator login after OPEN');
    $newControlCookie = $signIn($reader, $controlProfile);
    check(is_string($newControlCookie), 'A new control member session can be issued after OPEN');
    $replacementProfile = $target->query('SELECT google_sub, email FROM members WHERE id = 9101')->fetch(PDO::FETCH_NUM);
    check(is_array($replacementProfile), 'Same numeric ID has the restored replacement member');
    $newReplacementCookie = $signIn($reader, ['subject' => $replacementProfile[0], 'email' => $replacementProfile[1]]);
    check(is_string($newReplacementCookie), 'The replacement member can sign in after OPEN');
    $reader->execute(
        'INSERT INTO member_sessions
        (member_id,token_hash,authenticated_at,last_accessed_at,expires_at,created,modified)
        VALUES (9102,UNHEX(?),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 30 DAY,
            UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
        [$oldControlHash],
    );
    $targetUrl = 'mysql://restore_sandbox:' . getenv('WITHDRAWAL_RESTORE_PASSWORD')
        . '@localhost/dev004_sandbox?unix_socket=' . $restoreSocket . '&timezone=UTC';
    $sourceUrl = (string)getenv('DATABASE_URL');
    putenv('DATABASE_URL=' . $targetUrl);
    try {
        finish(start([], '', 0, 'version'), 0);
        require __DIR__ . '/restore-open-http.php';
        $previousWitness = file_get_contents($witness . '/latest');
        checkRestoredHttp(
            $oldControlCookie,
            $newControlCookie,
            $newReplacementCookie,
            $oldGuest,
            $oldBrowserContext,
            $oldOperation,
            $controlProfile,
            [$oldWithdrawalId, $oldWithdrawal],
            $oldMigration + ['snapshot_id' => $oldSnapshot],
        );
        check(file_get_contents($witness . '/latest') === $previousWitness, 'Stale HTTP requests did not change the ledger');
        check(
            (int)$reader->execute("SELECT COUNT(*) FROM learning_sessions WHERE member_id = 9102
                AND mode = 'SINGLE_QUESTION'")->fetchColumn(0) === 1,
            'Learning operation persisted on the approved restore target',
        );
        $diagnosticCase = 'step5d-live-retention';
        $expired = Text::uuid();
        $reader->execute(
            "INSERT INTO history_migrations
            (migration_uuid,source_snapshot_uuid,member_id,snapshot_hash,source_guest_hash,
             migrated_counts,completed_at,expires_at,created)
            VALUES (?, ?, NULL, UNHEX(REPEAT('00',32)), UNHEX(REPEAT('98',32)), JSON_OBJECT(),
             UTC_TIMESTAMP(6) - INTERVAL 2 DAY, UTC_TIMESTAMP(6) - INTERVAL 1 DAY, UTC_TIMESTAMP(6))",
            [$expired, Text::uuid()],
        );
        finish(start(['--apply'], '', 0, 'purge_history_migrations'), 0);
        check(
            $reader->execute('SELECT 1 FROM history_migrations WHERE migration_uuid = ?', [$expired])->fetchColumn(0)
                === false,
            'TB26 maintenance removes eligible rows again after OPEN',
        );
        operate(['rotate-key']);
        check(!$attempt($reader), 'Worker on old key generation is rejected after live rotation');
        putenv('WITHDRAWAL_RECEIPT_GENERATION=2');
        check($attempt($reader), 'Worker on current key generation keeps the same approved endpoint');
        $ring = (new IsolatedReceiptKeys($root, $witness))->read();
        MemberAdmission::run($reader, static function () use ($reader, $ring, $review): void {
            $reader->begin();
            try {
                $now = OperationContext::now($reader);
                $record = new DeletionRecord(Text::uuid(), Text::uuid(), 'AUTHORIZED', $now, $now);
                WithdrawalDeletionReceipts::isolated($reader)->insert($reader, $record);
                reject(
                    static fn() => WithdrawalDeletionReceipts::requiredGenerations($reader, $ring),
                    'New signature unexpectedly verifies against the original boundary',
                );
                $ring['boundary'] = $review['epochDigest'];
                check(
                    WithdrawalDeletionReceipts::requiredGenerations($reader, $ring) === [2],
                    'New TB47 fixture signature uses the current epoch and key',
                );
            } finally {
                $reader->rollback(true);
            }
        });
        operate(['discard-previous-key'], 1);
        operate(['rotate-key'], 1);
        operate(['acquire', 'after-open']);
        $catalog = json_decode(file_get_contents($root . '/restore/catalog'), true, flags: JSON_THROW_ON_ERROR);
        check(
            str_contains($catalog['after-open']['boundary'], ':' . $review['epochDigest'] . ':')
            && $catalog['media-c']['keyGenerations'] === [1]
            && $catalog['media-c']['boundary'] !== $catalog['after-open']['boundary'],
            'New acquisition uses OPEN epoch while old C media retains its original key and boundary',
        );
        operate(['stage-restore', 'old-key-recheck', 'media-c', '--boundary', $catalog['media-c']['boundary']]);
        $catalog = json_decode(file_get_contents($root . '/restore/catalog'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($catalog as $assetId => $asset) {
            if ($asset['kind'] !== 'restore-database') {
                operate(['erase', $assetId], 0, $elapsed);
            }
        }
        operate(['compact-ledger'], 0, $elapsed);
        $managed = MemberAdmission::managementLedger($reader);
        check($managed->lookup($live)?->state === 'COMPLETED', 'Tracked uncertain restore DB holds completed withdrawal');
        check($managed->lookup($second)?->state === 'COMPLETED', 'Uncertain restore DB holds both completions');
    } finally {
        putenv('DATABASE_URL=' . $sourceUrl);
    }
} finally {
    $configureSource();
}

[$root, $witness] = provision($fixtureRoots, 'step5d-second-restore');
mkdir(dirname($root) . '/member-login', 0700);
putenv('MEMBER_LOGIN_SESSION_BASE=' . dirname($root));
$epochProofWitness = $witness . '/proofs';
$epochProofDirectory = dirname($root) . '/proofs';
mkdir($epochProofWitness, 0700);
mkdir($epochProofDirectory, 0700);
touch($epochProofWitness . '/lock');
file_put_contents($epochProofDirectory . '/records', $emptyProofs);
file_put_contents($epochProofWitness . '/latest', hash('sha256', $emptyProofs));
putenv('WITHDRAWAL_TEST_STATE=' . $epochProofDirectory);
putenv('WITHDRAWAL_TEST_WITNESS=' . $epochProofWitness);
operate(['acquire', 'first']);
$boundary = entries($root, $witness, $db)['first']['boundary'];
operate(['stage-restore', 'first-work', 'first', '--boundary', $boundary]);
$firstTarget = selectRestoreTarget($argv[3], 'step5d-first');
$firstSocket = (string)getenv('WITHDRAWAL_RESTORE_SOCKET');
operate(['close-restore']);
operate(['apply-restore', 'first-db', 'first-work']);
$firstReview = json_decode(finish(start(['inspect-restore', 'first-db'], '', 0), 0), true, flags: JSON_THROW_ON_ERROR);
operate(['open-restore', 'first-db', '--approve', $firstReview['approval'], '--fence', (string)$firstReview['fence']]);
$firstConnection = new Connection(array_replace($reader->config(), ['unix_socket' => $firstSocket]));
$useFirst = static function () use ($firstReview, $firstSocket): void {
    putenv('DEV004_MYSQL_SOCKET=' . $firstSocket);
    putenv('DATABASE_URL=mysql://restore_sandbox:' . getenv('WITHDRAWAL_RESTORE_PASSWORD')
        . '@localhost/dev004_sandbox?unix_socket=' . $firstSocket . '&timezone=UTC');
    putenv('WITHDRAWAL_RESTORE_APPROVAL=' . $firstReview['approval']);
    putenv('WITHDRAWAL_RECEIPT_BOUNDARY=' . $firstReview['epochDigest']);
};
$useFirst();
try {
    check($attempt($firstConnection), 'First isolated OPEN admitted the approved connection');
    operate(['rotate-key']);
    putenv('WITHDRAWAL_RECEIPT_GENERATION=2');
    operate(['acquire', 'second']);
    $catalog = json_decode(file_get_contents($root . '/restore/catalog'), true, flags: JSON_THROW_ON_ERROR);
    check(
        str_contains($catalog['second']['boundary'], ':' . $firstReview['epochDigest'] . ':'),
        'Second acquisition used the first restore epoch',
    );
    operate(['stage-restore', 'second-work', 'second', '--boundary', $catalog['second']['boundary']]);
    operate(['compact-ledger']);
    check($attempt($firstConnection), 'Compaction preserves the live approved endpoint');
    $secondTarget = selectRestoreTarget($argv[3], 'step5d-second', true);
    $secondSocket = (string)getenv('WITHDRAWAL_RESTORE_SOCKET');
    $secondConnection = new Connection(array_replace($reader->config(), ['unix_socket' => $secondSocket]));
    operate(['close-restore']);
    check(!$attempt($firstConnection), 'Second closure invalidates the first approval before import');
    operate(['apply-restore', 'second-db', 'second-work']);
    $secondReview = json_decode(finish(start(['inspect-restore', 'second-db'], '', 0), 0), true, flags: JSON_THROW_ON_ERROR);
    operate(['open-restore', 'second-db', '--approve', $secondReview['approval'], '--fence', (string)$secondReview['fence']]);
    check(
        $secondReview['session'] !== $firstReview['session'] && $secondReview['epochDigest'] !== $firstReview['epochDigest']
        && $secondReview['fence'] > $firstReview['fence'],
        'Second OPEN independently binds the new target, epoch and fence',
    );
    check(!$attempt($firstConnection), 'First approval cannot re-open the retired endpoint');
    putenv('DEV004_MYSQL_SOCKET=' . $secondSocket);
    putenv('WITHDRAWAL_RESTORE_APPROVAL=' . $secondReview['approval']);
    putenv('WITHDRAWAL_RECEIPT_BOUNDARY=' . $secondReview['epochDigest']);
    check($attempt($secondConnection), 'Second OPEN admits only the new approved target');
    check(
        $firstTarget->query('SELECT COUNT(*) FROM members')->fetchColumn()
        === $secondTarget->query('SELECT COUNT(*) FROM members')->fetchColumn(),
        'Control rows survive both real restores',
    );
} finally {
    putenv('DATABASE_URL=' . $sourceUrl);
    $configureSource();
}

[$root, $witness] = provision($fixtureRoots, 'restore-pending');
operate(['acquire', 'base']);
$boundary = entries($root, $witness, $db)['base']['boundary'];
operate(['stage-restore', 'staged', 'base', '--boundary', $boundary]);
putenv('APP_ENV=gap011-isolated');
try {
    $ledger = new DeletionLedger(
        new IsolatedLedgerStorage((string)getenv('WITHDRAWAL_ADMISSION_OBJECTS'), $witness),
        'fixture',
        'withdrawals',
        1,
        [1 => (string)hex2bin((string)getenv('WITHDRAWAL_ADMISSION_KEY'))],
    );
    $now = time();
    check(
        $ledger->prepare($ledger->latest(), $second, $secondOperation, $now - 5, $now + 60, $db),
        'Prepare unresolved authorization',
    );
    check(
        $ledger->advance($ledger->latest(), $second, $secondOperation, 'pending', null, $db),
        'Leave authorization pending',
    );
} finally {
    putenv('APP_ENV=dev004-isolated');
}
$pendingLatest = file_get_contents($witness . '/latest');
operate(['close-restore']);
operate($apply, 1);
check(!isset(entries($root, $witness, $db)['restored']), 'Unresolved pending prevented DB registration');
check(file_get_contents($witness . '/latest') === $pendingLatest, 'Restore must not change pending witness');
check(file_get_contents($root . '/publication') === 'CLOSED', 'Pending refusal preserved CLOSED');

[$root, $witness] = provision($fixtureRoots, 'restore-legacy-b');
mkdir(dirname($root) . '/member-login', 0700);
touch($root . '/auth-flow.lock');
putenv('MEMBER_LOGIN_SESSION_BASE=' . dirname($root));
putenv('APP_ENV=gap011-isolated');
try {
    $ledger = new DeletionLedger(
        new IsolatedLedgerStorage((string)getenv('WITHDRAWAL_ADMISSION_OBJECTS'), $witness),
        'fixture',
        'withdrawals',
        1,
        [1 => (string)hex2bin((string)getenv('WITHDRAWAL_ADMISSION_KEY'))],
    );
    $now = time();
    check($ledger->prepare($ledger->latest(), $second, $secondOperation, $now - 5, $now + 60, $db), 'Prepare legacy B');
    check($ledger->advance($ledger->latest(), $second, $secondOperation, 'pending', null, $db), 'Begin legacy B');
    $pending = $ledger->inspect($second);
    check(
        $ledger->advance($pending['commit'], $second, $secondOperation, 'authorize', $pending['pending'], $db),
        'Authorize legacy B target',
    );
} finally {
    putenv('APP_ENV=dev004-isolated');
}
operate(['acquire', 'legacy-b']);
$boundary = entries($root, $witness, $db)['legacy-b']['boundary'];
operate(['stage-restore', 'legacy-work', 'legacy-b', '--boundary', $boundary]);
$catalogPath = $root . '/restore/catalog';
$catalog = json_decode(file_get_contents($catalogPath), true, flags: JSON_THROW_ON_ERROR);
unset($catalog['legacy-b']['acquisition']['tb26'], $catalog['legacy-work']['acquisition']['tb26']);
$catalogBytes = json_encode($catalog, JSON_THROW_ON_ERROR);
file_put_contents($catalogPath, $catalogBytes);
file_put_contents($witness . '/backup-catalog.sha256', hash('sha256', $catalogBytes));
$legacyTarget = selectRestoreTarget($argv[3], 'legacy-b');
$legacySocket = (string)getenv('WITHDRAWAL_RESTORE_SOCKET');
operate(['close-restore']);
operate(['apply-restore', 'legacy-db', 'legacy-work']);
check(
    (int)$legacyTarget->query('SELECT COUNT(*) FROM members WHERE id = 9103')->fetchColumn() === 0
    && (int)$legacyTarget->query('SELECT COUNT(*) FROM withdrawal_deletion_receipts')->fetchColumn() === 0
    && MemberAdmission::managementLedger($db)->lookup($second)?->state === 'AUTHORIZED',
    'Legacy B without acquired TB26 proof preserves AUTHORIZED after the member disappears',
);
$legacyReview = json_decode(finish(start(['inspect-restore', 'legacy-db'], '', 0), 0), true, flags: JSON_THROW_ON_ERROR);
operate(['open-restore', 'legacy-db', '--approve', $legacyReview['approval'], '--fence', (string)$legacyReview['fence']]);
$configureWorker($legacyReview);
putenv('DEV004_MYSQL_SOCKET=' . $legacySocket);
putenv('DATABASE_URL=mysql://restore_sandbox:' . getenv('WITHDRAWAL_RESTORE_PASSWORD')
    . '@localhost/dev004_sandbox?unix_socket=' . $legacySocket . '&timezone=UTC');
$legacyConnection = new Connection(array_replace($reader->config(), ['unix_socket' => $legacySocket]));
try {
    finish(start(['--apply'], '', 0, 'purge_history_migrations'), 1);
    $registrationBlocked = false;
    try {
        MemberAdmission::run($legacyConnection, static fn() => MemberAdmission::oauthFinalization(
            static fn() => (new MemberSessions($legacyConnection))->signIn(
                ['subject' => 'synthetic-blocked-member', 'email' => 'blocked@example.invalid'],
                oauth: [
                    'generation' => null, 'browserGeneration' => null, 'flow' => MemberAdmission::oauthFlowGeneration(),
                ],
            ),
        ));
    } catch (MemberAuthException $error) {
        $registrationBlocked = $error->status === MemberAuthStatus::StorageUnavailable;
    }
    check(
        $registrationBlocked
        && (int)$legacyTarget->query("SELECT COUNT(*) FROM members WHERE google_sub = 'synthetic-blocked-member'")
            ->fetchColumn() === 0,
        'Outstanding AUTHORIZED blocks registration after OPEN',
    );
} finally {
    putenv('DATABASE_URL=' . $sourceUrl);
    $configureSource();
}

echo "STEP5-B A/B completed; normal C/D/E accepted with TB47 cleanup and restore authentication invalidation\n";
echo "STEP5-A isolated MySQL backup media, receipt keys and STEP5-B restore staging PASS\n";
echo "STEP5-C isolated drain, explicit OPEN CAS and target selection checks PASS\n";
echo "STEP5-D isolated retention, compaction and repeated OPEN checks PASS\n";
