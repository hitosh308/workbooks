<?php
declare(strict_types=1);

namespace App\Test\Support\Dev008;

use App\Service\Admin\AdminAuth;
use App\Service\Admin\AdminDenied;
use App\Service\Admin\AdminPassword;
use App\Service\Admin\AutProduction;
use App\Service\Admin\CatalogImport;
use App\Service\Content\Aut017Archive;
use App\Service\Content\Aut017Comparison;
use App\Service\Content\Aut017ComparisonMedia;
use App\Service\Content\Aut017Evidence;
use App\Service\Content\Aut017Figure;
use App\Service\Content\Aut017Groups;
use App\Service\Content\Aut017Media;
use App\Service\Content\Aut017Quality;
use App\Service\Content\Aut017QualityContract;
use App\Service\Content\AutPublication;
use App\Service\Content\AutQualityRule;
use App\Service\Content\ImportFiles;
use App\Service\Content\ImportPackage;
use App\Service\Content\ImportPlan;
use App\Service\Content\Publication;
use App\Service\Deletion\MemberAdmission;
use App\Service\Drive\Aut017History;
use App\Service\Drive\Aut017Intake;
use App\Service\Drive\Aut017IssueOriginal;
use App\Service\Drive\Aut017Preservation;
use App\Service\Drive\Aut017Publication;
use App\Service\Drive\DriveFailure;
use App\Service\Drive\DriveRun;
use App\Service\Drive\DriveSettings;
use App\Service\Drive\SupportArchive;
use App\Service\Question\ExplanationService;
use App\Service\Question\QuestionMedia;
use App\Test\TestCase\Service\Drive\DriveClientTest;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Utility\Text;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use ZipArchive;

final class Aut017PublicationMysqlTest extends DriveClientTest
{
    private const LIMIT = 33554432;
    private ?string $receiptSandbox = null;

    protected function tearDown(): void
    {
        $this->private = $this->receiptSandbox ?? $this->private;
        parent::tearDown();
    }

    /** Run the real receive CLI with the existing socket-only database and fixture-only HTTP transport. */
    private function prepareReceiptCli(): string
    {
        $this->receiptSandbox = $this->private;
        $root = $this->private . '/staging.workbooks';
        $private = $this->private . '/.staging.workbooks-private';
        self::assertTrue(mkdir($private, 0700));
        foreach (['drive-work', 'deploy.lock', 'drive-service-account.json'] as $name) {
            self::assertTrue(rename($this->private . '/' . $name, $private . '/' . $name));
        }
        $this->private = $private;
        $this->work = $private . '/drive-work';
        self::assertTrue(mkdir($root . '/bin', 0700, true));
        self::assertTrue(mkdir($root . '/config', 0700));
        self::assertTrue(mkdir($root . '/webroot', 0700));
        self::assertTrue(symlink(ROOT . '/vendor', $root . '/vendor'));
        self::assertTrue(copy(ROOT . '/bin/content-drive', $root . '/bin/content-drive'));
        $this->write($root . '/config/environment.php', "<?php\n"
            . 'define("WORKBOOKS_STAGING_ROOT", dirname(__DIR__));' . "\n"
            . 'define("ROOT", ' . var_export(ROOT, true) . ');' . "\n"
            . 'define("WWW_ROOT", WORKBOOKS_STAGING_ROOT . "/webroot/");' . "\n"
            . 'define("DS", DIRECTORY_SEPARATOR);' . "\n"
            . 'require ROOT . "/config/private-json.php";');
        $this->write($root . '/config/bootstrap.php', <<<'PHP'
            <?php
            Cake\Datasource\ConnectionManager::setConfig('default', [
                'className' => Cake\Database\Connection::class,
                'driver' => Cake\Database\Driver\Mysql::class,
                'database' => 'dev004_sandbox', 'username' => 'dev004_sandbox',
                'password' => getenv('DEV004_MYSQL_PASSWORD'), 'unix_socket' => getenv('DEV004_MYSQL_SOCKET'),
                'encoding' => 'utf8mb4', 'timezone' => 'UTC',
            ]);
            PHP);
        $transport = str_replace(
            '$send ?? self::send(...)',
            '$send ?? fixtureReceiptSend(...)',
            (string)file_get_contents(ROOT . '/src/Service/Drive/DriveHttp.php'),
            $replaced,
        );
        self::assertSame(1, $replaced);
        $this->write($root . '/DriveHttp.php', $transport);
        $this->write($root . '/fixture.php', <<<'PHP'
            <?php
            namespace App\Service\Drive;
            require __DIR__ . '/DriveHttp.php';
            $GLOBALS['receipt_fixture'] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            function fixtureReceiptSend($request, int $timeout, \Closure $write): array
            {
                $fixture = $GLOBALS['receipt_fixture'];
                $uri = $request->getUri();
                $id = basename($uri->getPath());
                parse_str($uri->getQuery(), $query);
                if ($request->getMethod() === 'POST' && (string)$uri === DriveSettings::TOKEN_URI) {
                    $value = ['token_type' => 'Bearer', 'expires_in' => 3600, 'access_token' => 'fixture-read'];
                } elseif ($request->getMethod() !== 'GET' || $uri->getHost() !== 'www.googleapis.com') {
                    throw new \RuntimeException('Unexpected fixture endpoint');
                } elseif ($id === 'files') {
                    file_put_contents(__DIR__ . '/requests.log', "list\n", FILE_APPEND);
                    if ($fixture['unavailable']) {
                        return [503, 0];
                    }
                    $value = ['files' => $fixture['listing']];
                } elseif (isset($fixture['metadata'][$id])) {
                    if (($query['alt'] ?? '') === 'media') {
                        file_put_contents(__DIR__ . '/requests.log', "media\n", FILE_APPEND);
                        $write(base64_decode($fixture['bytes'][$id], true));
                        return [200, 0];
                    }
                    $value = $fixture['metadata'][$id];
                } elseif (in_array($id, ['exchange', 'pending'], true)) {
                    $value = ['id' => $id, 'trashed' => false, 'mimeType' => DriveSettings::FOLDER,
                        'parents' => $id === 'pending' ? ['exchange'] : []];
                } else {
                    throw new \RuntimeException('Unexpected fixture file');
                }
                $write(json_encode($value, JSON_THROW_ON_ERROR));
                return [200, 0];
            }
            PHP);

        return $root;
    }

    /**
     * @param array<string,mixed> $fixture
     * @return array{int,array<string,mixed>,array<string,int>}
     */
    private function receiveCli(string $root, array $fixture): array
    {
        $this->write($root . '/requests.log', '');
        $process = proc_open(
            [PHP_BINARY, '-d', 'auto_prepend_file=' . $root . '/fixture.php', 'bin/content-drive', 'aut017-receive'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            $root,
        );
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode($fixture, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $audit = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $code = proc_close($process);
        self::assertNotSame('', $out, $audit);
        $traffic = array_count_values(file($root . '/requests.log', FILE_IGNORE_NEW_LINES));

        return [$code, json_decode($out, true, flags: JSON_THROW_ON_ERROR), $traffic];
    }

    /** Use the existing socket-only sandbox and an in-process Drive transport. */
    private function database(bool $interruptCommit = false): Connection
    {
        $socket = getenv('DEV004_MYSQL_SOCKET');
        $password = getenv('DEV004_MYSQL_PASSWORD');
        self::assertSame('dev004-isolated', getenv('APP_ENV'));
        self::assertMatchesRegularExpression('~\A/tmp/dev008-ci\.[A-Za-z0-9]+/socket/mysql\.sock\z~', $socket ?: '');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{40}\z/', $password ?: '');
        $config = [
            'driver' => Mysql::class, 'database' => 'dev004_sandbox', 'username' => 'dev004_sandbox',
            'password' => $password, 'persistent' => false, 'unix_socket' => $socket, 'timezone' => 'UTC',
        ];
        $db = $interruptCommit ? new class ($config) extends Connection {
            public ?string $interruption = null;

            public function commit(): bool
            {
                $interruption = $this->interruption;
                $this->interruption = null;
                if ($interruption === 'before') {
                    $this->rollback(false);
                    throw new RuntimeException('Fixture interruption before commit');
                }
                $committed = parent::commit();
                if ($interruption === 'after') {
                    throw new RuntimeException('Fixture interruption after commit');
                }

                return $committed;
            }
        } : new Connection($config);
        self::assertTrue(MemberAdmission::isolatedDatabase($db));

        return $db;
    }

    public function testAut017FreezesCurrentSettingsAndReconcilesBothFixedFiles(): void
    {
        $db = $this->database();
        $date = '2031-01-06';
        $clock = new DateTimeImmutable('2031-01-05T14:59:59.252162Z');
        $clockRead = static function () use (&$clock): DateTimeImmutable {
            return $clock;
        };
        $this->profile([
            'aut017_enabled' => '1', 'aut017_queue_file_id' => 'aut017-queue-file',
            'aut017_requests_file_id' => 'aut017-requests-file', 'max_attempts' => '1',
        ]);
        $settings = DriveSettings::load($this->private, 'staging');
        $run = new DriveRun($this->private, 'staging');
        $deployed = static fn(): string => str_repeat('a', 40);
        $publish = fn(): array => $run->exclusive(fn(): array => (
            new Aut017Publication($this->private, $settings, $run, $db, $this->client(...), $clockRead, $deployed)
        )->publish());
        $reconcile = fn(): array => $run->exclusive(fn(): array => (
            new Aut017Publication($this->private, $settings, $run, $db, $this->client(...), $clockRead, $deployed)
        )->reconcilePast());
        $catalog = new CatalogImport($db);
        $password = 'Isolated AUT-017 test password!';
        $login = 'aut017-owner-' . bin2hex(random_bytes(5));
        $db->execute(
            "INSERT INTO admins(login_id,password_hash,role,status,password_changed_at,created,modified)
            VALUES (?,?,'OWNER','ACTIVE',UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())",
            [$login, AdminPassword::hash($password)],
        );
        $token = (new AdminAuth($db))->login($login, $password);
        $save = static function (array $doc) use ($catalog, $password, $token): void {
            $doc['request_id'] = Text::uuid();
            $json = json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $preview = $catalog->dryRun($token, $json);
            self::assertSame(200, $preview['status'], $json . json_encode($preview));
            $catalog->confirm($token, $json, $preview['confirmation'], $password, 'correction');
        };
        $example = (string)file_get_contents(ROOT . '/resources/catalog/certification-catalog-2.create.example.json');
        $docs = [];
        foreach (['z017-', 'a017-', 'd017-', 'p017-', 'x017-'] as $prefix) {
            $docs[$prefix] = json_decode(str_replace('example-', $prefix, $example), true, flags: JSON_THROW_ON_ERROR);
            $save($docs[$prefix]);
        }
        $reserve = function (string $exam, string $date, int $count, bool $enable = true) use ($db): int {
            $profile = (int)$db->execute(
                'SELECT p.id FROM aut_profiles p JOIN exam_versions e ON e.id=p.exam_version_id WHERE e.code=?',
                [$exam],
            )->fetchColumn(0);
            self::assertGreaterThan(0, $profile);
            if ($enable) {
                $db->update('aut_profiles', ['enabled' => 1], ['id' => $profile]);
            }
            $uuid = Text::uuid();

            return (int)$db->insert('aut_jobs', [
                'request_uuid' => $uuid, 'reservation_group_uuid' => $uuid, 'profile_id' => $profile,
                'scheduled_on' => $date, 'question_count' => $count, 'status' => 'RESERVED',
            ])->lastInsertId();
        };
        $job = static fn(int $id): array => $db->execute('SELECT * FROM aut_jobs WHERE id=?', [$id])->fetch('assoc');
        $dayA = $reserve('a017-2026', $date, 11);
        $dayZ = $reserve('z017-2026', $date, 6);
        $nextDate = '2031-01-07';
        $nextJob = $reserve('a017-2026', $nextDate, 2);
        $pending = $reserve('p017-2027', $date, 2, false);
        $db->execute("UPDATE aut_profiles p JOIN aut_jobs j ON j.profile_id=p.id
            JOIN aut_profile_revisions r ON r.profile_id=p.id SET p.active_revision_id=r.id,p.enabled=1
            WHERE j.id=? AND r.approval_status='PENDING'", [$pending]);
        $disabled = $reserve('d017-2026', $date, 4, false);
        $excess = $reserve('x017-2026', $date, 51);
        $past = $reserve('x017-2026', '2031-01-04', 3);
        $system = static fn(array $fields) => $db->update('aut_system_settings', $fields, ['id' => 1]);

        try {
            self::assertSame('IDLE', $publish()['state']);
            self::assertSame('RESERVED', $job($dayA)['status']);
            $clock = $clock->modify('+1 second');
            self::assertSame('BLOCKED', $publish()['state']);
            self::assertStringContainsString('aut017_stopped', $job($dayA)['issued_conditions']);
            $system(['enabled' => 1]);
            self::assertSame('BLOCKED', $publish()['state']);
            self::assertStringContainsString('aut017_skill', $job($dayA)['issued_conditions']);
            $system(['skill_version' => str_repeat('b', 40), 'quality_rule_version' => AutQualityRule::BATCH]);
            self::assertSame('BLOCKED', $publish()['state']);
            self::assertStringContainsString('aut017_skill', $job($dayA)['issued_conditions']);
            $system(['quality_rule_version' => null]);
            $system(['skill_version' => str_repeat('a', 40)]);
            self::assertSame('BLOCKED', $publish()['state']);
            self::assertStringContainsString('aut017_quality', $job($dayA)['issued_conditions']);
            $system(['quality_rule_version' => AutQualityRule::VERSION]);
            self::assertSame('BLOCKED', $publish()['state']);
            self::assertStringContainsString('aut017_quality', $job($dayA)['issued_conditions']);
            self::assertSame([], $this->history);
            $system(['quality_rule_version' => AutQualityRule::BATCH]);
            $updated = $docs['a017-']['aut_production'][0];
            $updated['formats'][0]['weight'] = 3;
            $save(['format' => 'certification-catalog-2', 'certification_code' => 'a017-sky-observation',
                'aut_production' => [$updated]]);

            $this->profile([
                'aut017_enabled' => '1', 'aut017_queue_file_id' => 'aut017-queue-file',
                'aut017_requests_file_id' => 'aut017-requests-file', 'max_bytes' => '100',
            ]);
            $small = DriveSettings::load($this->private, 'staging');
            $this->failure('capacity', fn(): array => $run->exclusive(fn() => (
                new Aut017Publication($this->private, $small, $run, $db, $this->client(...), $clockRead, $deployed)
            )->publish()));
            self::assertSame('RESERVED', $job($dayA)['status']);
            self::assertSame([], $this->history);
            $this->profile([
                'aut017_enabled' => '1', 'aut017_queue_file_id' => 'aut017-queue-file',
                'aut017_requests_file_id' => 'aut017-requests-file', 'max_attempts' => '1',
            ]);

            $remote = ['aut017-requests-file' => '', 'aut017-queue-file' => ''];
            $versions = ['aut017-requests-file' => 5, 'aut017-queue-file' => 1];
            $zipReadbacks = 0;
            $sent = $patches = [];
            $mode = 'zip-not-sent';
            $this->override = function (RequestInterface $request) use (
                &$remote,
                &$versions,
                &$sent,
                &$patches,
                &$mode,
                &$zipReadbacks,
                $db,
                $run,
            ): ?array {
                self::assertFalse($db->inTransaction());
                self::assertStringNotContainsString('sheets.googleapis.com', (string)$request->getUri());
                $id = basename($request->getUri()->getPath());
                if (!isset($remote[$id])) {
                    return null;
                }
                $isZip = $id === 'aut017-requests-file';
                if ($request->getMethod() === 'PATCH') {
                    $this->failure('busy', fn() => $run->exclusive(static fn() => null));
                    $patches[] = $id;
                    $sent[$id][] = (string)$request->getBody();
                    if ($mode === 'zip-not-sent' || (!$isZip && $mode === 'queue-not-sent')) {
                        self::assertSame($mode === 'zip-not-sent', $isZip);

                        return [503, ''];
                    }
                    $remote[$id] = (string)$request->getBody();
                    $versions[$id]++;
                    if (!$isZip && $mode === 'queue-unknown') {
                        $mode = 'confirm-unavailable';

                        return [503, ''];
                    }

                    return [200, '{}'];
                }
                if (!$isZip && $mode === 'confirm-unavailable') {
                    return [503, ''];
                }
                if (str_contains($request->getUri()->getQuery(), 'alt=media')) {
                    return [200, $remote[$id]];
                }

                $version = $versions[$id];
                if ($isZip && $version === 6 && ++$zipReadbacks === 2) {
                    // Return the successful ZIP read-back at v6, then observe metadata-only v7.
                    $versions[$id]++;
                }

                return [200, [
                    'id' => $id, 'trashed' => false, 'parents' => ['support-folder'],
                    'name' => $isZip ? 'aut017-requests.zip' : 'aut017-queue.json',
                    'mimeType' => $isZip ? DriveSettings::ZIP : DriveSettings::JSON,
                    'version' => (string)$version, 'size' => (string)strlen($remote[$id]),
                    'sha256Checksum' => hash('sha256', $remote[$id]),
                    'properties' => ['workbooks_environment' => 'staging'],
                ]];
            };
            foreach (['zip-not-sent', 'queue-not-sent', 'queue-unknown'] as $failureMode) {
                $mode = $failureMode;
                try {
                    $publish();
                    self::fail('Expected interrupted delivery.');
                } catch (DriveFailure $error) {
                    self::assertTrue($error->updateUnconfirmed, $error->category);
                }
                self::assertSame('ISSUING', $job($dayA)['status']);
                self::assertSame('ISSUING', $job($dayZ)['status']);
                if ($failureMode === 'queue-not-sent') {
                    $conditions = json_decode($job($dayA)['issued_conditions'], true, flags: JSON_THROW_ON_ERROR);
                    $fixedQueue = $conditions['publication']['queue_original'];
                    self::assertSame('2031-01-05T15:00:00.252162Z', $conditions['publication']['frozen_at']);
                    self::assertSame('2031-01-05T15:00:00.252162Z', $conditions['publication']['queue_prepared_at']);
                    self::assertSame('6', $conditions['publication']['zip_file']['version']);
                    self::assertSame(7, $versions['aut017-requests-file']);
                    self::assertSame($conditions['day_sha256'], hash('sha256', $remote['aut017-requests-file']));
                    self::assertSame('', $remote['aut017-queue-file']);
                    self::assertSame($fixedQueue['sha256Checksum'], hash('sha256', $sent['aut017-queue-file'][0]));
                    $clock = $clock->modify('+1 day');
                    self::assertSame('ABSENT', $reconcile()['state']);
                    self::assertSame('ISSUING', $job($dayA)['status']);
                    $clock = $clock->modify('-1 day');

                    $zipBytes = $remote['aut017-requests-file'];
                    $priorPatches = $patches;
                    $remote['aut017-requests-file'][0] = 'X';
                    $this->failure('changed', $publish);
                    $remote['aut017-requests-file'] = $zipBytes;
                    $versions['aut017-requests-file'] = 5;
                    $this->failure('changed', $publish);
                    $versions['aut017-requests-file'] = 7;
                    self::assertSame($priorPatches, $patches);
                    $retryConditions = json_decode($job($dayA)['issued_conditions'], true, flags: JSON_THROW_ON_ERROR);
                    self::assertSame($conditions['entry'], $retryConditions['entry']);
                    self::assertSame($conditions['publication'], $retryConditions['publication']);
                }
                $system(['enabled' => 0]);
                self::assertSame('STOPPED', $publish()['state']);
                if ($failureMode === 'zip-not-sent') {
                    $clock = $clock->modify('+1 day');
                    self::assertSame('ABSENT', $reconcile()['state']);
                    self::assertSame('ISSUING', $job($dayA)['status']);
                    self::assertSame(['aut017-requests-file'], $patches);
                    self::assertSame(['aut017-requests-file' => '', 'aut017-queue-file' => ''], $remote);
                    $clock = $clock->modify('-1 day');
                }
                $system(['enabled' => 1]);
            }
            try {
                $db->transactional(fn() => (new AutProduction($db))->apply('cancel', ['job' => (string)$dayA]));
                self::fail('An issuing reservation cannot be cancelled.');
            } catch (AdminDenied $error) {
                self::assertSame(409, $error->getCode());
            }

            $mode = 'readback';
            $priorIssuing = $job($dayA);
            $priorPublication = json_decode($priorIssuing['issued_conditions'], true)['publication'];
            $files = $remote;
            $remoteVersions = $versions;
            $requests = $this->history;
            $sameDay = $clock;
            $clock = $clock->modify('+1 day');
            $blocked = $publish();
            self::assertSame('BLOCKED', $blocked['state']);
            self::assertSame('aut017_prior_issuing', $blocked['reason']);
            self::assertSame($nextDate, $blocked['production_date']);
            self::assertSame($date, $blocked['blocked_production_date']);
            self::assertSame($date, (new AutProduction($db))->priorIssuingDay($nextDate));
            self::assertSame($requests, $this->history);
            self::assertSame($files, $remote);
            self::assertSame($remoteVersions, $versions);
            self::assertSame($priorIssuing, $job($dayA));
            self::assertSame('RESERVED', $job($nextJob)['status']);
            self::assertNull($job($nextJob)['issued_conditions']);
            foreach (['zip' => 'zip_original', 'json' => 'queue_original'] as $extension => $key) {
                $sha = $priorPublication[$key]['sha256Checksum'];
                self::assertSame($sha, hash_file('sha256', $this->work . '/aut017-' . $sha . '.' . $extension));
            }

            $mode = 'confirm-unavailable';
            self::assertSame('UNCONFIRMED', $reconcile()['state']);
            self::assertSame('ISSUING', $job($dayA)['status']);
            // The virtual clock is ahead of wall time. Reproduce the persisted OWNER closure of the previous day.
            $db->execute("UPDATE aut_jobs SET status='ABANDONED',issued_conditions=JSON_SET(issued_conditions,
                '$.closed',JSON_OBJECT('actor',1,'at','2031-01-07T00:00:00Z','reason','isolated recovery',
                    'check',JSON_EXTRACT(issued_conditions,'$.recovery_check')))
                WHERE id IN (?,?)", [$dayA, $dayZ]);
            $mode = 'readback';
            $clock = $clock->modify('+548 milliseconds');
            $versions['aut017-requests-file']++;
            $versions['aut017-queue-file']++;
            $remoteVersions = $versions;
            $this->failure('aut017_distribution_unconfirmed', $publish);
            self::assertSame($files, $remote);
            $queueSha = $priorPublication['queue_original']['sha256Checksum'];
            $queueOriginal = $this->work . '/aut017-' . $queueSha . '.json';
            self::assertTrue(rename($queueOriginal, $queueOriginal . '.fixture'));
            self::assertSame('CONFIRMED', $reconcile()['state']);
            self::assertSame($queueSha, hash_file('sha256', $queueOriginal));
            self::assertSame($files, $remote);
            self::assertSame($remoteVersions, $versions);
            $recovered = json_decode($job($dayZ)['issued_conditions'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($priorPublication['queue_prepared_at'], $recovered['issuance_not_before']);
            self::assertSame('2031-01-06T15:00:00.800162Z', $recovered['confirmed_at']);
            self::assertSame($recovered['confirmed_at'], $recovered['recovery_check']['at']);
            self::assertSame('UNCONFIRMED', $recovered['closed']['check']['state']);
            $clock = $sameDay;
            self::assertSame('ALREADY_ISSUED', $publish()['state']);
            self::assertSame([
                'aut017-requests-file', 'aut017-requests-file', 'aut017-queue-file', 'aut017-queue-file',
            ], $patches);
            self::assertSame($sent['aut017-queue-file'][0], $remote['aut017-queue-file']);
            self::assertSame($sent['aut017-requests-file'][0], $remote['aut017-requests-file']);
            self::assertSame('ABANDONED', $job($dayA)['status']);
            self::assertSame('ABANDONED', $job($dayZ)['status']);
            self::assertStringContainsString('aut017_settings', $job($pending)['issued_conditions']);
            self::assertStringContainsString('aut017_edition_disabled', $job($disabled)['issued_conditions']);
            self::assertStringContainsString('aut017_limit', $job($excess)['issued_conditions']);
            self::assertNull($job($past)['issued_conditions']);
            self::assertSame(0, (int)$db->execute('SELECT COUNT(*) FROM aut_job_attempts')->fetchColumn(0));

            $this->verifyAut017Files($remote, $date);
            $prior = $job($dayA);
            $updated['formats'][0]['weight'] = 4;
            $save(['format' => 'certification-catalog-2', 'certification_code' => 'a017-sky-observation',
                'aut_production' => [$updated]]);
            self::assertSame('ALREADY_ISSUED', $publish()['state']);
            self::assertSame($prior, $job($dayA));
            $priorZip = hash('sha256', $remote['aut017-requests-file']);
            $versions['aut017-requests-file']++;
            $versions['aut017-queue-file']++;
            $clock = $clock->modify('+1 day');
            self::assertNull((new AutProduction($db))->priorIssuingDay($nextDate));
            self::assertSame('ISSUED', $publish()['state']);
            self::assertSame('ISSUED', $job($nextJob)['status']);
            self::assertSame(['aut017-requests-file', 'aut017-queue-file'], array_slice($patches, 4));
            self::assertSame($nextDate, json_decode($remote['aut017-queue-file'], true)['production_date']);
            self::assertSame($priorZip, hash_file('sha256', $this->work . '/aut017-' . $priorZip . '.zip'));
            $this->write($this->work . '/next-day.zip', $remote['aut017-requests-file']);
            $archive = new ZipArchive();
            self::assertTrue($archive->open($this->work . '/next-day.zip', ZipArchive::CHECKCONS));
            $this->write($this->work . '/next-support.zip', $archive->getFromName('support.zip'));
            $archive->close();
            self::assertTrue($archive->open($this->work . '/next-support.zip', ZipArchive::CHECKCONS));
            $comparison = json_decode($archive->getFromName(SupportArchive::COMPARISON), true, flags: JSON_THROW_ON_ERROR);
            $archive->close();
            self::assertSame([11, 6], array_map(count(...), array_column($comparison['incomplete'], 'unconfirmed')));
            $clock = $clock->modify('+1 day');
            self::assertSame('IDLE', $publish()['state']);
            self::assertSame($nextDate, json_decode($remote['aut017-queue-file'], true)['production_date']);
        } finally {
            $system(['enabled' => 0, 'skill_version' => null, 'quality_rule_version' => null]);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAut017ReceivesDraftsWithTheIssuedRevision(bool $grouped): void
    {
        $db = $this->database(interruptCommit: true);
        $cliRoot = $grouped ? $this->prepareReceiptCli() : null;
        $clock = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
        $date = $clock->format('Y-m-d');
        $worker = 'worker@example.test';
        $this->profile([
            'aut017_enabled' => '1', 'registration_enabled' => '1', 'aut017_submitter_email' => $worker,
            'aut017_queue_file_id' => 'aut017-queue-file', 'aut017_requests_file_id' => 'aut017-requests-file',
            'max_attempts' => '1', 'aut018_request_enabled' => $grouped ? '1' : '0',
        ]);
        $settings = DriveSettings::load($this->private, 'staging');
        $run = new DriveRun($this->private, 'staging');
        $password = 'Isolated AUT-017 intake password!';
        $login = 'aut017-intake-' . bin2hex(random_bytes(5));
        $db->execute(
            "INSERT INTO admins(login_id,password_hash,role,status,password_changed_at,created,modified)
            VALUES (?,?,'OWNER','ACTIVE',UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())",
            [$login, AdminPassword::hash($password)],
        );
        $token = (new AdminAuth($db))->login($login, $password);
        $template = (string)file_get_contents(ROOT . '/resources/catalog/certification-catalog-2.create.example.json');
        $catalog = new CatalogImport($db);
        $save = static function (array $doc) use ($catalog, $password, $token): void {
            $doc['request_id'] = Text::uuid();
            $json = json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $preview = $catalog->dryRun($token, $json);
            self::assertSame(200, $preview['status'], json_encode($preview));
            $catalog->confirm($token, $json, $preview['confirmation'], $password, 'correction');
        };
        $jobs = [];
        $cases = $grouped ? ['g017-' => 3] : [
            'k017-' => 11, 'm017-' => 5, 'n017-' => 1, 'p017-' => 1, 'q017-' => 1, 'r017-' => 3,
        ];
        foreach ($cases as $prefix => $n) {
            $doc = json_decode(str_replace('example-', $prefix, $template), true, flags: JSON_THROW_ON_ERROR);
            if ($prefix === 'k017-' || $prefix === 'm017-') {
                $doc['sources'][0] += [
                    'public_url' => $prefix === 'k017-' ? 'https://example.com/public-reference' : $doc['sources'][0]['url'],
                    'link_conditions' => '架空の掲載条件', 'link_basis' => '掲載先を隔離試験で確認',
                ];
            }
            if ($grouped) {
                $doc['aut_production'][0]['question_groups'] = ['percentage' => 67, 'sizes' => [2]];
                foreach ($doc['aut_production'][0]['formats'] as &$format) {
                    $format['media'] = Aut017Media::REQUIRED;
                }
                unset($format);
            }
            if ($prefix === 'm017-') {
                for ($format = 0; $format < 4; $format++) {
                    $doc['aut_production'][0]['formats'][$format]['media'] = Aut017Media::REQUIRED;
                }
                $doc['aut_production'][0]['official_references'][0] = array_replace(
                    $doc['aut_production'][0]['official_references'][0],
                    ['status' => 'PUBLISHED', 'verification_mode' => 'ALL', 'usage_terms' => '隔離試験の公式問題参照'],
                );
            }
            $save($doc);
            $profile = (int)$db->execute('SELECT p.id FROM aut_profiles p JOIN exam_versions e
                ON e.id=p.exam_version_id WHERE e.code=?', [$prefix . '2026'])->fetchColumn(0);
            $db->update('aut_profiles', ['enabled' => 1], ['id' => $profile]);
            $uuid = Text::uuid();
            $jobs[$uuid] = $prefix;
            $db->insert('aut_jobs', [
                'request_uuid' => $uuid, 'reservation_group_uuid' => $uuid, 'profile_id' => $profile,
                'scheduled_on' => $date, 'question_count' => $n, 'status' => 'RESERVED',
            ]);
        }
        $system = static fn(array $fields) => $db->update('aut_system_settings', $fields, ['id' => 1]);
        $system(['enabled' => 1, 'skill_version' => str_repeat('d', 40), 'quality_rule_version' => AutQualityRule::BATCH]);
        $remote = ['aut017-requests-file' => '', 'aut017-queue-file' => ''];
        $queueVersion = '5';
        $zipVersion = '1';
        $zipReads = $zipWrites = 0;
        $listings = $resultReads = 0;
        $unconfirmed = false;
        $loseReadback = $grouped;
        $submissions = $metadata = $listing = [];
        $this->override = function (RequestInterface $request) use (
            $db,
            &$remote,
            &$queueVersion,
            &$zipVersion,
            &$zipReads,
            &$zipWrites,
            &$unconfirmed,
            &$loseReadback,
            &$listings,
            &$resultReads,
            $grouped,
            &$submissions,
            &$metadata,
            &$listing,
        ): ?array {
            self::assertFalse($db->inTransaction());
            self::assertStringNotContainsString('sheets.googleapis.com', (string)$request->getUri());
            $path = $request->getUri()->getPath();
            $id = basename($path);
            parse_str($request->getUri()->getQuery(), $query);
            if ($path === '/drive/v3/files') {
                $listings++;
                if ($grouped) {
                    self::assertMatchesRegularExpression("/name = 'aut018-[a-f0-9-]{36}-result\\.zip'/", $query['q']);

                    // Also return unrelated metadata to exercise the exact-name guard.
                    return [200, ['files' => array_values($listing)]];
                }
                $visible = $listing;
                $pages = array_chunk(array_values($visible), 2);
                $page = (int)($query['pageToken'] ?? 0);

                return [200, ['files' => $pages[$page] ?? []]
                    + (isset($pages[$page + 1]) ? ['nextPageToken' => (string)($page + 1)] : [])];
            }
            if (isset($metadata[$id])) {
                self::assertSame('GET', $request->getMethod());

                if ($grouped && ($query['alt'] ?? null) === 'media') {
                    $resultReads++;
                }

                return [200, ($query['alt'] ?? null) === 'media' ? $submissions[$id] : $metadata[$id]];
            }
            if (!isset($remote[$id])) {
                return null;
            }
            $isZip = $id === 'aut017-requests-file';
            self::assertTrue(!$grouped || $isZip, 'The single request must never contact the fixed queue.');
            if ($request->getMethod() === 'PATCH') {
                $remote[$id] = (string)$request->getBody();
                if ($isZip) {
                    $zipWrites++;
                    $zipVersion = (string)((int)$zipVersion + 1);
                    $unconfirmed = $loseReadback;
                    $loseReadback = false;
                } else {
                    self::assertSame('5', $queueVersion);
                    $queueVersion = '6';
                }

                return [200, '{}'];
            }
            if (($grouped && $unconfirmed && $zipVersion !== '1') || (!$isZip && $queueVersion === '6')) {
                // The upload reached Drive, but the server cannot read it back yet.
                return [503, ''];
            }
            if (($query['alt'] ?? null) === 'media') {
                if ($isZip) {
                    $zipReads++;
                }

                return [200, $remote[$id]];
            }

            return [200, [
                'id' => $id, 'trashed' => false, 'parents' => ['support-folder'],
                'name' => $isZip ? 'aut017-requests.zip' : 'aut017-queue.json',
                'mimeType' => $isZip ? DriveSettings::ZIP : DriveSettings::JSON,
                'version' => $isZip ? $zipVersion : $queueVersion, 'size' => (string)strlen($remote[$id]),
                'sha256Checksum' => hash('sha256', $remote[$id]),
                'properties' => ['workbooks_environment' => 'staging'],
            ]];
        };
        $priorMediaRoot = getenv('QUESTION_MEDIA_ROOT');
        $mediaRoot = $this->private . '/intake-test-media';
        putenv('QUESTION_MEDIA_ROOT=' . $mediaRoot);
        // Each dataset has its own mock fixed files and therefore its own logical day.
        $excluded = $grouped ? array_column($db->execute(
            'SELECT id FROM aut_jobs WHERE scheduled_on=? AND request_uuid<>?',
            [$date, array_key_first($jobs)],
        )->fetchAll('assoc'), 'id') : [];
        $fixtureDay = (new DateTimeImmutable($date))->modify('+366 days')->format('Y-m-d');
        try {
            foreach ($excluded as $id) {
                $db->update('aut_jobs', ['scheduled_on' => $fixtureDay], ['id' => $id]);
            }
            $comparisonImage = $grouped ? null : $this->seedRegisteredComparisonImage($db, $template);
            $publication = new Aut017Publication(
                $this->private,
                $settings,
                $run,
                $db,
                $this->client(...),
                deployed: static fn(): string => str_repeat('d', 40),
            );
            $first = array_key_first($jobs);
            if ($grouped) {
                $profileId = (int)$db->execute('SELECT profile_id FROM aut_jobs WHERE request_uuid=?', [$first])->fetchColumn(0);
                $db->update('aut_jobs', ['scheduled_on' => $fixtureDay], ['request_uuid' => $first]);
                self::assertSame('IDLE', $run->exclusive($publication->publish(...))['state']);
                self::assertSame([0, 0], [$zipReads, $zipWrites]);
                $db->update('aut_jobs', ['scheduled_on' => $date], ['request_uuid' => $first]);
                $duplicate = Text::uuid();
                $db->insert('aut_jobs', [
                    'request_uuid' => $duplicate, 'reservation_group_uuid' => $duplicate, 'profile_id' => $profileId,
                    'scheduled_on' => $date, 'question_count' => 3, 'status' => 'RESERVED',
                ]);
                $this->failure('aut017_duplicate', fn() => $run->exclusive($publication->publish(...)));
                self::assertSame(2, (int)$db->execute(
                    "SELECT COUNT(*) FROM aut_jobs WHERE request_uuid IN (?,?) AND status='RESERVED'",
                    [$first, $duplicate],
                )->fetchColumn(0));
                $this->failure('aut017_normal_reserved', fn() => $run->exclusive(
                    fn() => $publication->publishAdHoc(Text::uuid(), $profileId, 1),
                ));
                self::assertSame([0, 0], [$zipReads, $zipWrites]);
                $db->update('aut_jobs', ['status' => 'CANCELLED'], ['request_uuid' => $duplicate]);
                $stop = $this->private . '/write-window';
                $this->write($stop, '');
                try {
                    $this->failure('maintenance', fn() => $run->exclusive($publication->publish(...)));
                    self::assertSame([0, 0], [$zipReads, $zipWrites]);
                } finally {
                    unlink($stop);
                }
            }
            try {
                $run->exclusive($publication->publish(...));
                self::fail('Expected the publication read-back to be unavailable.');
            } catch (DriveFailure $failure) {
                self::assertTrue($failure->updateUnconfirmed, $failure->category);
            }
            $queuePath = $this->work . '/intake-queue.json';
            $dayPath = $this->work . '/intake-day.zip';
            $output = $this->work . '/intake';
            $this->write($dayPath, $remote['aut017-requests-file']);
            if ($grouped) {
                self::assertSame([1, 1], [$zipReads, $zipWrites]);
                self::assertSame('', $remote['aut017-queue-file']);
                $this->runProducer(['single-intake', $dayPath, $output, $zipVersion, 'grouped']);
                // Work observes version 2 before the server confirms the same bytes at version 3.
                $unconfirmed = false;
                $zipVersion = '3';
                self::assertSame('ISSUED', $run->exclusive(fn(): array => $publication->recover($first, $date))['state']);
                self::assertSame([2, 1], [$zipReads, $zipWrites]);
                self::assertSame('ALREADY_ISSUED', $run->exclusive($publication->publish(...))['state']);
                self::assertSame([2, 1], [$zipReads, $zipWrites]);
                $this->failure('aut017_prior_pending', fn() => $run->exclusive(
                    fn() => $publication->publishAdHoc(Text::uuid(), $profileId, 1),
                ));
            } else {
                self::assertSame('6', $queueVersion);
                $this->write($queuePath, $remote['aut017-queue-file']);
                $this->runProducer(['intake', $queuePath, $dayPath, $output, 'mixed', $queueVersion]);
                $queueVersion = '7';
                self::assertSame('ISSUED', $run->exclusive(fn(): array => $publication->publish(retryOnly: true))['state']);
                self::assertSame(file_get_contents($queuePath), $remote['aut017-queue-file']);
            }
            if ($grouped) {
                $mockSubmissions = static function (string $directory) use (
                    &$metadata,
                    &$submissions,
                    &$listing,
                    $worker,
                ): void {
                    foreach (json_decode((string)file_get_contents($directory . '/metadata.json'), true) as $file) {
                        $id = $file['id'];
                        $file['size'] = (string)$file['size'];
                        $metadata[$id] = $file + ['owners' => [['emailAddress' => $worker]],
                            'lastModifyingUser' => ['emailAddress' => $worker]];
                        $submissions[$id] = (string)file_get_contents($directory . '/' . $file['name']);
                        $listing[$id] = $metadata[$id];
                    }
                };
                putenv('APP_ENV=staging');
                $exitCodes = [];
                $receive = function (
                    string $case,
                    bool $unavailable = false,
                ) use (
                    $cliRoot,
                    &$listing,
                    &$metadata,
                    &$submissions,
                    &$listings,
                    &$resultReads,
                    &$exitCodes,
                ): array {
                    [$exitCodes[$case], $result, $traffic] = $this->receiveCli($cliRoot, [
                        'listing' => array_values($listing), 'metadata' => $metadata,
                        'bytes' => array_map(base64_encode(...), $submissions), 'unavailable' => $unavailable,
                    ]);
                    $listings += $traffic['list'] ?? 0;
                    $resultReads += $traffic['media'] ?? 0;

                    return $result['results'];
                };
                $foreign = Text::uuid();
                $listing['foreign'] = ['name' => "aut018-$foreign-result.zip", 'id' => 'foreign'];
                self::assertSame('aut018_result_pending', $receive('unsubmitted')[0]['error']);
                self::assertSame([1, 0], [$listings, $resultReads]);
                $mockSubmissions($output);
                $originalFile = reset($metadata);
                $listing['competing'] = ['id' => 'competing'] + $originalFile;
                self::assertSame('aut017_duplicate_submission', $receive('conflict')[0]['error']);
                self::assertSame([2, 0], [$listings, $resultReads]);
                unset($listing['competing']);
                $resultId = $originalFile['id'];
                $originalPath = $output . '/' . $originalFile['name'];
                $different = $this->work . '/different-issue.zip';
                self::assertTrue(copy($originalPath, $different));
                $archive = new ZipArchive();
                self::assertTrue($archive->open($different));
                $manifest = json_decode($archive->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
                $manifest['binding']['originals']['request_zip']['sha256'] = str_repeat('e', 64);
                self::assertTrue($archive->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)));
                self::assertTrue($archive->close());
                $submissions[$resultId] = (string)file_get_contents($different);
                $listing[$resultId] = $metadata[$resultId] = [
                    'size' => (string)strlen($submissions[$resultId]),
                    'sha256Checksum' => hash('sha256', $submissions[$resultId]),
                ] + $originalFile;
                self::assertSame('aut017_issue_mismatch', $receive('issue mismatch')[0]['error']);
                $visible = $listing;
                unset($listing[$resultId]);
                $missingAfterMismatch = $receive('missing after mismatch')[0]['error'];
                self::assertSame('transport', $receive('transport', unavailable: true)[0]['error']);
                $listing = $visible;
                $mockSubmissions($output);
                $this->checkGroupedIntake($db, $settings, $run, $output, $first, $token, $password, $mediaRoot);
                self::assertSame([7, 3], [$listings, $resultReads], 'Mismatch, DB rollback and successful retry.');
                self::assertSame('COMPLETED', $db->execute(
                    'SELECT status FROM aut_jobs WHERE request_uuid=?',
                    [$first],
                )->fetchColumn(0));
                $next = Text::uuid();
                $original = $remote['aut017-requests-file'];
                $remote['aut017-requests-file'] .= 'foreign bytes';
                $this->failure('aut017_distribution_unconfirmed', fn() => $run->exclusive(
                    fn() => $publication->publishAdHoc($next, $profileId, 1),
                ));
                self::assertSame(1, $zipWrites);
                $remote['aut017-requests-file'] = $original;
                $issued = $run->exclusive(fn(): array => $publication->publishAdHoc($next, $profileId, 1));
                self::assertSame(['ISSUED', 1, 'ad_hoc'], [$issued['state'], $issued['issued'], $issued['publication_kind']]);
                self::assertSame([5, 2], [$zipReads, $zipWrites]);
                $this->write($this->work . '/single-extra.zip', $remote['aut017-requests-file']);
                $extra = $this->work . '/extra';
                $this->runProducer(['single-intake', $this->work . '/single-extra.zip', $extra, $zipVersion, 'all-held']);
                $mockSubmissions($extra);
                [$beforeList, $beforeRead] = [$listings, $resultReads];
                $received = $receive('zero passed');
                self::assertSame([$next], array_column($received, 'request_id'));
                self::assertSame('COMPLETED_ZERO', $received[0]['job_state'], json_encode($received));

                self::assertSame([$beforeList + 1, $beforeRead + 1], [$listings, $resultReads]);

                $partial = Text::uuid();
                $issuePartial = $run->exclusive(fn() => $publication->publishAdHoc($partial, $profileId, 3));
                self::assertSame('ISSUED', $issuePartial['state']);
                $partialPath = $this->work . '/single-partial.zip';
                $this->write($partialPath, $remote['aut017-requests-file']);
                $partialOutput = $this->work . '/partial';
                $this->runProducer(['single-intake', $partialPath, $partialOutput, $zipVersion, 'partial']);
                $mockSubmissions($partialOutput);
                $received = $receive('partial');
                self::assertSame([$partial], array_column($received, 'request_id'));
                self::assertSame('PARTIALLY_COMPLETED', $received[0]['job_state'], json_encode($received));
                self::assertSame(1, $received[0]['counts']['registered']);
                $preserved = Aut017Preservation::inspect($db, $this->work, 'staging');
                self::assertArrayNotHasKey(
                    $first,
                    $preserved['unconfirmed'],
                    json_encode($preserved['unconfirmed'][$first] ?? []),
                );
                self::assertArrayNotHasKey(
                    $next,
                    $preserved['unconfirmed'],
                    json_encode($preserved['unconfirmed'][$next] ?? []),
                );

                $rollover = Text::uuid();
                try {
                    $loseReadback = true;
                    $run->exclusive(fn() => $publication->publishAdHoc($rollover, source: $partial));
                    self::fail('Expected read-back failure before midnight.');
                } catch (DriveFailure $failure) {
                    self::assertTrue($failure->updateUnconfirmed, $failure->category);
                }
                $unconfirmed = false;
                $tomorrow = new Aut017Publication(
                    $this->private,
                    $settings,
                    $run,
                    $db,
                    $this->client(...),
                    clock: static fn(): DateTimeImmutable => $clock->modify('+1 day'),
                );
                self::assertSame('BLOCKED', $run->exclusive($tomorrow->publish(...))['state']);
                self::assertSame('CONFIRMED', $run->exclusive($tomorrow->reconcilePast(...))['state']);
                self::assertSame(4, $zipWrites);
                self::assertSame(2, (int)$db->execute(
                    'SELECT question_count FROM aut_jobs WHERE request_uuid=?',
                    [$rollover],
                )->fetchColumn(0));
                $rolloverPath = $this->work . '/single-rollover.zip';
                $this->write($rolloverPath, $remote['aut017-requests-file']);
                $rolloverOutput = $this->work . '/rollover';
                $this->runProducer(['single-intake', $rolloverPath, $rolloverOutput, $zipVersion, 'all-held']);
                // Put the waiting check and OWNER disposition on the far side of the JST day boundary.
                $rolloverJob = ['request_uuid' => $rollover];
                $db->update('aut_jobs', ['scheduled_on' => $clock->modify('-1 day')->format('Y-m-d')], $rolloverJob);
                $notArrived = $receive('past unsubmitted');
                self::assertSame([$rollover], array_column($notArrived, 'request_id'));
                self::assertSame('aut018_result_pending', $notArrived[0]['error']);
                $closeId = $db->execute('SELECT id FROM aut_jobs WHERE request_uuid=?', [$rollover])->fetchColumn(0);
                $db->transactional(fn() => (new AutProduction($db))->apply(
                    'close',
                    ['job' => (string)$closeId, 'reason' => '隔離試験の未提出'],
                ));
                // Retain the real publication order for the next fixture using this mock fixed ZIP.
                $db->update('aut_jobs', ['scheduled_on' => $date], $rolloverJob);
                $mockSubmissions($rolloverOutput);
                [$beforeList, $beforeRead] = [$listings, $resultReads];
                self::assertSame([], $receive('closed late submission'));
                self::assertSame([$beforeList, $beforeRead], [$listings, $resultReads]);

                $issue = function (
                    int $profile,
                    int $count,
                    string $mode,
                ) use (
                    $publication,
                    $run,
                    &$remote,
                    &$zipVersion,
                    $mockSubmissions,
                ): string {
                    $uuid = Text::uuid();
                    $issued = $run->exclusive(fn(): array => $publication->publishAdHoc($uuid, $profile, $count));
                    self::assertSame('ISSUED', $issued['state']);
                    $path = $this->work . "/single-$mode.zip";
                    $this->write($path, $remote['aut017-requests-file']);
                    $output = $this->work . "/single-$mode";
                    $this->runProducer(['single-intake', $path, $output, $zipVersion, $mode]);
                    $mockSubmissions($output);

                    return $uuid;
                };
                $hold = $issue($profileId, 1, 'hold');
                $receipt = $receive('batch hold')[0];
                self::assertSame([$hold, 'FAILED', 'aut017_batch_hold', 0], [
                    $receipt['request_id'], $receipt['job_state'], $receipt['error'], $receipt['counts']['registered'],
                ], json_encode($receipt));
                self::assertGreaterThan(0, $receipt['counts']['produced']);
                self::assertTrue($receipt['artifacts']['verified']);

                $doc = json_decode(str_replace('example-', 'full017-', $template), true, flags: JSON_THROW_ON_ERROR);
                $doc['aut_production'][0]['allocations'][0]['learning_goal'] = '隔離試験で50種類の観測記号を照合する。';
                $url = $doc['sources'][0]['url'];
                $doc['aut_production'][0]['official_references'][0] = array_replace(
                    $doc['aut_production'][0]['official_references'][0],
                    [
                        'status' => 'PUBLISHED', 'usage_terms' => '隔離fixtureの原文は保存しない',
                        'verification_mode' => 'ALL',
                        'viewing_plan' => [
                            'entry_location' => '隔離公開索引',
                            'item_count' => 2,
                            'items' => [
                                'official-Q1' => ['url' => $url, 'location' => 'p.1 Q1', 'view' => 'TEXT'],
                                'official-Q2' => ['url' => $url, 'location' => 'p.2 Q2', 'view' => 'TEXT_AND_IMAGE'],
                            ],
                        ],
                    ],
                );
                $save($doc);
                $textProfile = (int)$db->execute('SELECT p.id FROM aut_profiles p JOIN exam_versions e
                    ON e.id=p.exam_version_id WHERE e.code=?', ['full017-2026'])->fetchColumn(0);
                $db->update('aut_profiles', ['enabled' => 1], ['id' => $textProfile]);
                $system(['daily_question_limit' => 100]);
                $full = $issue($textProfile, 50, 'full');
                $db->execute("CREATE TRIGGER fixture_aut018_receipt_failure BEFORE INSERT ON aut_registration_results
                    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Fixture receipt failure'");
                try {
                    self::assertSame('database_retry', $receive('registration error')[0]['error']);
                    $rolledBack = $db->execute(
                        'SELECT status,registration_result_id FROM aut_jobs WHERE request_uuid=?',
                        [$full],
                    )->fetch('assoc');
                    self::assertSame(['status' => 'ISSUED', 'registration_result_id' => null], $rolledBack);
                } finally {
                    $db->execute('DROP TRIGGER fixture_aut018_receipt_failure');
                }
                [$beforeList, $beforeRead] = [$listings, $resultReads];
                $receipt = $receive('registered')[0];
                self::assertSame([$full, 'COMPLETED', 50], [
                    $receipt['request_id'], $receipt['job_state'], $receipt['counts']['registered'],
                ], json_encode($receipt));
                self::assertSame([$beforeList + 1, $beforeRead + 1], [$listings, $resultReads]);
                self::assertArrayHasKey("$rollover-1", $listing);
                self::assertSame('ABANDONED', $db->execute(
                    'SELECT status FROM aut_jobs WHERE request_uuid=?',
                    [$rollover],
                )->fetchColumn(0));

                $candidate = json_decode(str_replace('full017-', 'related017-', json_encode(
                    $doc,
                    JSON_THROW_ON_ERROR,
                )), true, flags: JSON_THROW_ON_ERROR);
                $candidate['aut_production'][0]['official_references'][0] = array_replace(
                    $candidate['aut_production'][0]['official_references'][0],
                    ['verification_mode' => 'RELATED_CANDIDATES', 'viewing_plan' => [
                        'entry_location' => '隔離公開索引',
                        'searches' => [[
                            'url' => $url, 'location' => 'p.1 Q1', 'query' => '観測記号', 'view' => 'TEXT_AND_IMAGE',
                        ]],
                    ]],
                );
                $save($candidate);
                $candidateProfile = (int)$db->execute('SELECT p.id FROM aut_profiles p JOIN exam_versions e
                    ON e.id=p.exam_version_id WHERE e.code=?', ['related017-2026'])->fetchColumn(0);
                $db->update('aut_profiles', ['enabled' => 1], ['id' => $candidateProfile]);
                $related = $issue($candidateProfile, 10, 'related');
                $receipt = $receive('candidate search registered')[0];
                self::assertSame([$related, 'COMPLETED', 10], [
                    $receipt['request_id'], $receipt['job_state'], $receipt['counts']['registered'],
                ], json_encode($receipt));

                $corrupt = $issue($textProfile, 1, 'corrupt');
                $fileId = "$corrupt-1";
                $submissions[$fileId] = 'damaged ZIP';
                $listing[$fileId] = $metadata[$fileId] = [
                    'size' => (string)strlen($submissions[$fileId]),
                    'sha256Checksum' => hash('sha256', $submissions[$fileId]),
                ] + $metadata[$fileId];
                $rejected = $receive('corrupt ZIP')[0];
                self::assertSame([$corrupt, 'FAILED', 'aut017_zip', 0], [
                    $rejected['request_id'], $rejected['job_state'], $rejected['error'], $rejected['counts']['registered'],
                ]);
                self::assertSame([], $receive('already finalized'));
                self::assertSame([
                    'unsubmitted' => 0, 'conflict' => 1, 'issue mismatch' => 1,
                    'missing after mismatch' => 1, 'transport' => 1, 'zero passed' => 0, 'partial' => 0,
                    'past unsubmitted' => 0, 'closed late submission' => 0, 'batch hold' => 1,
                    'registration error' => 1, 'registered' => 0, 'candidate search registered' => 0,
                    'corrupt ZIP' => 1, 'already finalized' => 0,
                ], $exitCodes);
                self::assertSame('aut017_issue_mismatch', $missingAfterMismatch);

                return;
            }
            $this->rejectAlteredOriginals($db, $settings, $output, $first);
            $this->addNewComparisonCandidate($db, $output, (string)array_search('q017-', $jobs, true));
            $db->execute("UPDATE sources SET url='https://example.com/changed' WHERE code='p017-sky-syllabus'");
            $simulated = $this->work . '/simulated';
            $this->runProducer(['intake', $queuePath, $dayPath, $simulated, 'simulated', $queueVersion]);
            foreach (json_decode((string)file_get_contents($output . '/metadata.json'), true) as $file) {
                $id = $file['id'];
                $file['size'] = (string)$file['size'];
                $metadata[$id] = $file + ['owners' => [['emailAddress' => $worker]],
                    'lastModifyingUser' => ['emailAddress' => $worker]];
                $submissions[$id] = (string)file_get_contents($output . '/' . $file['name']);
            }
            $simulatedUuid = array_search('r017-', $jobs, true);
            foreach (json_decode((string)file_get_contents($simulated . '/metadata.json'), true) as $file) {
                if (!str_contains($file['name'], $simulatedUuid) || !str_ends_with($file['name'], '-evidence.zip')) {
                    continue;
                }
                $id = 'simulated-evidence';
                $file['id'] = $id;
                $file['size'] = (string)$file['size'];
                $metadata[$id] = $file + ['owners' => [['emailAddress' => $worker]],
                    'lastModifyingUser' => ['emailAddress' => $worker]];
                $submissions[$id] = (string)file_get_contents($simulated . '/' . $file['name']);
            }
            foreach ($metadata as $id => $file) {
                if ($id !== 'simulated-evidence' && str_contains($file['name'], $simulatedUuid)) {
                    unset($metadata[$id], $submissions[$id]);
                }
            }
            $receive = fn(): array => $run->exclusive(fn(): array => (new Aut017Intake($this->private, $settings, $run, $db, $this->client()))->receive()['results']);
            $listing = ['fixture-1' => $metadata['fixture-1']];
            $run->exclusive(fn() => $this->failure('busy', $receive));
            $partial = $receive()[0];
            self::assertSame('RECEIPT_PENDING', $partial['state']);
            self::assertSame('aut017_evidence_pending', $partial['error'], json_encode($partial));
            $listing['fixture-2'] = ['size' => (string)(self::LIMIT + 1)] + $metadata['fixture-2'];
            $oversize = $receive()[0];
            self::assertSame('capacity', $oversize['error']);
            $waiting = $db->execute('SELECT issued_conditions FROM aut_jobs WHERE request_uuid=?', [$first])->fetchColumn(0);
            $conditions = json_decode($waiting, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['completion'], array_keys($conditions['receipt_waiting']));
            $listing = ['fixture-2' => $metadata['fixture-2']];
            self::assertSame('aut017_completion_pending', $receive()[0]['error']);
            $listing = array_intersect_key($metadata, ['fixture-1' => true, 'fixture-2' => true]);
            $original = $submissions['fixture-1'];
            $submissions['fixture-1'] = 'X' . substr($original, 1);
            self::assertSame('integrity', $receive()[0]['error']);
            $submissions['fixture-1'] = $original;
            $unissued = Text::uuid();
            $listing = ['unknown' => ['id' => 'unknown', 'name' => "aut017-$unissued-evidence.zip"] + $metadata['fixture-2']];
            self::assertSame('aut017_unissued', $receive()[0]['error']);
            $listing = ['fixture-2' => ['properties' => ['workbooks_environment' => 'production']] + $metadata['fixture-2']];
            self::assertSame('environment', $receive()[0]['error']);

            self::assertSame(0, (int)$db->execute('SELECT COUNT(*) FROM aut_job_attempts')->fetchColumn(0));

            $updated = json_decode(str_replace('example-', 'k017-', $template), true)['aut_production'][0];
            $updated['formats'][0]['weight'] = 8;
            $save(['format' => 'certification-catalog-2', 'certification_code' => 'k017-sky-observation',
                'aut_production' => [$updated]]);
            $system(['skill_version' => str_repeat('e', 40)]);
            $listing = array_intersect_key($metadata, ['fixture-1' => true, 'fixture-2' => true]);
            $listing['duplicate'] = ['id' => 'duplicate'] + $metadata['fixture-1'];
            $onlyDuplicate = $receive();
            self::assertContains('aut017_duplicate_submission', array_column($onlyDuplicate, 'error'), json_encode($onlyDuplicate));
            unset($listing['duplicate']);
            // Completion bytes are unchanged since the producer recorded its upload receipt.
            $metadata['fixture-1']['version'] = '2';
            $listing['fixture-1']['version'] = '2';
            $db->interruption = 'before';
            self::assertSame('database_retry', $receive()[0]['error']);
            self::assertSame(0, (int)$db->execute('SELECT COUNT(*) FROM aut_job_attempts')->fetchColumn(0));
            $db->interruption = 'after';
            $lostCommit = $receive()[0];
            self::assertSame(11, $lostCommit['counts']['registered'], json_encode($lostCommit));
            $metadata['fixture-1']['version'] = '3';
            $listing['fixture-1']['version'] = '3';
            self::assertSame($lostCommit, $receive()[0]);
            self::assertSame(1, (int)$db->execute('SELECT COUNT(*) FROM aut_job_attempts')->fetchColumn(0));
            $mediaUuid = (string)array_search('m017-', $jobs, true);
            $this->rejectAlteredMedia($db, $settings, $output, $mediaUuid, $comparisonImage);
            $listing = array_filter($metadata, static fn(array $file): bool => str_contains($file['name'], $mediaUuid));
            $mediaBefore = (int)$db->execute('SELECT COUNT(*) FROM media_assets')->fetchColumn(0);
            $db->interruption = 'before';
            self::assertSame('database_retry', $receive()[0]['error']);
            self::assertSame($mediaBefore, (int)$db->execute('SELECT COUNT(*) FROM media_assets')->fetchColumn(0));
            self::assertSame(["$mediaRoot/images/import-$comparisonImage.png"], glob($mediaRoot . '/images/import-*'));
            $listing = $metadata;
            $results = $receive();
            self::assertSame([11, 4, 0, 0, 0, 0], array_column(array_column($results, 'counts'), 'registered'), json_encode($results));
            self::assertSame(
                ['COMPLETED', 'PARTIALLY_COMPLETED', 'COMPLETED_ZERO', 'COMPLETED_ZERO', 'COMPLETED_ZERO', 'FAILED'],
                array_column($results, 'job_state'),
                json_encode($results),
            );
            self::assertSame(1, $results[3]['counts']['passed']);
            self::assertSame(0, $results[3]['counts']['held']);
            self::assertSame(1, $results[3]['counts']['registration_held']);
            self::assertSame(['aut017_sources'], array_values($results[3]['errors']));
            self::assertSame(['aut017_current_duplicate'], array_values($results[4]['errors']));
            self::assertSame('aut017_simulated', $results[5]['error']);
            self::assertSame($results, $receive());
            $db->begin();
            try {
                $db->execute('UPDATE aut_jobs SET registration_result_id=NULL WHERE registration_result_id=?', [
                    $results[0]['result_id'],
                ]);
                $this->failure('aut017_restore_mismatch', fn() => (
                    new Aut017History($this->work)
                )->requireCommit($db, $results[0]['request_id'], 'staging'));
            } finally {
                $db->rollback(false);
            }
            $listing['fixture-1']['version'] = '1';
            self::assertSame('aut017_original_conflict', $receive()[0]['error']);
            $listing = $metadata;
            putenv('APP_ENV=staging');
            foreach ($results as $result) {
                $dashboard = (new AutPublication($db))->dashboard((int)$result['result_id'], PHP_INT_MAX, 1, true);
                self::assertNull($dashboard['issue']);
                self::assertSame($result['counts']['registered'], count($dashboard['candidates']), json_encode($dashboard['warnings']));
                if ($result['counts']['registered'] > 0) {
                    self::assertSame(['DRAFT'], array_values(array_unique(array_column($dashboard['rows'], 'status'))));
                }
            }
            $projection = (new Aut017History($this->work))->append(
                $db,
                ['rows' => [], 'registered_originals' => []],
                $clock->modify('+1 day')->format('Y-m-d'),
                'staging',
            );
            self::assertCount(15, $projection['registered_originals']);
            self::assertCount(4, $projection['rows']);
            $dashboard = (new AutPublication($db))->dashboard((int)$results[0]['result_id'], PHP_INT_MAX, 1, true);
            self::assertEqualsCanonicalizing(
                ['SINGLE/2', 'SINGLE/3', 'SINGLE/4', 'SINGLE/5', 'MULTIPLE/5'],
                array_values(array_unique(array_map(
                    static fn(array $row): string => $row['content']['question_type'] . '/' . count($row['content']['choices']),
                    $dashboard['rows'],
                ))),
            );
            $row = $dashboard['rows'][0];
            $version = $row['question_version_id'];
            $payload = ['result' => $results[0]['result_id'], 'selected' => [$version . ':' . $row['basis']['revision']],
                'parents' => [$version => '1']];
            $approve = static fn(string $secret) => (new AdminAuth($db))->importOperation(
                $token,
                'quality-aut-publish',
                static fn(int $admin) => (new Publication($db))->approveAut($payload, $admin),
                password: $secret,
                targetType: 'publication_event',
                ownerOnly: true,
            );
            try {
                $approve('incorrect');
                self::fail('OWNER reauthentication is required.');
            } catch (AdminDenied $error) {
                self::assertContains($error->getCode(), [401, 403]);
            }
            putenv('APP_ENV=dev004-isolated');
            try {
                $approve($password);
                self::fail('A receipt from another environment must not publish.');
            } catch (AdminDenied $error) {
                self::assertSame('公開先環境が一致しません。', $error->getMessage());
                self::assertSame(409, $error->getCode());
            }
            self::assertSame('DRAFT', $db->execute('SELECT status FROM question_versions WHERE id=?', [$version])->fetchColumn(0));
            putenv('APP_ENV=staging');
            $jobId = (int)$db->execute('SELECT id FROM aut_jobs WHERE registration_result_id=?', [
                $results[0]['result_id'],
            ])->fetchColumn(0);
            $decision = static fn(string $operation, ?string $secret, string $reason) => (new AdminAuth($db))->importOperation(
                $token,
                'aut-production-' . $operation,
                static fn(int $admin) => (new AutProduction($db))->apply($operation, [
                    'job' => (string)$jobId, 'reason' => $reason,
                ], $admin),
                password: $secret,
                targetType: 'aut_jobs',
                ownerOnly: true,
                reauthenticateOwner: $operation === 'release',
            );
            $decision('hold', null, '標本の根拠に重大な不備');
            $held = (new AutPublication($db))->dashboard((int)$results[0]['result_id'], PHP_INT_MAX, 1, true);
            self::assertSame('依頼の未公開問題を公開保留中です。', $held['issue']);
            self::assertSame([], $held['candidates']);
            try {
                $approve($password);
                self::fail('Held drafts must not publish via a stale selection.');
            } catch (AdminDenied $error) {
                self::assertSame(409, $error->getCode());
            }
            try {
                $decision('release', 'incorrect', '再確認済み');
                self::fail('Releasing a hold requires OWNER reauthentication.');
            } catch (AdminDenied $error) {
                self::assertContains($error->getCode(), [401, 403]);
            }
            $decision('release', $password, '再確認済み');
            self::assertSame(['aut-production-hold', 'aut-production-release'], array_column($db->execute(
                "SELECT action FROM admin_audit_logs WHERE target_type='aut_jobs' AND target_id=? AND result='OK'
                    AND action IN ('aut-production-hold','aut-production-release') ORDER BY id",
                [$jobId],
            )->fetchAll('assoc'), 'action'));
            $approved = $approve($password);
            self::assertNotEmpty($approved['group']);
            self::assertSame('PUBLISHED', $db->execute(
                'SELECT status FROM question_versions WHERE id=?',
                [$version],
            )->fetchColumn(0));
            $decision('hold', null, '公開後に残りの問題を確認');
            self::assertSame('PUBLISHED', $db->execute(
                'SELECT status FROM question_versions WHERE id=?',
                [$version],
            )->fetchColumn(0));
            $decision('release', $password, '残りの問題を確認済み');
            $this->checkMediaPublication($db, $token, $password, $results[1], $mediaRoot);

            foreach ([1, 2, 5] as $dayOffset => $index) {
                $source = $db->execute('SELECT id,profile_id,status FROM aut_jobs WHERE registration_result_id=?', [
                    $results[$index]['result_id'],
                ])->fetch('assoc');
                $future = AutProduction::today()->modify('+' . ($dayOffset + 2) . ' days')->format('Y-m-d');
                $reservation = $db->transactional(fn() => (new AutProduction($db))->apply('retry', [
                    'job' => (string)$source['id'], 'from' => $future, 'count' => '1', 'reservation' => Text::uuid(),
                ]));
                $duplicate = $db->execute('SELECT request_uuid,status FROM aut_jobs WHERE id=?', [
                    $reservation['id'],
                ])->fetch('assoc');
                self::assertSame('RESERVED', $duplicate['status']);
                self::assertNotSame($results[$index]['request_id'], $duplicate['request_uuid']);
                self::assertSame($source['status'], $db->execute('SELECT status FROM aut_jobs WHERE id=?', [
                    $source['id'],
                ])->fetchColumn(0));
            }
            $this->checkTerminalRecovery($db, $results[3], $results[4], $metadata, $listing, $receive, $date);
        } finally {
            foreach ($excluded as $id) {
                $db->update('aut_jobs', ['scheduled_on' => $date], ['id' => $id]);
            }
            putenv($priorMediaRoot === false ? 'QUESTION_MEDIA_ROOT' : 'QUESTION_MEDIA_ROOT=' . $priorMediaRoot);
            putenv('APP_ENV=dev004-isolated');
            $system(['enabled' => 0, 'daily_question_limit' => 50, 'skill_version' => null, 'quality_rule_version' => null]);
        }
    }

    /** Exercise actual issuance, byte-bound receipt, atomic group registration and S051 publication. */
    private function checkGroupedIntake(
        Connection $db,
        DriveSettings $settings,
        DriveRun $run,
        string $output,
        string $uuid,
        string $token,
        string $password,
        string $mediaRoot,
    ): void {
        putenv('APP_ENV=staging');
        $evidence = Aut017Archive::result("$output/aut018-$uuid-result.zip");
        self::assertSame(Aut017Archive::RESULT, $evidence['manifest']['format']);
        self::assertSame(3, $evidence['manifest']['counts']['PASS']);
        self::assertSame([], glob("$output/aut017-*.zip"));
        $binding = $evidence['manifest']['binding'];
        self::assertSame(Aut017Groups::RULE, $binding['quality_rule']);
        $job = $db->execute(
            'SELECT j.*,e.code AS exam_code,c.code AS cert_code,r.revision_no,r.approval_status,r.settings,
                LOWER(HEX(r.settings_hash)) AS settings_hash FROM aut_jobs j JOIN aut_profiles p ON p.id=j.profile_id
                JOIN aut_profile_revisions r ON r.id=j.issued_revision_id JOIN exam_versions e ON e.id=p.exam_version_id
                JOIN certifications c ON c.id=e.certification_id WHERE j.request_uuid=?',
            [$uuid],
        )->fetch('assoc');
        $issue = Aut017IssueOriginal::read($this->work, $settings, $db, $job, $binding);
        $verified = Aut017Evidence::verify($evidence, null, $issue, []);
        self::assertCount(3, $verified['verified'], json_encode($verified['errors']));
        $this->checkIssuedRightsContract($evidence, $issue, $output);
        $tampered = $evidence;
        $member = json_decode($evidence['files']['slots/2/1.json'], true, flags: JSON_THROW_ON_ERROR);
        $member['shared_material']['body'] .= '改変';
        $tampered['files']['slots/2/1.json'] = json_encode($member, JSON_THROW_ON_ERROR);
        $this->failure('aut017_shared_material', fn() => Aut017Evidence::verify($tampered, null, $issue, []));
        $image = $member['shared_material']['figures'][0]['asset']['file'];
        $tampered = $evidence;
        unset($tampered['files'][$image]);
        $this->failure('aut017_media_reference', fn() => Aut017Evidence::verify($tampered, null, $issue, []));
        $tampered = $evidence;
        $path = 'slots/2/2.json';
        $memberReview = json_decode($evidence['files'][$path], true, flags: JSON_THROW_ON_ERROR);
        $memberReview['review']['output']['checks'] = array_values(array_filter(
            $memberReview['review']['output']['checks'],
            static fn(array $check): bool => $check['check_code'] !== Aut017Groups::CHECK,
        ));
        $tampered['files'][$path] = json_encode($memberReview, JSON_THROW_ON_ERROR);
        $partial = Aut017Evidence::verify($tampered, null, $issue, []);
        self::assertSame([3], array_keys($partial['verified']));
        self::assertSame('aut017_group_held', $partial['errors'][1]);

        $receive = fn(): array => $run->exclusive(fn(): array => (
            new Aut017Intake($this->private, $settings, $run, $db, $this->client())
        )->receive()['results']);
        $db->interruption = 'before';
        self::assertSame('database_retry', $receive()[0]['error']);
        self::assertSame([], glob($mediaRoot . '/images/import-*'));
        self::assertSame(0, (int)$db->execute('SELECT COUNT(*) FROM question_group_versions')->fetchColumn(0));
        $result = $receive()[0];
        self::assertSame(3, $result['counts']['registered'], json_encode($result));
        self::assertTrue($result['groups']['g-1']['registered']);
        self::assertSame([], $receive());
        self::assertSame($uuid, $result['request_id']);
        self::assertEqualsCanonicalizing(['result', 'production', 'verified'], array_keys($result['artifacts']));
        $publication = new AutPublication($db);
        $dashboard = $publication->dashboard((int)$result['result_id'], PHP_INT_MAX, 1, true);
        self::assertCount(3, $dashboard['candidates'], json_encode(array_column($dashboard['rows'], 'blocked')));
        $groupRows = array_values(array_filter(
            $dashboard['rows'],
            static fn(array $row): bool => isset($row['review']['target']['group']),
        ));
        self::assertCount(2, $groupRows);
        $selected = array_map(
            static fn(array $row): string => $row['question_version_id'] . ':' . $row['basis']['revision'],
            $groupRows,
        );
        $parents = array_fill_keys(array_column($groupRows, 'question_version_id'), '1');
        $approve = fn(array $selection): array => (new AdminAuth($db))->importOperation(
            $token,
            'aut-approve',
            fn(int $admin): array => (new Publication($db))->approveAut([
                'result' => (string)$result['result_id'], 'selected' => $selection, 'parents' => $parents,
            ], $admin),
            password: $password,
            targetType: 'question_versions',
            ownerOnly: true,
            reauthenticateOwner: true,
        );
        try {
            $approve([$selected[0]]);
            self::fail('A partial group cannot be published.');
        } catch (AdminDenied $error) {
            self::assertSame(409, $error->getCode());
        }
        self::assertNotEmpty($approve($selected)['group']);
        self::assertSame('PUBLISHED', $db->execute('SELECT status FROM question_group_versions')->fetchColumn(0));
        foreach ($groupRows as $row) {
            (new ExplanationService($db))->requireReady((int)$row['question_version_id']);
        }
    }

    /**
     * @param array<string,mixed> $evidence
     * @param array<string,mixed> $issue
     */
    private function checkIssuedRightsContract(array $evidence, array $issue, string $output): void
    {
        $path = 'slots/2/2.json';
        $original = Aut017Archive::document($evidence['files'][$path]);
        $deliveries = Aut017Archive::document((string)file_get_contents("$output/review-inputs.json"));
        $delivery = $deliveries[$path];
        self::assertTrue(Aut017Quality::same(Aut017QualityContract::issue(), $issue['request']['quality_contract']));
        $write = static function (array $row, array $archive, string $path): array {
            $bytes = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $archive['files'][$path] = $bytes;
            $archive['manifest']['files'][$path] = ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];

            return $archive;
        };
        $rehash = static function (array $row, array $delivery, int $number): array {
            $hashes = [
                'input_sha256' => ImportPackage::digest(array_intersect_key(
                    $delivery,
                    ['scope' => true, 'input' => true],
                )),
                'target_sha256' => ImportPackage::digest($delivery['input']['items'][$number]),
            ];
            $row['review'] = $hashes + $row['review'];
            $key = isset($row['initial_comparison']) ? 'initial_comparison' : 'comparison';
            if (isset($row[$key]['event'])) {
                $row[$key]['event'] = $hashes + $row[$key]['event'];
            }

            return $row;
        };
        $strip = static function (array $row): array {
            $location = $row['production_rights']['rights_location'];
            unset($row['production_rights'], $row['author']['production'], $row['review']['output']['rights_assessment']);
            $row['review']['observations'] = array_values(array_filter(
                $row['review']['observations'],
                static fn(array $obs): bool => $obs['id'] !== $location,
            ));

            return $row;
        };

        $stripped = $original;
        unset($stripped['production_rights']);
        $result = Aut017Evidence::verify($write($stripped, $evidence, $path), null, $issue, []);
        self::assertSame('aut017_sources', $result['errors'][2]);
        self::assertArrayNotHasKey(2, $result['verified']);

        foreach (['assessment', 'timestamp'] as $field) {
            $missing = $original;
            if ($field === 'assessment') {
                unset($missing['review']['output']['rights_assessment']['materials']);
            } else {
                $missing['review']['observations'] = array_values(array_filter(
                    $missing['review']['observations'],
                    static fn(array $row): bool => $row['id'] !== $missing['production_rights']['rights_location'],
                ));
            }
            $result = Aut017Evidence::verify($write($missing, $evidence, $path), null, $issue, []);
            self::assertSame('aut017_sources', $result['errors'][2]);
        }

        $legacyDelivery = $delivery;
        unset($legacyDelivery['input']['items'][2]['quality']['production_rights']);
        $legacyHashes = $rehash($strip($original), $legacyDelivery, 2);
        $this->failure('aut017_input_hash', fn() => Aut017Evidence::verify(
            $write($legacyHashes, $evidence, $path),
            null,
            $issue,
            [],
        ));

        $legacy = $issue;
        unset($legacy['request']['quality_contract']);
        $older = $issue;
        $older['request']['quality_contract']['format'] = 'aut018-rights-1';
        $policy = $older['request']['quality_contract']['policy'];
        $policy['id'] = 'historical-approved-fixture';
        $policy['effective_date'] = '2025-01-01';
        $policy['conditions'][] = '隔離fixtureの発行時に固定された旧条項';
        $older['request']['quality_contract']['policy'] = $policy;
        $inputs = Aut017Archive::document($evidence['files']['inputs.json']);
        $official = $inputs['official_observation'];
        self::assertEqualsCanonicalizing(['checked_at', 'input_sha256', 'observations'], array_keys($official));
        foreach (['input_sha256' => str_repeat('0', 64), 'observations' => []] as $key => $value) {
            $changed = ['official_observation' => [$key => $value] + $official] + $inputs;
            $this->failure('aut017_official', fn() => Aut017Evidence::verify(
                $write($changed, $evidence, 'inputs.json'),
                null,
                $issue,
                [],
            ));
        }
        $late = Aut017Archive::document($evidence['files']['slots/2/1.json'])['author']['received_at'];
        $changed = ['official_observation' => ['checked_at' => $late] + $official] + $inputs;
        $this->failure('aut017_timeline', fn() => Aut017Evidence::verify(
            $write($changed, $evidence, 'inputs.json'),
            null,
            $issue,
            [],
        ));
        unset($official['checked_at']);
        $inputs['official_observation'] = $official + [
            'context_id' => 'isolated-legacy-official', 'model' => null, 'simulated' => false,
            'sent_at' => $evidence['manifest']['binding']['request_acquired_at'],
            'received_at' => $inputs['official_observation']['checked_at'],
        ];
        $legacyEvidence = $write($inputs, $evidence, 'inputs.json');
        $legacyArchive = $olderArchive = $legacyEvidence;
        $this->failure('aut017_official', fn() => Aut017Evidence::verify($legacyArchive, null, $issue, []));
        $this->failure('aut017_context', fn() => Aut017Evidence::verify($evidence, null, $older, []));
        foreach ($deliveries as $member => $input) {
            $row = Aut017Archive::document($evidence['files'][$member]);
            if (!isset($row['review'])) {
                continue;
            }
            $number = (int)array_key_first($input['input']['items']);
            $legacyInput = $input;
            unset($legacyInput['input']['items'][$number]['quality']['production_rights']);
            $legacyRow = $rehash($strip($row), $legacyInput, $number);
            $legacyArchive = $write($legacyRow, $legacyArchive, $member);
            $row['author']['production']['account_terms'] = $policy['id'];
            $row['production_rights']['policy'] = $policy;
            $row['production_rights']['production'] = $row['author']['production'];
            $input['input']['items'][$number]['quality']['production_rights'] = $row['production_rights'];
            $olderArchive = $write($rehash($row, $input, $number), $olderArchive, $member);
        }
        self::assertCount(3, Aut017Evidence::verify($legacyArchive, null, $legacy, [])['verified']);
        self::assertCount(3, Aut017Evidence::verify($olderArchive, null, $older, [])['verified']);
        $this->failure('aut017_input_hash', fn() => Aut017Evidence::verify($legacyEvidence, null, $older, []));
        self::assertSame(
            Aut017QualityContract::issue()['policy'],
            Aut017QualityContract::policy(['skill_sha' => 'e5a317b242593eb3cf123571e6500f82bdc9ab57']),
        );
        self::assertNull(Aut017QualityContract::policy(['skill_sha' => str_repeat('d', 40)]));
    }

    public function testAut017CandidateSearchRequiresQueryScopedReadability(): void
    {
        $url = 'https://example.org/official';
        $probe = ['url' => $url, 'location' => 'p.1', 'query' => 'query A', 'view' => 'TEXT_AND_IMAGE'];
        $search = Aut017Quality::viewId('SEARCH', $probe);
        $official = [1 => [
            'fixed' => ['scope' => 'fixture', 'verification_mode' => 'RELATED_CANDIDATES',
                'viewing_plan' => ['searches' => [$probe]]],
            'source' => ['url' => $url],
            'scope' => ['items' => []],
        ]];
        $observation = static fn(string $id): array => ['id' => $id, 'url' => $url, 'location' => 'p.1',
            'opened_at' => '2026-01-01T00:00:01Z'];
        $event = ['sent_at' => '2026-01-01T00:00:00Z', 'received_at' => '2026-01-01T00:00:02Z',
            'observations' => [$observation($search)],
            'output' => ['official' => [1 => ['method' => 'fixture', 'range' => 'fixture',
                'complete' => true, 'selected' => [], 'outstanding' => [], 'searched' => [$search]]]]];
        $this->failure('aut017_official', fn() => Aut017Comparison::verifyOfficial($event, $official));
        $wrongQuery = $event;
        $wrongQuery['observations'][] = $observation(
            Aut017Quality::viewId('TEXT_AND_IMAGE', ['query' => 'query B'] + $probe),
        );
        $this->failure('aut017_official', fn() => Aut017Comparison::verifyOfficial($wrongQuery, $official));
        $wrongView = $event;
        $wrongView['observations'][] = $observation(Aut017Quality::viewId('TEXT', $probe));
        $this->failure('aut017_official', fn() => Aut017Comparison::verifyOfficial($wrongView, $official));
        $event['observations'][] = $observation(Aut017Quality::viewId($probe['view'], $probe));
        Aut017Comparison::verifyOfficial($event, $official);

        $fixed = ['status' => 'PUBLISHED', 'verification_mode' => 'RELATED_CANDIDATES',
            'scope' => 'fixture', 'source_code' => 'official-source'];
        $source = ['code' => 'official-source', 'url' => $url];
        $issued = [1 => compact('fixed', 'source')];
        $preflight = [
            'official' => [$issued[1] + ['reference' => 1, 'observed' => 'PUBLISHED',
                'scope' => ['status' => 'PUBLISHED', 'complete' => true, 'range' => 'fixture',
                    'method' => 'fixture', 'basis' => 'fixture', 'items' => []]]],
            'official_observation' => [
                'context_id' => 'fixture', 'simulated' => false, 'model' => null,
                'input_sha256' => ImportPackage::digest($issued),
            ] + $event,
        ];
        self::assertCount(1, Aut017Quality::official(
            $preflight,
            [$fixed],
            ['official-source' => $source],
            $event['sent_at'],
        ));
        $this->failure('aut017_official', fn() => Aut017Quality::official(
            $preflight,
            [$fixed],
            ['official-source' => $source],
            $event['sent_at'],
            strict: true,
        ));
    }

    /** Register a pre-existing S050 image in the planned knowledge scope. */
    private function seedRegisteredComparisonImage(Connection $db, string $template): string
    {
        $settings = json_decode(str_replace('example-', 'm017-', $template), true, flags: JSON_THROW_ON_ERROR);
        $knowledge = $settings['aut_production'][0]['allocations'][0]['knowledge_code'];
        $image = Aut017Figure::render([
            'kind' => 'bar', 'title' => 'Annual observations', 'x_label' => 'Year', 'y_label' => 'Count',
            'points' => [['2023', 1], ['2024', 2]],
        ]);
        $file = 'images/prior-chart.png';
        $data = [
            'manifest' => ['package_id' => Text::uuid(), 'schema_version' => '1.0',
                'created_at' => gmdate('Y-m-d\TH:i:s\Z'), 'created_by' => 'fixture',
                'files' => ['content.json', $file],
                'expected_counts' => ['questions' => 1, 'media_assets' => 1]],
            'media_assets' => [['code' => 'prior-chart', 'file' => $file,
                'alt_text' => '年ごとの観測件数', 'rights_notes' => '隔離試験のオリジナル図表']],
            'questions' => [[
                'local_id' => 'prior-chart-question', 'version_no' => 1, 'certification' => 'm017-sky-observation',
                'body' => '観測年ごとの件数が増えている年を選ぶ。 ![](media:prior-chart)',
                'explanation' => '年別の値を照合する。', 'question_type' => 'SINGLE', 'difficulty' => 'BASIC',
                'required_selection_count' => null, 'shuffle_enabled' => false, 'knowledge' => $knowledge,
                'media' => ['prior-chart'], 'sources' => [],
                'choices' => [
                    ['code' => 'A', 'body' => '2023', 'is_correct' => false, 'explanation' => '1件。'],
                    ['code' => 'B', 'body' => '2024', 'is_correct' => true, 'explanation' => '2件。'],
                ],
            ]],
        ];
        $package = ImportPackage::validateFiles(['content.json' => json_encode($data, JSON_THROW_ON_ERROR), $file => $image]);
        $storage = new ImportFiles($db);
        $storage->acquire();
        try {
            $db->transactional(static function () use ($db, $package, $storage): void {
                $plan = new ImportPlan($db, $package);
                self::assertSame(0, $plan->counts['errors'], json_encode($plan->issues));
                $storage->putImages($package);
                $plan->apply();
            });
        } finally {
            $storage->release();
        }

        return hash('sha256', $image);
    }

    /** Verify media members, format and bound reviewer input independently of the transport fixture. */
    private function rejectAlteredMedia(
        Connection $db,
        DriveSettings $settings,
        string $output,
        string $uuid,
        string $comparisonImage,
    ): void {
        $path = "$output/aut017-$uuid-evidence.zip";
        $evidence = Aut017Archive::submission($path, true);
        $job = $db->execute(
            'SELECT j.*,e.code AS exam_code,c.code AS cert_code,r.revision_no,r.approval_status,r.settings,
                LOWER(HEX(r.settings_hash)) AS settings_hash FROM aut_jobs j JOIN aut_profiles p ON p.id=j.profile_id
                JOIN aut_profile_revisions r ON r.id=j.issued_revision_id JOIN exam_versions e ON e.id=p.exam_version_id
                JOIN certifications c ON c.id=e.certification_id WHERE j.request_uuid=?',
            [$uuid],
        )->fetch('assoc');
        $binding = $evidence['manifest']['binding'];
        $issue = Aut017IssueOriginal::read($this->work, $settings, $db, $job, $binding);
        self::assertSame(Aut017Media::RULE, $binding['quality_rule']);
        self::assertSame(Aut017ComparisonMedia::VERSION, $issue['request']['media_comparison']);
        $registered = $issue['comparison']['registered_images'];
        self::assertSame([$comparisonImage], array_keys($registered));
        self::assertSame($comparisonImage, hash('sha256', base64_decode($registered[$comparisonImage]['base64'])));
        self::assertSame(
            ['PNG_REQUIRED', 'PNG_REQUIRED', 'PNG_REQUIRED', 'PNG_REQUIRED', 'NONE'],
            array_column($issue['request']['plan'], 'media'),
        );
        $original = json_decode($evidence['files']['slots/1/1.json'], true, flags: JSON_THROW_ON_ERROR);
        $name = $original['figures'][0]['asset']['file'];
        $assert = fn(array $changed) => Aut017Evidence::verify($changed, null, $issue, [], comparisonOnly: true);

        $changed = $evidence;
        unset($changed['files'][$name]);
        $this->failure('aut017_media_reference', fn() => $assert($changed));

        $changed = $evidence;
        $changed['files'][$name] = 'Not a PNG';
        $original['figures'][0]['bytes'] = ['size' => strlen($changed['files'][$name]),
            'sha256' => hash('sha256', $changed['files'][$name])];
        $changed['files']['slots/1/1.json'] = json_encode($original, JSON_THROW_ON_ERROR);
        $this->failure('aut017_media_image', fn() => $assert($changed));

        $changed = $evidence;
        $record = json_decode($changed['files']['slots/1/1.json'], true, flags: JSON_THROW_ON_ERROR);
        $record['author']['output']['figures'][0]['data']['points'][0][1] += 1;
        $changed['files']['slots/1/1.json'] = json_encode($record, JSON_THROW_ON_ERROR);
        $this->failure('aut017_media_image', fn() => $assert($changed));

        $changed = $evidence;
        $record = json_decode($changed['files']['slots/2/1.json'], true, flags: JSON_THROW_ON_ERROR);
        $record['answer']['response']['output']['images_seen'] = [];
        $changed['files']['slots/2/1.json'] = json_encode($record, JSON_THROW_ON_ERROR);
        $this->failure('aut017_media_evidence', fn() => $assert($changed));

        $changed = $evidence;
        $record = json_decode($changed['files']['slots/2/1.json'], true, flags: JSON_THROW_ON_ERROR);
        $record['review']['output']['images_seen'] = [];
        $changed['files']['slots/2/1.json'] = json_encode($record, JSON_THROW_ON_ERROR);
        $this->failure('aut017_media_evidence', fn() => $assert($changed));

        $earlier = (new Aut017History($this->work))->earlier($db, $issue['earlier'])['rows'];
        $completion = Aut017Archive::submission("$output/aut017-$uuid-completion.zip", false);
        $verified = Aut017Evidence::verify($evidence, $completion, $issue, $earlier);
        self::assertCount(4, $verified['verified']);
        $changedIssue = $issue;
        $changedIssue['comparison']['registered_images'][$comparisonImage]['base64'][6] = 'Z';
        $this->failure('aut017_comparison_media', fn() => Aut017Evidence::verify(
            $evidence,
            $completion,
            $changedIssue,
            $earlier,
        ));
        $changedIssue = $issue;
        foreach ($changedIssue['authoring']['questions'] as &$candidate) {
            if (in_array('prior-chart', $candidate['media'], true)) {
                $candidate['version_no']++;
            }
        }
        unset($candidate);
        $this->failure('aut017_population', fn() => Aut017Evidence::verify(
            $evidence,
            $completion,
            $changedIssue,
            $earlier,
        ));
        $changed = $evidence;
        $record = $verified['verified'][2]['row'];
        $registeredId = array_find_key(
            $record['comparison']['media_evidence'],
            static fn(?string $proof, int|string $id): bool => str_starts_with((string)$id, 'registered/') && $proof !== null,
        );
        self::assertNotNull($registeredId);
        $record['comparison']['event']['output']['semantic'][$registeredId]['media_evidence'] = str_repeat('e', 64);
        $changed['files']['slots/2/1.json'] = json_encode($record, JSON_THROW_ON_ERROR);
        self::assertSame('aut017_comparison_media', Aut017Evidence::verify(
            $changed,
            $completion,
            $issue,
            $earlier,
        )['errors'][2]);

        $changed = $evidence;
        $changed['files']['images/m-' . str_repeat('0', 32) . '.png'] = $evidence['files'][$name];
        $this->failure('aut017_media_reference', fn() => $assert($changed));

        $testZip = new ZipArchive();
        $testPath = $this->work . '/edited-evidence.zip';
        self::assertTrue(copy($path, $testPath));
        self::assertTrue($testZip->open($testPath));
        self::assertTrue($testZip->addFromString($name, $evidence['files'][$name] . 'X'));
        self::assertTrue($testZip->close());
        $this->failure('aut017_member_hash', fn() => Aut017Archive::submission($testPath, true));
        self::assertTrue($testZip->open($testPath));
        self::assertTrue($testZip->addFromString($name, str_repeat('X', 2 * Aut017Archive::MIB + 1)));
        self::assertTrue($testZip->close());
        $this->failure('aut017_zip', fn() => Aut017Archive::submission($testPath, true));
    }

    /** @param array<string,mixed> $result Registered mixed-media request. */
    private function checkMediaPublication(
        Connection $db,
        string $token,
        string $password,
        array $result,
        string $mediaRoot,
    ): void {
        $dashboard = (new AutPublication($db))->dashboard((int)$result['result_id'], PHP_INT_MAX, 1, true);
        $images = array_values(array_filter($dashboard['rows'], static fn(array $row): bool => $row['content']['media'] !== []));
        self::assertCount(3, $images);
        $row = $images[0];
        $version = (int)$row['question_version_id'];
        $payload = ['result' => $result['result_id'], 'selected' => [$version . ':' . $row['basis']['revision']],
            'parents' => [$version => '1']];
        $approve = static fn() => (new AdminAuth($db))->importOperation(
            $token,
            'quality-aut-publish',
            static fn(int $admin) => (new Publication($db))->approveAut($payload, $admin),
            password: $password,
            targetType: 'publication_event',
            ownerOnly: true,
        );
        $image = $db->execute('SELECT m.* FROM media_assets m JOIN question_version_media l ON l.media_asset_id=m.id
            WHERE l.question_version_id=? ORDER BY m.id LIMIT 1', [$version])->fetch('assoc');
        $path = $mediaRoot . '/' . $image['storage_path'];
        $bytes = (string)file_get_contents($path);
        self::assertSame(bin2hex($image['content_hash']), hash('sha256', $bytes));
        file_put_contents($path, $bytes . 'altered');
        try {
            $approve();
            self::fail('An altered image must not publish.');
        } catch (AdminDenied $error) {
            self::assertSame(409, $error->getCode());
        } finally {
            file_put_contents($path, $bytes);
        }
        $evidence = $result['artifacts']['evidence'];
        $inventory = Aut017Preservation::inspect($db, $this->work, 'staging', forDeployment: true);
        self::assertEquals($evidence, $inventory['submissions'][$evidence['id']]);
        self::assertNotEmpty($approve()['group']);
        (new ExplanationService($db))->requireReady($version);
        self::assertSame(Aut017Media::RULE, $db->execute(
            'SELECT r.rule_version FROM quality_reviews r JOIN question_versions v ON r.id=v.approved_quality_review_id
            WHERE v.id=?',
            [$version],
        )->fetchColumn(0));
        $media = new QuestionMedia($db);
        $body = [$row['content']['body'], ...array_column($row['content']['choices'], 'body')];
        $explanation = [$row['content']['explanation']];
        self::assertCount(2, $media->visible($version, $body, []));
        self::assertCount(3, $media->visible($version, $body, $explanation));
        $db->update('media_assets', ['status' => 'SUSPENDED'], ['id' => $image['id']]);
        self::assertArrayNotHasKey($image['code'], $media->visible($version, $body, $explanation));
    }

    /**
     * @param array<string,mixed> $closedFixture
     * @param array<string,mixed> $failedFixture
     * @param array<string,array<string,mixed>> $metadata
     * @param array<string,array<string,mixed>> $listing
     * @param \Closure():array $receive
     */
    private function checkTerminalRecovery(
        Connection $db,
        array $closedFixture,
        array $failedFixture,
        array $metadata,
        array &$listing,
        Closure $receive,
        string $date,
    ): void {
        $closed = $closedFixture['request_id'];
        $failed = $failedFixture['request_id'];
        $evidence = $closedFixture['artifacts']['evidence'];
        $deploymentInventory = fn(): array => Aut017Preservation::inspect(
            $db,
            $this->work,
            'staging',
            forDeployment: true,
        );
        self::assertEquals($evidence, $deploymentInventory()['submissions'][$evidence['id']]);
        // Recreate the two terminal dispositions against the real issued and submitted originals in this sandbox.
        foreach ([$closed, $failed] as $uuid) {
            $path = "$this->work/aut017-commit-$uuid.json";
            self::assertTrue(rename($path, $path . '.fixture'));
        }
        $db->execute("UPDATE aut_jobs SET status='ABANDONED',registration_result_id=NULL,adopted_attempt_id=NULL,
             issued_conditions=JSON_SET(issued_conditions,'$.closed',
                 JSON_OBJECT('reason','test closure','check',JSON_OBJECT(
                     'state','UNCONFIRMED','reason','aut017_receipt_present')))
             WHERE request_uuid=?", [$closed]);
        $db->update('aut_jobs', ['status' => 'FAILED', 'adopted_attempt_id' => null], ['request_uuid' => $failed]);
        $failedFixture['job_state'] = 'FAILED';
        $failedFixture['status'] = 'REJECTED';
        $failedFixture['error'] = 'aut017_inputs';
        $failedFixture['artifacts']['verified'] = false;
        unset($failedFixture['artifacts']['production']);
        $failedBytes = json_encode(array_diff_key($failedFixture, ['result_id' => true]), JSON_THROW_ON_ERROR);
        $db->update('aut_registration_results', ['result' => $failedBytes, 'status' => 'REJECTED'], [
            'id' => $failedFixture['result_id'],
        ]);
        $history = new Aut017History($this->work);
        $history->rememberCommit($failedFixture);
        $nextDate = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
        $projection = static fn(): array => $history->append(
            $db,
            ['rows' => [], 'registered_originals' => []],
            $nextDate,
            'staging',
        );
        $unconfirmed = array_column($projection()['incomplete'], 'unconfirmed', 'request_id');
        self::assertSame(['P0001'], $unconfirmed['aut017-' . $closed]);
        self::assertSame(['P0001'], $unconfirmed['aut017-' . $failed]);
        $tableCounts = static fn(): array => $db->execute('SELECT
            (SELECT COUNT(*) FROM aut_registration_results),
            (SELECT COUNT(*) FROM aut_job_attempts),
            (SELECT COUNT(*) FROM question_versions)')->fetch('num');
        $before = $tableCounts();
        $listing = array_filter($metadata, static fn(array $file): bool => $file['name'] === "aut017-$closed-completion.zip");
        $partial = array_column($receive(), null, 'request_id');
        self::assertSame('COMPARISON_INCOMPLETE', $partial[$closed]['state']);
        self::assertSame('COMPARISON_READY', $partial[$failed]['state']);
        $incompleteDeployment = $deploymentInventory();
        self::assertArrayNotHasKey($evidence['id'], $incompleteDeployment['submissions']);
        self::assertContains('comparison_unconfirmed', $incompleteDeployment['unconfirmed'][$closed]);
        $incomplete = array_column($projection()['incomplete'], null, 'request_id');
        self::assertSame(['P0001'], $incomplete['aut017-' . $closed]['unconfirmed']);
        self::assertArrayNotHasKey('aut017-' . $failed, $incomplete);
        $listing = array_filter($metadata, static fn(array $file): bool => str_contains($file['name'], $closed) || str_contains($file['name'], $failed));
        $recovered = $receive();
        self::assertEqualsCanonicalizing(['COMPARISON_READY', 'COMPARISON_READY'], array_column($recovered, 'state'));
        self::assertSame($recovered, $receive());
        $rows = array_column($projection()['rows'], 'state', 'request_id');
        self::assertSame('HELD', $rows['aut017-' . $closed]);
        self::assertSame('HELD', $rows['aut017-' . $failed]);
        self::assertSame($before, $tableCounts());
        self::assertSame(['ABANDONED', 'FAILED'], array_column($db->execute(
            'SELECT status FROM aut_jobs WHERE request_uuid IN (?,?) ORDER BY id',
            [$closed, $failed],
        )->fetchAll('assoc'), 'status'));
        $history->requireCommit($db, $failed, 'staging');
        $closedRow = $db->execute('SELECT registration_result_id FROM aut_jobs WHERE request_uuid=?', [
            $closed,
        ])->fetch('assoc');
        self::assertNull($closedRow['registration_result_id']);
        $reconciled = $deploymentInventory();
        self::assertArrayNotHasKey($closed, $reconciled['unconfirmed']);
        self::assertArrayNotHasKey($failed, $reconciled['unconfirmed']);
        self::assertEquals($evidence, $reconciled['submissions'][$evidence['id']]);
        $backupInventory = Aut017Preservation::inspect($db, $this->work, 'staging');
        self::assertArrayHasKey($closed, $backupInventory['unconfirmed']);
        self::assertContains('aut017_inputs', $backupInventory['unconfirmed'][$failed]);
        $path = Aut017History::path($this->work, $evidence);
        $original = file_get_contents($path);
        self::assertIsString($original);
        try {
            file_put_contents($path, 'altered original');
            $altered = $deploymentInventory();
            self::assertArrayNotHasKey($evidence['id'], $altered['submissions']);
            self::assertContains('comparison_unconfirmed', $altered['unconfirmed'][$closed]);
        } finally {
            file_put_contents($path, $original);
        }
        $db->execute("UPDATE aut_jobs SET issued_conditions=JSON_SET(issued_conditions,
            '$.recovery_check', JSON_OBJECT('state','UNCONFIRMED','reason','aut017_distribution_unconfirmed'))
            WHERE request_uuid=?", [$closed]);
        self::assertArrayHasKey($closed, $deploymentInventory()['unconfirmed']);
    }

    private function rejectAlteredOriginals(Connection $db, DriveSettings $settings, string $output, string $uuid): void
    {
        $evidence = Aut017Archive::submission("$output/aut017-$uuid-evidence.zip", true);
        $completion = Aut017Archive::submission("$output/aut017-$uuid-completion.zip", false);
        $job = $db->execute(
            'SELECT j.*,e.code AS exam_code,c.code AS cert_code,r.revision_no,r.approval_status,r.settings,
                LOWER(HEX(r.settings_hash)) AS settings_hash FROM aut_jobs j JOIN aut_profiles p ON p.id=j.profile_id
                JOIN aut_profile_revisions r ON r.id=j.issued_revision_id JOIN exam_versions e ON e.id=p.exam_version_id
                JOIN certifications c ON c.id=e.certification_id WHERE j.request_uuid=?',
            [$uuid],
        )->fetch('assoc');
        $binding = $evidence['manifest']['binding'];
        $conditions = json_decode($job['issued_conditions'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('6', $binding['originals']['queue']['version']);
        self::assertSame('7', $conditions['queue_file']['version']);
        self::assertMatchesRegularExpression('/\.\d{6}Z$/', $conditions['confirmed_at']);
        self::assertLessThan(
            new DateTimeImmutable($conditions['confirmed_at']),
            new DateTimeImmutable($binding['started_at']),
        );
        $issue = Aut017IssueOriginal::read($this->work, $settings, $db, $job, $binding);
        self::assertSame('5', $issue['queue_base_version']);
        $this->verifyIssueTimePrecision($db, $settings, $job, $conditions, $binding);

        $postConfirmation = ['started_at' => $conditions['confirmed_at']] + $binding;
        $previousGeneration = $differentOriginal = $binding;
        $previousGeneration['originals']['queue']['version'] = '5';
        $differentOriginal['originals']['queue']['sha256'] = str_repeat('0', 64);
        foreach ([$postConfirmation, $previousGeneration, $differentOriginal] as $invalidBinding) {
            $this->failure('aut017_issue_mismatch', fn() => Aut017IssueOriginal::read(
                $this->work,
                $settings,
                $db,
                $job,
                $invalidBinding,
            ));
        }
        $unapproved = ['approval_status' => 'PENDING'] + $job;
        $this->failure('aut017_issue_mismatch', fn() => Aut017IssueOriginal::read(
            $this->work,
            $settings,
            $db,
            $unapproved,
            $evidence['manifest']['binding'],
        ));
        $normal = Aut017Evidence::verify($evidence, $completion, $issue, []);
        self::assertSame(2, $normal['verified'][1]['row']['revision']);
        self::assertArrayHasKey('initial_comparison', $normal['verified'][2]['row']);
        self::assertArrayHasKey('initial_comparison', $normal['verified'][11]['row']);
        self::assertNotSame(
            $normal['verified'][2]['row']['review']['input_sha256'],
            $normal['verified'][11]['row']['review']['input_sha256'],
        );

        $mutate = static function (array $evidence, string $path, Closure $change): array {
            $row = json_decode($evidence['files'][$path], true, flags: JSON_THROW_ON_ERROR);
            $change($row);
            $evidence['files'][$path] = json_encode($row, JSON_THROW_ON_ERROR);

            return $evidence;
        };
        foreach (
            [
            ['version', '7'], // A rollback within the producer's own read, even before server confirmation.
            ['version', '5'], // The version of the queue before publication.
            ['sha256Checksum', str_repeat('0', 64)],
            ['id', 'unknown-original'],
            ] as [$field, $value]
        ) {
            $modified = $mutate($evidence, 'inputs.json', static function (array &$row) use ($field, $value): void {
                $row['drive_observation']['queue'][0][$field] = $value;
            });
            $this->failure('aut017_inputs', fn() => Aut017Evidence::verify($modified, $completion, $issue, []));
        }

        $initial = json_decode($evidence['files']['slots/1/1.json'], true, flags: JSON_THROW_ON_ERROR);
        $other = json_decode($evidence['files']['slots/3/1.json'], true, flags: JSON_THROW_ON_ERROR);
        foreach (
            [
            ['slots/1/2.json', static function (array &$row): void {
                $row['review']['input_sha256'] = $row['comparison']['event']['input_sha256'] = str_repeat('a', 64);
            }],
            ['slots/1/2.json', static function (array &$row) use ($initial): void {
                $row['author']['input_sha256'] = $initial['author']['input_sha256'];
                $row['author']['target_sha256'] = $initial['author']['target_sha256'];
            }],
            ['slots/1/2.json', static function (array &$row) use ($initial): void {
                $row['review'] = $initial['review'];
            }],
            ['slots/2/1.json', static function (array &$row): void {
                $row['comparison']['event'] = $row['initial_comparison']['event'];
            }],
            ['slots/1/2.json', static function (array &$row): void {
                $row['initial_comparison'] = $row['comparison'];
                $row['comparison']['event']['input_sha256'] = str_repeat('a', 64);
            }],
            ['slots/2/1.json', static function (array &$row) use ($other): void {
                $row['review'] = $other['review'];
            }],
            ['slots/2/1.json', static function (array &$row): void {
                $row['answer']['response']['output']['ids'] = [$row['mapping'][1]['id']];
                $row['answer']['sha256'] = ImportPackage::digest($row['answer']['response']);
                $row['disclosure']['answer_sha256'] = $row['answer']['sha256'];
            }],
            ] as [$path, $change]
        ) {
            $modified = $mutate($evidence, $path, $change);
            $this->failure('aut017_input_hash', fn() => Aut017Evidence::verify($modified, $completion, $issue, []));
        }
        $attempt = Text::uuid();
        $reused = $mutate($evidence, 'result.json', static function (array &$row) use ($attempt): void {
            $row['binding']['attempt_id'] = $attempt;
        });
        $reused['manifest']['binding']['attempt_id'] = $attempt;
        $this->failure('aut017_input_hash', fn() => Aut017Evidence::verify($reused, $completion, $issue, []));

        $modified = $mutate($evidence, 'slots/1/2.json', static function (array &$row): void {
            $row['author']['context_id'] = $row['answer']['response']['context_id'];
        });
        $this->failure('aut017_context', fn() => Aut017Evidence::verify($modified, $completion, $issue, []));
        foreach (
            [
            ['aut017_context', static function (array &$row): void {
                $row['review']['context_id'] = 'other-reviewer';
            }],
            ['aut017_timeline', static function (array &$row): void {
                $row['answer']['response']['launch']['launched_at'] = '2000-01-01T00:00:00Z';
            }],
            ['aut017_context', static function (array &$row): void {
                $row['answer']['response']['launch']['inherited_context'] = 'PARENT';
            }],
            ['aut017_context', static function (array &$row): void {
                unset($row['review']['sent_at']);
            }],
            ] as [$category, $change]
        ) {
            $modified = $mutate($evidence, 'slots/1/2.json', $change);
            $this->failure($category, fn() => Aut017Evidence::verify($modified, $completion, $issue, []));
        }
        foreach (
            [
            'aut017_quality' => static function (array &$row): void {
                $row['review']['output']['checks'][0]['evidence'] = [];
            },
            'aut017_duplicate' => static function (array &$row): void {
                $row['comparison']['fingerprints'] = [];
            },
            'aut017_sources' => static function (array &$row): void {
                $row['review']['observations'] = [];
            },
            ] as $category => $change
        ) {
            $modified = $mutate($evidence, 'slots/1/2.json', $change);
            $checked = Aut017Evidence::verify($modified, $completion, $issue, []);
            self::assertSame($category, $checked['errors'][1] ?? null);
            self::assertArrayNotHasKey(1, $checked['verified']);
        }
        $inputs = json_decode($evidence['files']['inputs.json'], true);
        $inputs['official'][0]['scope']['complete'] = false;
        $evidence['files']['inputs.json'] = json_encode($inputs, JSON_THROW_ON_ERROR);
        $this->failure('aut017_official', fn() => Aut017Evidence::verify($evidence, $completion, $issue, []));
    }

    private function addNewComparisonCandidate(Connection $db, string $output, string $request): void
    {
        $completed = Aut017Archive::submission("$output/aut017-$request-completion.zip", false);
        $data = Aut017Archive::content($completed['files']['content.json'])->data;
        $data['manifest']['package_id'] = Text::uuid();
        $data['questions'][0]['certification'] = 'n017-sky-observation';
        $data['exam_questions'][0]['certification'] = 'n017-sky-observation';
        $data['exam_questions'][0]['exam'] = 'n017-2026';
        $data['questions'][0]['knowledge'] = str_replace('q017-', 'n017-', $data['questions'][0]['knowledge']);
        $data['questions'][0]['sources'][0]['code'] = str_replace('q017-', 'n017-', $data['questions'][0]['sources'][0]['code']);
        $data['exam_questions'][0]['domains'] = str_replace('q017-', 'n017-', $data['exam_questions'][0]['domains']);
        $db->transactional(static function () use ($db, $data): void {
            $plan = new ImportPlan($db, ImportPackage::readJson(json_encode($data, JSON_THROW_ON_ERROR)), true);
            self::assertSame(0, $plan->counts['errors'], json_encode($plan->issues));
            $plan->apply();
        });
    }

    /**
     * @param array<string,mixed> $job Issued job.
     * @param array<string,mixed> $conditions Persisted issue conditions.
     * @param array<string,mixed> $binding Verified producer binding.
     */
    private function verifyIssueTimePrecision(
        Connection $db,
        DriveSettings $settings,
        array $job,
        array $conditions,
        array $binding,
    ): void {
        $midnight = new DateTimeImmutable($job['scheduled_on'] . 'T00:00:00+09:00');
        $second = $midnight->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s');
        $read = function (
            array $timeline,
            string $started,
            string $queueVersion = '6',
        ) use (
            $db,
            $settings,
            $job,
            $conditions,
            $binding,
        ): array {
            $testJob = ['issued_conditions' => json_encode($timeline + $conditions, JSON_THROW_ON_ERROR)] + $job;
            $binding['started_at'] = $started;
            $binding['originals']['queue']['version'] = $queueVersion;

            return Aut017IssueOriginal::read($this->work, $settings, $db, $testJob, $binding);
        };

        $precise = ['issuance_not_before' => "$second.100000Z", 'confirmed_at' => "$second.800000Z"];
        self::assertSame('5', $read($precise, "$second.252162Z")['queue_base_version']);
        foreach (["$second.099999Z", "$second.800000Z", "$second.800001Z"] as $outOfWindow) {
            $this->failure('aut017_issue_mismatch', fn() => $read($precise, $outOfWindow));
        }
        self::assertNull($read($precise, "$second.800001Z", '7')['queue_base_version']);

        $secondsOnly = ['issuance_not_before' => $second . 'Z', 'confirmed_at' => $second . 'Z'];
        self::assertNull($read($secondsOnly, "$second.252162Z", '7')['queue_base_version']);
        $this->failure('aut017_issue_mismatch', fn() => $read($secondsOnly, "$second.252162Z"));
        $secondsOnly['confirmed_at'] = $midnight->modify('+1 second')->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s\Z');
        self::assertSame('5', $read($secondsOnly, "$second.252162Z")['queue_base_version']);
    }

    /** @param array<string,string> $remote Verified mock files. */
    private function verifyAut017Files(array $remote, string $date): void
    {
        $queue = json_decode($remote['aut017-queue-file'], true, flags: JSON_THROW_ON_ERROR);
        $bytes = $remote['aut017-requests-file'];
        self::assertSame('aut017-queue-1', $queue['format']);
        self::assertSame('staging', $queue['environment']);
        self::assertSame($date, $queue['production_date']);
        self::assertSame('6', $queue['day_zip']['version']);
        self::assertSame(strlen($bytes), $queue['day_zip']['size']);
        self::assertSame(hash('sha256', $bytes), $queue['day_zip']['sha256']);
        self::assertSame(['a017-sky-observation', 'z017-sky-observation'], array_column($queue['requests'], 'certification'));
        self::assertSame([11, 6], array_column($queue['requests'], 'question_count'));
        self::assertSame([2, 1], array_column($queue['requests'], 'profile_revision'));
        self::assertSame([AutQualityRule::BATCH, AutQualityRule::BATCH], array_column($queue['requests'], 'quality_rule'));
        $archive = new ZipArchive();
        $this->write($this->work . '/test-day.zip', $bytes);
        self::assertTrue($archive->open($this->work . '/test-day.zip', ZipArchive::CHECKCONS));
        self::assertSame(4, $archive->numFiles);
        self::assertSame($queue['requests'], json_decode($archive->getFromName('manifest.json'), true)['requests']);
        $support = $archive->getFromName('support.zip');
        self::assertSame(hash('sha256', $support), $queue['support']['sha256']);
        $this->write($this->work . '/test-support.zip', $support);
        $snapshot = SupportArchive::verify($this->work . '/test-support.zip', 'staging', self::LIMIT);
        self::assertSame('support-2', $snapshot['format']);
        foreach ($queue['requests'] as $entry) {
            $nested = $archive->getFromName($entry['request']['path']);
            self::assertSame(hash('sha256', $nested), $entry['request']['sha256']);
            $this->write($this->work . '/test-request.zip', $nested);
            $request = new ZipArchive();
            self::assertTrue($request->open($this->work . '/test-request.zip', ZipArchive::CHECKCONS));
            self::assertSame(1, $request->numFiles);
            $doc = json_decode($request->getFromName('request.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($entry['request_uuid'], $doc['request_uuid']);
            self::assertSame($queue['support'], $doc['support']);
            self::assertSame($entry['question_count'], count($doc['plan']));
            self::assertSame([2, 3, 4, 5, 5], array_column($doc['settings']['formats'], 'choice_count'));
            self::assertSame([null, null, null, null, 2], array_column($doc['settings']['formats'], 'required_selection_count'));
            $counts = array_count_values(array_column($doc['plan'], 'format_code'));
            self::assertCount(5, $counts);
            self::assertSame($entry['order'] === 1 ? 5 : 2, $counts['true-false']);
            self::assertSame('NOT_PUBLISHED', $doc['settings']['official_references'][0]['status']);
            self::assertArrayNotHasKey('official_examples', $doc);
            $request->close();
        }
        $archive->close();

        $queuePath = $this->work . '/test-queue.json';
        $this->write($queuePath, $remote['aut017-queue-file']);
        $this->runProducer(['publication', $queuePath, $this->work . '/test-day.zip', $date . 'T00:00:00Z']);
    }

    public function testAut017IssuesAndReceivesMultiplePublicationsOnTheSameDay(): void
    {
        $db = $this->database();
        $clock = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
        $day = $clock->format('Y-m-d');
        $tomorrow = $clock->modify('+1 day')->format('Y-m-d');
        $worker = 'worker@example.test';
        $this->profile([
            'aut017_enabled' => '1', 'registration_enabled' => '1', 'aut017_submitter_email' => $worker,
            'aut017_queue_file_id' => 'aut017-queue-file', 'aut017_requests_file_id' => 'aut017-requests-file',
            'max_attempts' => '1',
        ]);
        $settings = DriveSettings::load($this->private, 'staging');
        $run = new DriveRun($this->private, 'staging');
        $nextDay = null;
        $clockRead = static function () use (&$nextDay): DateTimeImmutable {
            return $nextDay ?? new DateTimeImmutable();
        };
        $publication = fn(): Aut017Publication => new Aut017Publication(
            $this->private,
            $settings,
            $run,
            $db,
            $this->client(...),
            $clockRead,
            static fn(): string => str_repeat('f', 40),
        );
        $nightly = fn(): array => $run->exclusive($publication()->publish(...));
        $extra = fn(string $uuid, int $profile, int $count): array => $run->exclusive(fn(): array => $publication()->publishAdHoc($uuid, $profile, $count));
        $retry = fn(string $uuid, string $source): array => $run->exclusive(fn(): array => $publication()->publishAdHoc($uuid, source: $source));
        $system = static fn(array $fields) => $db->update('aut_system_settings', $fields, ['id' => 1]);
        $job = static fn(string $uuid): array => $db->execute(
            'SELECT * FROM aut_jobs WHERE request_uuid=?',
            [$uuid],
        )->fetch('assoc');
        $parked = $db->execute('SELECT id,scheduled_on FROM aut_jobs WHERE scheduled_on<=?', [$tomorrow])->fetchAll('assoc');
        $password = 'Isolated AUT-017 same day password!';
        $login = 'aut017-extra-' . bin2hex(random_bytes(5));
        $db->execute(
            "INSERT INTO admins (login_id,password_hash,role,status,password_changed_at,created,modified)
                VALUES (?,?,'OWNER','ACTIVE',UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())",
            [$login, AdminPassword::hash($password)],
        );
        $token = (new AdminAuth($db))->login($login, $password);
        $catalog = new CatalogImport($db);
        $template = (string)file_get_contents(ROOT . '/resources/catalog/certification-catalog-2.create.example.json');
        $profiles = [];
        $night = [Text::uuid(), Text::uuid()];
        $additional = Text::uuid();
        $retryFailed = Text::uuid();
        $retryPartial = Text::uuid();
        $requests = [...$night, $additional, $retryFailed, $retryPartial];
        $receive = fn(): array => array_values(array_filter(
            $run->exclusive(fn(): array => (
                new Aut017Intake($this->private, $settings, $run, $db, $this->client())
            )->receive()['results']),
            static fn(array $result): bool => in_array($result['request_id'], $requests, true),
        ));
        $afterMidnight = Text::uuid();
        $reserve = static function (string $uuid, int $profile, string $date, int $count) use ($db): void {
            $db->insert('aut_jobs', [
                'request_uuid' => $uuid, 'reservation_group_uuid' => $uuid, 'profile_id' => $profile,
                'scheduled_on' => $date, 'question_count' => $count, 'status' => 'RESERVED',
            ]);
        };
        $remote = ['aut017-requests-file' => '', 'aut017-queue-file' => ''];
        $versions = ['aut017-requests-file' => 1, 'aut017-queue-file' => 5];
        $patches = $listing = $submissions = [];
        $queueUnavailable = true;
        $loseAcknowledgment = false;
        $this->override = function (RequestInterface $request) use (
            $db,
            &$remote,
            &$versions,
            &$patches,
            &$listing,
            &$submissions,
            &$queueUnavailable,
            &$loseAcknowledgment,
        ): ?array {
            self::assertFalse($db->inTransaction());
            $path = $request->getUri()->getPath();
            $id = basename($path);
            parse_str($request->getUri()->getQuery(), $query);
            if ($path === '/drive/v3/files') {
                return [200, ['files' => array_values($listing)]];
            }
            if (isset($listing[$id])) {
                return [200, ($query['alt'] ?? null) === 'media' ? $submissions[$id] : $listing[$id]];
            }
            if (!isset($remote[$id])) {
                return null;
            }
            $isZip = $id === 'aut017-requests-file';
            if (!$isZip && $queueUnavailable) {
                return [503, ''];
            }
            if ($request->getMethod() === 'PATCH') {
                $patches[] = $id;
                $remote[$id] = (string)$request->getBody();
                $versions[$id]++;
                if (!$isZip && $loseAcknowledgment) {
                    $queueUnavailable = true;
                }

                return [200, '{}'];
            }
            if (($query['alt'] ?? null) === 'media') {
                return [200, $remote[$id]];
            }

            return [200, [
                'id' => $id, 'trashed' => false, 'parents' => ['support-folder'],
                'name' => $isZip ? 'aut017-requests.zip' : 'aut017-queue.json',
                'mimeType' => $isZip ? DriveSettings::ZIP : DriveSettings::JSON,
                'version' => (string)$versions[$id], 'size' => (string)strlen($remote[$id]),
                'sha256Checksum' => hash('sha256', $remote[$id]),
                'properties' => ['workbooks_environment' => 'staging'],
            ]];
        };
        $produce = function (string $mode, string $name) use (&$remote, &$versions, &$listing, &$submissions, $worker): void {
            $queuePath = $this->work . '/extra-queue.json';
            $zipPath = $this->work . '/extra-requests.zip';
            $output = $this->work . '/' . $name;
            $this->write($queuePath, $remote['aut017-queue-file']);
            $this->write($zipPath, $remote['aut017-requests-file']);
            $this->runProducer(['intake', $queuePath, $zipPath, $output, $mode, (string)$versions['aut017-queue-file']]);
            $incoming = [];
            foreach (json_decode((string)file_get_contents($output . '/metadata.json'), true) as $file) {
                $id = $file['id'];
                $file['size'] = (string)$file['size'];
                $incoming[$id] = $file + ['owners' => [['emailAddress' => $worker]],
                    'lastModifyingUser' => ['emailAddress' => $worker]];
                $submissions[$id] = (string)file_get_contents($output . '/' . $file['name']);
            }
            $listing = array_reverse($incoming) + $listing;
        };

        try {
            foreach ($parked as $row) {
                $db->update('aut_jobs', ['scheduled_on' => '2099-01-01'], ['id' => $row['id']]);
            }
            foreach (['multi-a-', 'multi-z-'] as $i => $prefix) {
                $doc = json_decode(str_replace('example-', $prefix, $template), true, flags: JSON_THROW_ON_ERROR);
                $doc['request_id'] = Text::uuid();
                $json = json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $preview = $catalog->dryRun($token, $json);
                self::assertSame(200, $preview['status'], json_encode($preview));
                $catalog->confirm($token, $json, $preview['confirmation'], $password, 'correction');
                $profile = (int)$db->execute(
                    'SELECT p.id FROM aut_profiles p JOIN exam_versions e ON e.id=p.exam_version_id WHERE e.code=?',
                    [$prefix . '2026'],
                )->fetchColumn(0);
                $db->update('aut_profiles', ['enabled' => 1], ['id' => $profile]);
                $profiles[] = $profile;
                $reserve($night[$i], $profile, $day, 3 - $i);
            }
            $reserve($afterMidnight, $profiles[0], $tomorrow, 1);
            $system(['enabled' => 1, 'daily_question_limit' => 9,
                'skill_version' => str_repeat('f', 40), 'quality_rule_version' => AutQualityRule::BATCH]);

            try {
                $extra($additional, $profiles[0], 1);
                self::fail('The fixed queue is unavailable.');
            } catch (DriveFailure) {
                self::assertSame('RESERVED', $job($additional)['status']);
            }
            $queueUnavailable = false;
            $first = $nightly();
            self::assertSame(['ISSUED', 1, 'nightly', 2], [
                $first['state'], $first['publication_sequence'], $first['publication_kind'], $first['issued'],
            ]);
            self::assertSame('RESERVED', $job($additional)['status']);
            $this->failure('aut017_prior_pending', fn() => $extra($additional, $profiles[0], 1));
            $run->exclusive(fn() => $this->failure('busy', fn() => $extra($additional, $profiles[0], 1)));
            self::assertCount(2, $patches);
            // Compatibility with already issued records without private issuance metadata.
            $db->execute("UPDATE aut_jobs SET issued_conditions=JSON_REMOVE(issued_conditions,
                '$.publication_sequence','$.publication_kind') WHERE request_uuid IN (?,?)", $night);
            $produce('same-day', 'night');
            $original = $receive();
            self::assertSame($night, array_column($original, 'request_id'));
            self::assertSame(['PARTIALLY_COMPLETED', 'FAILED'], array_column($original, 'job_state'));
            self::assertSame([2, 0], array_column(array_column($original, 'counts'), 'registered'));
            $sourceRows = array_map($job, $night);
            $evidence = Aut017History::path($this->work, $original[0]['artifacts']['evidence']);
            self::assertTrue(rename($evidence, $evidence . '.fixture'));
            try {
                $this->failure('aut017_original', fn() => $retry($retryFailed, $night[1]));
                self::assertCount(2, $patches);
            } finally {
                rename($evidence . '.fixture', $evidence);
            }

            $loseAcknowledgment = true;
            try {
                $retry($retryFailed, $night[1]);
                self::fail('The queue write response is unconfirmed.');
            } catch (DriveFailure $failure) {
                self::assertTrue($failure->updateUnconfirmed, $failure->category);
            }
            $failedFixed = json_decode($job($retryFailed)['issued_conditions'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('ISSUING', $job($retryFailed)['status']);
            self::assertSame($night[1], $failedFixed['retry_source_uuid']);
            self::assertSame(2, (int)$job($retryFailed)['question_count']);
            self::assertSame('ALREADY_ISSUED', $nightly()['state']);
            $this->failure('aut017_prior_pending', fn() => $retry($retryPartial, $night[0]));
            self::assertCount(4, $patches);
            $queueUnavailable = $loseAcknowledgment = false;
            $local = $this->work . '/aut017-' . $failedFixed['publication']['queue_original']['sha256Checksum'] . '.json';
            self::assertTrue(rename($local, $local . '.fixture'));
            $run->exclusive(fn() => $this->failure(
                'aut017_unissued',
                fn() => $publication()->recover(Text::uuid(), $day),
            ));
            $run->exclusive(fn() => $this->failure(
                'aut017_date',
                fn() => $publication()->publishAdHoc($additional, $profiles[0], 1, expectedDate: $tomorrow),
            ));
            self::assertCount(4, $patches);
            $restored = $run->exclusive(fn(): array => $publication()->recover($retryFailed, $day));
            self::assertSame(['ISSUED', 2, 'ad_hoc', $failedFixed['day_sha256']], [
                $restored['state'], $restored['publication_sequence'], $restored['publication_kind'],
                $restored['day_sha256'],
            ]);
            self::assertSame(file_get_contents($local . '.fixture'), file_get_contents($local));
            self::assertCount(4, $patches);
            self::assertSame('ALREADY_ISSUED', $retry($retryFailed, $night[1])['state']);
            $this->failure('aut017_request_conflict', fn() => $extra($retryFailed, $profiles[1], 2));

            $produce('all-held', 'failed-retry');
            $registered = $receive();
            self::assertSame([...$night, $retryFailed], array_column($registered, 'request_id'));
            self::assertSame($original, array_slice($registered, 0, 2));
            $this->failure('aut017_retry_exists', fn() => $retry(Text::uuid(), $night[1]));

            $older = $this->work . '/aut017-' . $first['day_sha256'] . '.zip';
            self::assertTrue(rename($older, $older . '.fixture'));
            try {
                $this->failure('aut017_original', fn() => $retry($retryPartial, $night[0]));
                self::assertCount(4, $patches);
            } finally {
                rename($older . '.fixture', $older);
            }
            $versions['aut017-queue-file']--;
            $this->failure('aut017_distribution_unconfirmed', fn() => $retry($retryPartial, $night[0]));
            $versions['aut017-queue-file']++;
            $third = $retry($retryPartial, $night[0]);
            self::assertSame(3, $third['publication_sequence']);
            self::assertSame(1, (int)$job($retryPartial)['question_count']);
            $archive = new ZipArchive();
            $latest = $this->work . '/aut017-' . $third['day_sha256'] . '.zip';
            self::assertTrue($archive->open($latest, ZipArchive::CHECKCONS));
            $this->write($this->work . '/extra-support.zip', $archive->getFromName('support.zip'));
            $archive->close();
            self::assertTrue($archive->open($this->work . '/extra-support.zip', ZipArchive::CHECKCONS));
            $comparison = json_decode($archive->getFromName(SupportArchive::COMPARISON), true, flags: JSON_THROW_ON_ERROR);
            $archive->close();
            self::assertContains('aut017-' . $night[0], array_column($comparison['registered_originals'], 'request_id'));
            foreach ([...$night, $retryFailed] as $uuid) {
                self::assertContains('aut017-' . $uuid, array_column($comparison['rows'], 'request_id'));
            }
            $produce('compare', 'partial-retry');
            $registered = $receive();
            self::assertSame([...$night, $retryFailed, $retryPartial], array_column($registered, 'request_id'));
            self::assertSame(1, $registered[3]['counts']['failed'], json_encode($registered[3]));
            self::assertSame(0, $registered[3]['counts']['registered']);
            self::assertSame($registered, $receive());
            self::assertSame($sourceRows, array_map($job, $night));

            $this->failure('aut017_limit', fn() => $extra(Text::uuid(), $profiles[0], 1));
            $fourth = $extra($additional, $profiles[0], 1);
            self::assertSame(4, $fourth['publication_sequence']);
            // This reservation predates the retries, so ordering by aut_jobs.id would be wrong.
            self::assertLessThan((int)$job($retryFailed)['id'], (int)$job($additional)['id']);
            $produce('all-held', 'extra');
            self::assertSame([...$night, $retryFailed, $retryPartial, $additional], array_column($receive(), 'request_id'));
            $inventory = Aut017Preservation::inspect($db, $this->work, 'staging');
            foreach ([$first, $restored, $third, $fourth] as $issue) {
                $name = 'aut017-' . $issue['day_sha256'] . '.zip';
                self::assertSame($issue['day_sha256'], $inventory['files'][$name]);
            }
            $nextDay = new DateTimeImmutable($tomorrow . ' 00:00:01', new DateTimeZone('Asia/Tokyo'));
            $next = $nightly();
            self::assertSame(['ISSUED', 1, $tomorrow], [
                $next['state'], $next['publication_sequence'], $next['production_date'],
            ]);
            self::assertSame('ISSUED', $job($afterMidnight)['status']);
        } finally {
            foreach ($parked as $row) {
                $db->update('aut_jobs', ['scheduled_on' => $row['scheduled_on']], ['id' => $row['id']]);
            }
            $system(['enabled' => 0, 'daily_question_limit' => 50, 'skill_version' => null, 'quality_rule_version' => null]);
        }
    }

    public function testAut017WorkWithSimulatedAi(): void
    {
        $this->runProducer([]);
    }

    /** @param list<string> $arguments Python acceptance entry point arguments. */
    private function runProducer(array $arguments): void
    {
        $output = [];
        $command = 'PHP_CLI=' . escapeshellarg(PHP_BINARY) . ' python3 -B '
            . escapeshellarg(ROOT . '/tools/content/tests/aut017_acceptance.py') . ' '
            . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1';
        exec($command, $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
    }
}
