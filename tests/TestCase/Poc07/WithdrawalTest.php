<?php
declare(strict_types=1);

namespace App\Test\TestCase\Poc07;

use App\Poc02\SessionKind;
use App\Poc02\Sessions;
use App\Poc02\SessionStore;
use App\Poc03\Rejected as TransferRejected;
use App\Poc03\Sandbox;
use App\Poc03\Transfer;
use App\Poc07\DeletionLedger;
use App\Poc07\ExternalMemberState;
use App\Poc07\PublicationGate;
use App\Poc07\Reauthentication;
use App\Poc07\Withdrawal;
use App\PocIntegration\HistoryMigration;
use Cake\Http\Exception\InvalidCsrfTokenException;
use Cake\Http\Middleware\CsrfProtectionMiddleware;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Closure;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Throwable;

#[Group('poc07-mysql')]
final class WithdrawalTest extends TestCase
{
    private string $directory;
    private string $database;
    private string $container;
    private string $socket;
    private PDO $db;
    private DeletionLedger $ledger;
    private PublicationGate $gate;
    private Reauthentication $identity;

    protected function setUp(): void
    {
        $root = getenv('POC07_TEST_ROOT');
        $container = getenv('POC07_TEST_CONTAINER');
        $socket = getenv('POC07_TEST_SOCKET');
        if ($root === false || $container === false || $socket === false) {
            self::markTestSkipped('Use tests/Support/Poc07/run-mysql.sh for isolated MySQL');
        }
        self::assertMatchesRegularExpression('~\A/tmp/dev002-poc07\.[A-Za-z0-9]+\z~', $root);
        self::assertMatchesRegularExpression('~\A[a-f0-9]{64}\z~', $container);
        self::assertSame($root . '/socket/mysql.sock', $socket);
        $this->container = $container;
        $this->socket = $socket;
        $inspection = json_decode($this->runCommand(['docker', 'inspect', $container]), true, 32, JSON_THROW_ON_ERROR)[0];
        self::assertSame('none', $inspection['HostConfig']['NetworkMode']);
        self::assertArrayHasKey('/var/lib/mysql', $inspection['HostConfig']['Tmpfs']);
        self::assertContains(
            [$root . '/socket', '/poc07'],
            array_map(fn(array $mount) => [$mount['Source'], $mount['Destination']], $inspection['Mounts']),
        );
        $server = $this->connect();
        self::assertSame([1, 0, '/poc07/mysql.sock'], $server->query(
            'SELECT @@skip_networking, @@port, @@socket',
        )->fetch(PDO::FETCH_NUM));
        $this->database = 'poc07_' . bin2hex(random_bytes(8));
        $this->directory = $root . '/' . $this->database;
        mkdir($this->directory, 0700);
        $server->exec('CREATE DATABASE ' . $this->database);
        $this->db = $this->connect($this->database);
        $this->db->exec(file_get_contents(__DIR__ . '/../../Support/Poc07/schema.sql'));
        $this->ledger = DeletionLedger::initialize($this->directory . '/ledger', random_bytes(32));
        $this->gate = new PublicationGate($this->directory . '/gate');
        $this->identity = $this->proof('dummy-sub');
        $this->service()->reconcileRestore();
    }

    public function testSessionHistoryMigrationAndCleanupRecovery(): void
    {
        $this->db->exec(file_get_contents(__DIR__ . '/../../Support/Poc03/schema.sql'));
        $now = time();
        $clock = static function () use (&$now): int {
            return $now;
        };
        $guests = new Sessions(new SessionStore($this->directory, SessionKind::Guest), SessionKind::Guest, $clock);
        $memberStore = new SessionStore($this->directory, SessionKind::Member);
        $adminStore = new SessionStore($this->directory, SessionKind::Admin);
        $memberStore->provisionAccounts();
        $adminStore->provisionAccounts();
        $members = new Sessions($memberStore, SessionKind::Member);
        $admins = new Sessions($adminStore, SessionKind::Admin);
        $guest = $guests->handle(null, 'create')['cookie']->getValue();
        $records = Sandbox::records();
        $failAt = 'before-commit';
        $guestPath = $this->directory . '/guest/' . hash('sha256', $guest) . '.json';
        $fault = static function (string $stage) use (&$failAt, $guestPath): void {
            if ($stage !== $failAt) {
                return;
            }
            if ($stage === 'cleanup') {
                // Force the store's atomic rename to fail, while preserving the original state for retry.
                rename($guestPath, $guestPath . '.backup');
                mkdir($guestPath, 0700);

                return;
            }

            throw new RuntimeException($stage);
        };
        $transfer = new Transfer($this->db, $clock, $fault);
        $service = new HistoryMigration($guests, $members, $transfer);
        self::assertSame(['revision' => 1], $service->saveGuest($guest, 0, $records));
        $member = $members->handle(null, 'login', ['subject' => 'sample-a'])['cookie']->getValue();
        $other = $members->handle(null, 'login', ['subject' => 'sample-b'])['cookie']->getValue();
        $admin = $admins->handle(null, 'login', ['subject' => 'sample-a'])['cookie']->getValue();

        $snapshot = $service->preview($guest, $member);
        self::assertSame(['session' => 1, 'answer' => 1, 'bookmark' => 1, 'test' => 2, 'setting' => 1], $snapshot['counts']);
        $otherSnapshot = $service->preview($guest, $other);
        $attempt = fn(bool $consent = true) => $service->migrate($guest, $member, $snapshot['id'], $snapshot['digest'], $consent);
        $reject = static function (string $reason, callable $work): void {
            try {
                $work();
                self::fail('Expected transfer rejection');
            } catch (TransferRejected $error) {
                self::assertSame($reason, $error->getMessage());
            }
        };
        $reject('authentication-required', fn() => $service->preview($guest, $admin));
        $reject('consent-required', fn() => $attempt(false));
        self::reject($attempt, 'before-commit');
        self::assertSame([], $transfer->memberRecords('sample-a'));
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM poc03_transfers WHERE completed_at IS NOT NULL')->fetchColumn());

        $failAt = 'cleanup';
        try {
            self::reject($attempt, 'Session commit failed');
        } finally {
            if (is_dir($guestPath)) {
                rmdir($guestPath);
                rename($guestPath . '.backup', $guestPath);
            }
        }
        self::assertCount(6, $transfer->memberRecords('sample-a'));
        self::assertSame(1, $this->db->query('SELECT COUNT(*) FROM poc03_transfers WHERE completed_at IS NOT NULL')->fetchColumn());
        self::assertSame('[]', $this->db->query('SELECT MAX(records) FROM poc03_guests')->fetchColumn());
        $failAt = null;
        $added = 'answer:00000000-0000-4000-8000-000000000099';
        $records[$added] = $records['answer:00000000-0000-4000-8000-000000000002'];
        self::assertSame(['revision' => 2], $service->saveGuest($guest, 1, $records));
        self::assertSame(6, $attempt()['inserted']);
        self::assertSame(6, $attempt()['inserted']);
        self::assertSame(['answer' => 1, 'session' => 1], $service->preview($guest, $member)['counts']);
        $reject('guest-already-bound', fn() => $service->migrate(
            $guest,
            $other,
            $otherSnapshot['id'],
            $otherSnapshot['digest'],
            true,
        ));
        self::assertSame([], $transfer->memberRecords('sample-b'));

        $next = $service->preview($guest, $member);
        self::assertSame(1, $service->migrate($guest, $member, $next['id'], $next['digest'], true)['inserted']);
        self::assertArrayHasKey($added, $transfer->memberRecords('sample-a'));
        $reject('empty-snapshot', fn() => $service->preview($guest, $member));
        self::assertSame(['revision' => 5], $service->saveGuest($guest, 4, Sandbox::records()));
        self::assertSame(6, $attempt()['inserted']);
        $stale = $service->preview($guest, $member);
        self::assertSame($snapshot['counts'], $stale['counts']);
        self::assertSame(['revision' => 6], $service->saveGuest($guest, 5, $records));
        $reject('stale-snapshot', fn() => $service->migrate($guest, $member, $stale['id'], $stale['digest'], true));
        $expired = $guests->handle(null, 'create')['cookie']->getValue();
        $service->saveGuest($expired, 0, Sandbox::records());
        $expiredSnapshot = $service->preview($expired, $member);
        $now += 86400;
        $reject('guest-inactive', fn() => $service->migrate(
            $expired,
            $member,
            $expiredSnapshot['id'],
            $expiredSnapshot['digest'],
            true,
        ));
        $members->handle($member, 'logout');
        $reject('authentication-required', fn() => $service->preview($guest, $member));
        self::assertTrue($admins->handle($admin, 'status')['active']);
        self::assertSame('sample-b', $members->memberSubject($other));
    }

    public function testWithdrawalAndRegistration(): void
    {
        $service = $this->service();
        [$old, $first] = $this->account();
        $second = $service->login('dummy-sub', $service->beginLogin('dummy-sub'));
        $oldChallenge = $service->beginLogin('dummy-sub');
        $other = $this->account('other-sub')[0];
        $this->db->exec("INSERT INTO sessions VALUES (REPEAT('a',64),'guest',NULL),(REPEAT('b',64),'admin',NULL)");
        $this->db->exec("INSERT INTO member_cache VALUES ('$old','dummy cache')");
        $this->db->exec("INSERT INTO reports VALUES (1,'$old',42,'typo','fixed','dummy name','dummy response')");
        foreach (['answer','study','exam','bookmark','settings','progress','migration'] as $kind) {
            $this->db->exec("INSERT INTO member_data VALUES ('$old','$kind','dummy history')");
        }
        self::assertSame('dummy cache', $service->readCache($first));

        $operation = $this->receipt();
        $service->withdraw($first, $operation, 'csrf', 'csrf', true);
        self::assertTrue($service->completed($operation));
        $this->assertErased($old);
        self::assertSame([null, 42, 'typo', 'fixed', null, null], $this->db->query(
            'SELECT member_id,content_id,category,resolution,report_text,response_text FROM reports',
        )->fetch(PDO::FETCH_NUM));
        self::assertSame(['admin', 'guest', 'member'], $this->db->query(
            'SELECT kind FROM sessions ORDER BY CAST(kind AS CHAR)',
        )->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame($other, $this->db->query('SELECT id FROM members')->fetchColumn());
        self::reject(fn() => $service->register('dummy-sub', 'dummy@example.invalid', ''));
        $new = $service->register('dummy-sub', 'dummy@example.invalid', 'terms-v2');
        self::assertNotSame($old, $new);
        self::assertSame([['consent', 'terms-v2']], $this->db->query(
            "SELECT kind,payload FROM member_data WHERE member_id='$new'",
        )->fetchAll(PDO::FETCH_NUM));
        foreach ([$first, $second] as $token) {
            self::reject(fn() => $service->updateLearning($token, 'answer', 'late request'));
            self::reject(fn() => $service->readCache($token));
        }
        self::reject(fn() => $service->login('dummy-sub', $oldChallenge));
        $service->recover();
        self::assertTrue($service->completed($operation));
        self::assertSame(1, $this->countRows('members', 'id', $new));
    }

    public function testAuthorization(): void
    {
        [$member, $token] = $this->account();
        [, $otherToken] = $this->account('other-sub');
        $operation = $this->receipt();
        foreach (
            [
            fn() => $this->service()->withdraw('', $operation, 'csrf', 'csrf', true),
            fn() => $this->service()->withdraw($token, $operation, 'csrf', 'forged', true),
            fn() => $this->service()->withdraw($token, $operation, '', '', true),
            fn() => $this->service()->withdraw($token, $operation, 'csrf', 'csrf', false),
            fn() => $this->service()->withdraw($otherToken, $operation, 'csrf', 'csrf', true),
            ] as $attempt
        ) {
            self::reject($attempt);
        }
        foreach ([-301, 1, -10] as $offset) {
            $this->identity = $this->proof('dummy-sub', $offset, -10);
            self::reject(fn() => $this->service()->withdraw($token, $operation, 'csrf', 'csrf', true));
        }
        self::assertSame([], $this->ledger->records());
        $this->ledger->transition($operation, $member, 'prepared');
        $this->identity = $this->proof('other-sub');
        self::reject(fn() => $this->service()->withdraw($otherToken, $operation, 'csrf', 'csrf', true));
        self::assertSame('prepared', $this->ledger->records()[$operation]['state']);
        self::assertSame(2, (int)$this->db->query('SELECT COUNT(*) FROM members')->fetchColumn());
    }

    public function testCakeMiddlewareRejectsForgedPostBeforeWithdrawal(): void
    {
        [$member, $token] = $this->account();
        $operation = $this->receipt();
        $withdrawal = $this->service();
        $handler = new class ($withdrawal, $token, $operation) implements RequestHandlerInterface {
            public function __construct(private Withdrawal $service, private string $session, private string $receipt)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                // The test adapter provides server session context separately from the HTTP request.
                $this->service->withdraw($this->session, $this->receipt, 'server-token', 'server-token', true);

                return new Response(['status' => 204]);
            }
        };
        $csrf = new CsrfProtectionMiddleware();
        $cookie = $csrf->createToken();
        $post = (new ServerRequest(['environment' => ['REQUEST_METHOD' => 'POST']]))
            ->withCookieParams(['csrfToken' => $cookie]);
        try {
            $csrf->process($post->withHeader('X-CSRF-Token', 'forged'), $handler);
            self::fail('Expected CakePHP to reject the POST');
        } catch (InvalidCsrfTokenException $exception) {
            self::assertSame(403, $exception->getCode());
        }
        self::assertSame(1, $this->countRows('members', 'id', $member));
        self::assertSame([], $this->ledger->records());
        self::assertSame(204, $csrf->process($post->withHeader('X-CSRF-Token', $cookie), $handler)->getStatusCode());
        self::assertTrue($withdrawal->completed($operation));
    }

    public function testExternalStateFailureAndRestoreInvalidation(): void
    {
        [$member, $token] = $this->account();
        [$other, $otherToken] = $this->account('other-sub');
        $path = $this->directory . '/external';
        mkdir($path, 0700);
        foreach ([$member, $other] as $id) {
            file_put_contents("$path/$id.cache", 'dummy cache');
            file_put_contents("$path/$id.session", 'dummy credential');
        }
        file_put_contents("$path/guest.session", 'dummy guest credential');
        file_put_contents("$path/admin.session", 'dummy admin credential');
        $external = new class ($path) implements ExternalMemberState {
            public bool $available = false;

            public function __construct(private string $path)
            {
            }

            public function readCache(string $member): string|false
            {
                $cache = "$this->path/$member.cache";

                return is_file($cache) ? file_get_contents($cache) : false;
            }

            public function revokeMember(string $member): void
            {
                $this->remove(glob("$this->path/$member.*"));
            }

            public function invalidateRestore(): void
            {
                $this->remove(glob("$this->path/*"));
            }

            private function remove(array $paths): void
            {
                if (!$this->available) {
                    throw new RuntimeException('External state unavailable');
                }
                foreach ($paths as $file) {
                    if (is_file($file) && !unlink($file)) {
                        throw new RuntimeException('External state removal failed');
                    }
                }
            }
        };
        $service = new Withdrawal($this->db, $this->ledger, $this->gate, $this->identity, external: $external);
        $operation = $this->receipt();
        self::assertSame('dummy cache', $service->readExternalCache($token));
        self::reject(
            fn() => $service->withdraw($token, $operation, 'csrf', 'csrf', true),
            'External state unavailable',
        );
        $this->assertErased($member);
        self::assertSame('authorized', $this->ledger->records()[$operation]['state']);
        self::assertFalse($service->completed($operation));
        self::assertFileExists("$path/$member.session");
        self::assertFileExists("$path/$member.cache");
        self::reject(fn() => $service->readExternalCache($token), 'Member authentication required');
        $external->available = true;
        $service->recover();
        self::assertTrue($service->completed($operation));
        self::assertFileDoesNotExist("$path/$member.session");
        self::assertFileDoesNotExist("$path/$member.cache");
        self::assertFileExists("$path/admin.session");
        self::assertFileExists("$path/guest.session");
        self::assertSame('dummy cache', $service->readExternalCache($otherToken));

        $external->available = false;
        self::reject(fn() => $service->reconcileRestore(), 'External state unavailable');
        self::reject(fn() => $service->readExternalCache($otherToken), 'Service quarantined');
        self::assertFileExists("$path/$other.session");
        $external->available = true;
        $service->reconcileRestore();
        self::assertSame([], glob("$path/*"));
        self::reject(fn() => $service->readExternalCache($otherToken), 'Member authentication required');
    }

    public static function interruptions(): array
    {
        return [
            'ledger write failure' => ['before_prepare', null, true, false],
            'prepared response lost' => ['after_prepare', 'prepared', true, false],
            'authorized response lost' => ['after_authorize', 'authorized', true, false],
            'delete interrupted' => ['during_delete', 'authorized', true, false],
            'session revocation interrupted' => ['after_session_delete', 'authorized', true, false],
            'commit interrupted' => ['before_commit', 'authorized', true, false],
            'post-commit interruption' => ['after_commit', 'authorized', false, false],
            'ledger finalization failure' => ['before_complete', 'authorized', false, false],
            'completion response lost' => ['after_complete', 'completed', false, true],
        ];
    }

    #[DataProvider('interruptions')]
    public function testInterruptions(string $checkpoint, ?string $state, bool $present, bool $done): void
    {
        [$member, $token] = $this->account();
        $operation = $this->receipt();
        $service = $this->service($this->failure($checkpoint));
        self::reject(fn() => $service->withdraw($token, $operation, 'csrf', 'csrf', true), $checkpoint);
        self::assertSame($state, $this->ledger->records()[$operation]['state'] ?? null);
        self::assertSame((int)$present, $this->countRows('members', 'id', $member));
        self::assertSame((int)$present, $this->countRows('sessions', 'member_id', $member));
        self::assertSame($done, $service->completed($operation));
        if ($state === null || $state === 'prepared') {
            $this->service()->recover();
            $this->service()->updateLearning($token, 'answer', 'still active');
            $this->service()->withdraw($token, $operation, 'csrf', 'csrf', true);
        } else {
            self::reject(fn() => $this->service()->updateLearning($token, 'answer', 'blocked'));
            if ($checkpoint === 'during_delete') {
                $this->service()->withdraw($token, $operation, 'csrf', 'csrf', true);
            } else {
                $this->service()->recover();
            }
        }
        $this->service()->recover();
        self::assertTrue($this->service()->completed($operation));
        $this->assertErased($member);
    }

    public function testActualLedgerWriteFailure(): void
    {
        [$member, $token] = $this->account();
        $operation = $this->receipt();
        $snapshotDirectory = $this->directory . '/ledger';
        chmod($snapshotDirectory, 0500);
        try {
            self::reject(fn() => $this->service()->withdraw($token, $operation, 'csrf', 'csrf', true));
            self::assertSame([], $this->ledger->records());
            self::assertFalse($this->service()->completed($operation));
            self::assertSame(1, $this->countRows('members', 'id', $member));
        } finally {
            chmod($snapshotDirectory, 0700);
        }
        $this->service()->withdraw($token, $operation, 'csrf', 'csrf', true);
        self::assertTrue($this->service()->completed($operation));
    }

    public function testPreparedProcessTermination(): void
    {
        [$member, $token] = $this->account();
        $operation = $this->receipt();
        $pid = $this->startChild('crash', function () use ($token, $operation): void {
            $this->service(function (string $point): void {
                if ($point === 'after_prepare') {
                    posix_kill(getmypid(), SIGKILL);
                }
            }, $this->connect($this->database))->withdraw($token, $operation, 'csrf', 'csrf', true);
        });
        pcntl_waitpid($pid, $status);
        self::assertSame(SIGKILL, pcntl_wtermsig($status));
        $this->service()->recover();
        self::assertFalse($this->service()->completed($operation));
        self::assertSame('prepared', $this->ledger->records()[$operation]['state']);
        self::assertSame(1, $this->countRows('members', 'id', $member));
        $this->service()->updateLearning($token, 'answer', 'still active');
        $this->service()->withdraw($token, $operation, 'csrf', 'csrf', true);
        self::assertTrue($this->service()->completed($operation));
    }

    public static function competitors(): array
    {
        return [['answer'], ['login'], ['settings'], ['bookmark'], ['migration'], ['other withdrawal'], ['same withdrawal']];
    }

    #[DataProvider('competitors')]
    public function testMysqlCompetition(string $kind): void
    {
        [$member, $token] = $this->account();
        $service = $this->service();
        $other = $service->login('dummy-sub', $service->beginLogin('dummy-sub'));
        $service->updateLearning($token, 'answer', 'existing answer');
        $login = $service->beginLogin('dummy-sub');
        $operation = $this->receipt();
        $competingOperation = $kind === 'same withdrawal' ? $operation : $this->receipt();
        $writer = $this->startChild('withdraw', function () use ($token, $operation): void {
            $fault = function (string $stage): void {
                if ($stage === 'after_authorize') {
                    touch($this->directory . '/held');
                    $this->until(fn() => is_file($this->directory . '/release'));
                }
            };
            $this->service($fault, $this->connect($this->database))->withdraw($token, $operation, 'csrf', 'csrf', true);
        });
        $competitor = null;
        try {
            $this->until(fn() => is_file($this->directory . '/held'));
            $competitor = $this->startChild('competitor', function () use ($kind, $other, $login, $competingOperation): void {
                $service = $this->service(null, $this->connect($this->database));
                match ($kind) {
                    'login' => $service->login('dummy-sub', $login),
                    'other withdrawal', 'same withdrawal' =>
                        $service->withdraw($other, $competingOperation, 'csrf', 'csrf', true),
                    default => $service->updateLearning($other, $kind, 'competing write'),
                };
            });
            $this->until(fn() => (bool)$this->db->query(
                'SELECT 1 FROM performance_schema.data_lock_waits LIMIT 1',
            )->fetchColumn());
        } finally {
            touch($this->directory . '/release');
            pcntl_waitpid($writer, $status);
            if ($competitor !== null) {
                pcntl_waitpid($competitor, $status);
            }
        }
        self::assertSame('OK', file_get_contents($this->directory . '/withdraw.result'));
        self::assertSame('Member authentication expired', file_get_contents($this->directory . '/competitor.result'));
        self::assertTrue($service->completed($operation));
        self::assertCount(1, $this->ledger->records());
        foreach ([$token, $other] as $expired) {
            self::reject(fn() => $service->updateLearning($expired, 'answer', 'late answer'), 'Member authentication required');
        }
        $this->assertErased($member);
    }

    public function testRestoreBothRealDumps(): void
    {
        [$old, $oldToken] = $this->account();
        [$other, $otherToken] = $this->account('other-sub');
        [$pending, $pendingToken] = $this->account('pending-sub');
        [$prepared, $preparedToken] = $this->account('prepared-sub');
        [$survivor, $survivorToken] = $this->account('survivor-sub');
        $service = $this->service();
        $service->updateLearning($oldToken, 'answer', 'must not return');
        $service->updateLearning($survivorToken, 'answer', 'keep this');
        $this->db->exec("INSERT INTO member_cache VALUES ('$old','old cache'),('$survivor','other cache')");
        $this->db->exec("INSERT INTO reports VALUES (1,'$old',42,'typo','fixed','old text','old response')");
        $this->db->exec("INSERT INTO sessions VALUES (REPEAT('a',64),'guest',NULL),(REPEAT('b',64),'admin',NULL)");
        $emptyHead = file_get_contents($this->directory . '/ledger.head');
        $before = $this->dump();
        $service->withdraw($oldToken, $this->receipt(), 'csrf', 'csrf', true);
        [$new, $newToken] = $this->account();
        self::assertNotSame($old, $new);
        $service->updateLearning($newToken, 'bookmark', 'new data');
        $newChallenge = $service->beginLogin('dummy-sub');
        $after = $this->dump();

        $this->identity = $this->proof('other-sub');
        $this->service()->withdraw($otherToken, $this->receipt(), 'csrf', 'csrf', true);
        $pendingOperation = $this->receipt();
        $this->identity = $this->proof('pending-sub');
        self::reject(fn() => $this->service($this->failure('after_authorize'))->withdraw(
            $pendingToken,
            $pendingOperation,
            'csrf',
            'csrf',
            true,
        ), 'after_authorize');
        $preparedOperation = $this->receipt();
        $this->identity = $this->proof('prepared-sub');
        self::reject(fn() => $this->service($this->failure('after_prepare'))->withdraw(
            $preparedToken,
            $preparedOperation,
            'csrf',
            'csrf',
            true,
        ), 'after_prepare');
        $this->gate->quarantine(static fn() => null);
        $records = $this->ledger->records();

        foreach ([$before, $after] as $index => $dump) {
            $target = $this->database . '_restore' . $index;
            $this->connect()->exec('CREATE DATABASE ' . $target);
            $db = $this->connect($target);
            $gate = new PublicationGate($this->directory . '/restore' . $index);
            $restore = new Withdrawal($db, $this->ledger, $gate, $this->identity);
            $gate->quarantine(fn() => $this->mysql('mysql', [$target], $dump));
            self::reject(fn() => $restore->readCache($survivorToken), 'Service quarantined');
            $broken = new Withdrawal($db, $this->ledger, $gate, $this->identity, $this->failure('during_delete'));
            self::reject(fn() => $broken->reconcileRestore(), 'during_delete');
            self::reject(fn() => $restore->readCache($survivorToken), 'Service quarantined');
            self::assertSame(1, $this->countRows('members', 'id', $other, $db));

            $directory = $this->directory . '/ledger';
            $head = file_get_contents($directory . '.head');
            rename($directory . '.head', $directory . '.head.offline');
            try {
                self::reject(fn() => $restore->reconcileRestore(), 'Ledger data unavailable');
                self::reject(fn() => $restore->readCache($survivorToken), 'Service quarantined');
            } finally {
                rename($directory . '.head.offline', $directory . '.head');
            }
            file_put_contents($directory . '.head', $emptyHead);
            try {
                self::reject(fn() => $restore->reconcileRestore(), 'Ledger data unavailable');
                self::reject(fn() => $restore->readCache($survivorToken), 'Service quarantined');
            } finally {
                file_put_contents($directory . '.head', $head);
            }
            $snapshot = $directory . '/' . $head;
            rename($snapshot, $snapshot . '.missing');
            try {
                self::reject(fn() => $restore->reconcileRestore(), 'Ledger data unavailable');
                self::reject(fn() => $restore->readCache($survivorToken), 'Service quarantined');
                file_put_contents($snapshot, '[]');
                self::reject(fn() => $restore->reconcileRestore(), 'Invalid ledger snapshot');
                self::reject(fn() => $restore->readCache($survivorToken), 'Service quarantined');
            } finally {
                rename($snapshot . '.missing', $snapshot);
            }

            $restore->reconcileRestore();
            $restore->reconcileRestore();
            foreach ([$old, $other, $pending] as $member) {
                $this->assertErased($member, $db);
            }
            self::assertSame((int)($index === 1), $this->countRows('members', 'id', $new, $db));
            self::assertSame(
                $index === 1 ? [['bookmark', 'new data'], ['consent', 'terms-v1']] : [],
                $db->query("SELECT kind,payload FROM member_data WHERE member_id='$new' ORDER BY CAST(kind AS CHAR)")
                    ->fetchAll(PDO::FETCH_NUM),
            );
            self::assertSame([null, 42, 'typo', 'fixed', null, null], $db->query(
                'SELECT member_id,content_id,category,resolution,report_text,response_text FROM reports',
            )->fetch(PDO::FETCH_NUM));
            self::assertSame(1, $this->countRows('members', 'id', $prepared, $db));
            self::assertSame('keep this', $db->query("SELECT payload FROM member_data WHERE member_id='$survivor' AND kind='answer'")->fetchColumn());
            self::assertSame(0, (int)$db->query('SELECT COUNT(*) FROM sessions')->fetchColumn());
            self::assertSame(0, (int)$db->query('SELECT COUNT(*) FROM member_cache')->fetchColumn());
            foreach ([$oldToken, $newToken, $survivorToken] as $oldSession) {
                self::reject(fn() => $restore->readCache($oldSession), 'Member authentication required');
            }
            self::reject(fn() => $restore->login('dummy-sub', $newChallenge), 'Member authentication required');
            $fresh = $restore->login('survivor-sub', $restore->beginLogin('survivor-sub'));
            self::assertFalse($restore->readCache($fresh));
            self::assertSame($records, $this->ledger->records());
        }
    }

    private function assertErased(string $member, ?PDO $db = null): void
    {
        self::assertSame(0, $this->countRows('members', 'id', $member, $db));
        foreach (['member_data', 'sessions', 'member_cache', 'reports'] as $table) {
            self::assertSame(0, $this->countRows($table, 'member_id', $member, $db));
        }
    }

    private function account(string $sub = 'dummy-sub'): array
    {
        $service = $this->service();
        $member = $service->register($sub, 'dummy@example.invalid', 'terms-v1');

        return [$member, $service->login($sub, $service->beginLogin($sub))];
    }

    private function service(?Closure $fault = null, ?PDO $db = null): Withdrawal
    {
        return new Withdrawal($db ?? $this->db, $this->ledger, $this->gate, $this->identity, $fault);
    }

    private function proof(string $sub, int $offset = -1, int $start = -10): Reauthentication
    {
        return new class ($sub, $offset, $start) implements Reauthentication {
            public function __construct(private string $sub, private int $offset, private int $start)
            {
            }

            public function verified(string $session, string $operation): ?array
            {
                return ['sub' => $this->sub, 'started' => time() + $this->start, 'authenticated' => time() + $this->offset];
            }
        };
    }

    private function connect(?string $database = null): PDO
    {
        return new PDO('mysql:unix_socket=' . $this->socket . ($database === null ? '' : ';dbname=' . $database)
            . ';charset=utf8mb4', 'root', '', [PDO::ATTR_EMULATE_PREPARES => false]);
    }

    private function countRows(string $table, string $column, string $value, ?PDO $db = null): int
    {
        $statement = ($db ?? $this->db)->prepare("SELECT COUNT(*) FROM $table WHERE $column=?");
        $statement->execute([$value]);

        return (int)$statement->fetchColumn();
    }

    private function dump(): string
    {
        return $this->mysql('mysqldump', ['--single-transaction', '--no-tablespaces', $this->database]);
    }

    private function mysql(string $binary, array $args, ?string $input = null): string
    {
        return $this->runCommand([
            'docker', 'exec', '-i', $this->container, $binary, '--no-defaults', '--socket=/poc07/mysql.sock', '-uroot',
            ...$args,
        ], $input);
    }

    private function runCommand(array $command, ?string $input = null): string
    {
        $stdin = tmpfile();
        $stderr = tmpfile();
        if ($input !== null) {
            fwrite($stdin, $input);
            rewind($stdin);
        }
        $child = proc_open($command, [$stdin, ['pipe', 'w'], $stderr], $pipes);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($child);
        rewind($stderr);
        self::assertSame(0, $status, stream_get_contents($stderr));
        fclose($stdin);
        fclose($stderr);

        return $output;
    }

    private function startChild(string $name, Closure $work): int
    {
        $pid = pcntl_fork();
        self::assertGreaterThanOrEqual(0, $pid);
        if ($pid === 0) {
            try {
                $work();
                $result = 'OK';
            } catch (Throwable $failure) {
                $result = $failure->getMessage();
            }
            file_put_contents($this->directory . '/' . $name . '.result', $result);
            // Do not send COM_QUIT on the parent's inherited PDO socket.
            posix_kill(getmypid(), SIGKILL);
        }

        return $pid;
    }

    private function until(Closure $ready): void
    {
        $deadline = microtime(true) + 8;
        do {
            if ($ready()) {
                return;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('Timed out waiting for the test barrier');
    }

    private function receipt(): string
    {
        return bin2hex(random_bytes(32));
    }

    private function failure(string $checkpoint): Closure
    {
        return function (string $point) use ($checkpoint): void {
            if ($point === $checkpoint) {
                throw new RuntimeException($point);
            }
        };
    }

    private static function reject(Closure $work, ?string $message = null): void
    {
        try {
            $work();
        } catch (RuntimeException $exception) {
            if ($message !== null) {
                self::assertSame($message, $exception->getMessage());
            } else {
                self::assertNotInstanceOf(PDOException::class, $exception);
            }

            return;
        }
        self::fail('Expected rejection');
    }
}
