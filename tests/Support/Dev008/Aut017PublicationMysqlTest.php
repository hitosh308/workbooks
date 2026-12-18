<?php
declare(strict_types=1);

namespace App\Test\Support\Dev008;

use App\Service\Admin\AdminAuth;
use App\Service\Admin\AdminDenied;
use App\Service\Admin\AdminPassword;
use App\Service\Admin\AutProduction;
use App\Service\Admin\CatalogImport;
use App\Service\Content\AutQualityRule;
use App\Service\Deletion\MemberAdmission;
use App\Service\Drive\Aut017Publication;
use App\Service\Drive\DriveFailure;
use App\Service\Drive\DriveRun;
use App\Service\Drive\DriveSettings;
use App\Service\Drive\SupportArchive;
use App\Test\TestCase\Service\Drive\DriveClientTest;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Utility\Text;
use DateTimeImmutable;
use Psr\Http\Message\RequestInterface;
use ZipArchive;

final class Aut017PublicationMysqlTest extends DriveClientTest
{
    private const LIMIT = 33554432;

    /** Use the existing socket-only sandbox and an in-process Drive transport. */
    private function database(): Connection
    {
        $socket = getenv('DEV004_MYSQL_SOCKET');
        $password = getenv('DEV004_MYSQL_PASSWORD');
        self::assertSame('dev004-isolated', getenv('APP_ENV'));
        self::assertMatchesRegularExpression('~\A/tmp/dev008-ci\.[A-Za-z0-9]+/socket/mysql\.sock\z~', $socket ?: '');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{40}\z/', $password ?: '');
        $db = new Connection([
            'driver' => Mysql::class, 'database' => 'dev004_sandbox', 'username' => 'dev004_sandbox',
            'password' => $password, 'persistent' => false, 'unix_socket' => $socket, 'timezone' => 'UTC',
        ]);
        self::assertTrue(MemberAdmission::isolatedDatabase($db));

        return $db;
    }

    public function testAut017FreezesCurrentSettingsAndReconcilesBothFixedFiles(): void
    {
        $db = $this->database();
        $date = '2031-01-06';
        $clock = new DateTimeImmutable('2031-01-05T14:59:59Z');
        $clockRead = static function () use (&$clock): DateTimeImmutable {
            return $clock;
        };
        $this->profile([
            'aut017_enabled' => '1', 'aut017_queue_file_id' => 'aut017-queue-file',
            'aut017_requests_file_id' => 'aut017-requests-file', 'max_attempts' => '1',
        ]);
        $settings = DriveSettings::load($this->private, 'staging');
        $run = new DriveRun($this->private, 'staging');
        $publish = fn(): array => $run->exclusive(fn(): array => (
            new Aut017Publication($this->private, $settings, $run, $db, $this->client(...), $clockRead)
        )->publish());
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
                new Aut017Publication($this->private, $small, $run, $db, $this->client(...), $clockRead)
            )->publish()));
            self::assertSame('RESERVED', $job($dayA)['status']);
            self::assertSame([], $this->history);
            $this->profile([
                'aut017_enabled' => '1', 'aut017_queue_file_id' => 'aut017-queue-file',
                'aut017_requests_file_id' => 'aut017-requests-file', 'max_attempts' => '1',
            ]);

            $remote = ['aut017-requests-file' => '', 'aut017-queue-file' => ''];
            $versions = array_fill_keys(array_keys($remote), 1);
            $sent = $patches = [];
            $mode = 'zip-not-sent';
            $this->override = function (RequestInterface $request) use (
                &$remote,
                &$versions,
                &$sent,
                &$patches,
                &$mode,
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
                    if ($mode === 'zip-not-sent') {
                        self::assertTrue($isZip);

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

                return [200, [
                    'id' => $id, 'trashed' => false, 'parents' => ['support-folder'],
                    'name' => $isZip ? 'aut017-requests.zip' : 'aut017-queue.json',
                    'mimeType' => $isZip ? DriveSettings::ZIP : DriveSettings::JSON,
                    'version' => (string)$versions[$id], 'size' => (string)strlen($remote[$id]),
                    'sha256Checksum' => hash('sha256', $remote[$id]),
                    'properties' => ['workbooks_environment' => 'staging'],
                ]];
            };
            foreach (['zip-not-sent', 'queue-unknown'] as $failureMode) {
                $mode = $failureMode;
                try {
                    $publish();
                    self::fail('Expected interrupted delivery.');
                } catch (DriveFailure $error) {
                    self::assertTrue($error->updateUnconfirmed);
                }
                self::assertSame('ISSUING', $job($dayA)['status']);
                self::assertSame('ISSUING', $job($dayZ)['status']);
                $system(['enabled' => 0]);
                self::assertSame('STOPPED', $publish()['state']);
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

            // Replay the same failure on its original production date to exercise the allowed recovery path.
            $clock = $sameDay;
            self::assertSame('ISSUED', $publish()['state']);
            self::assertSame('ALREADY_ISSUED', $publish()['state']);
            self::assertSame(['aut017-requests-file', 'aut017-requests-file', 'aut017-queue-file'], $patches);
            self::assertSame($sent['aut017-requests-file'][0], $remote['aut017-requests-file']);
            self::assertSame('ISSUED', $job($dayA)['status']);
            self::assertSame('ISSUED', $job($dayZ)['status']);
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
            $clock = $clock->modify('+1 day');
            self::assertNull((new AutProduction($db))->priorIssuingDay($nextDate));
            self::assertSame('ISSUED', $publish()['state']);
            self::assertSame('ISSUED', $job($nextJob)['status']);
            self::assertSame(['aut017-requests-file', 'aut017-queue-file'], array_slice($patches, 3));
            self::assertSame($nextDate, json_decode($remote['aut017-queue-file'], true)['production_date']);
            self::assertSame($priorZip, hash_file('sha256', $this->work . '/aut017-' . $priorZip . '.zip'));
            $clock = $clock->modify('+1 day');
            self::assertSame('IDLE', $publish()['state']);
            self::assertSame($nextDate, json_decode($remote['aut017-queue-file'], true)['production_date']);
        } finally {
            $system(['enabled' => 0, 'skill_version' => null, 'quality_rule_version' => null]);
        }
    }

    /** @param array<string,string> $remote Verified mock files. */
    private function verifyAut017Files(array $remote, string $date): void
    {
        $queue = json_decode($remote['aut017-queue-file'], true, flags: JSON_THROW_ON_ERROR);
        $bytes = $remote['aut017-requests-file'];
        self::assertSame('aut017-queue-1', $queue['format']);
        self::assertSame('staging', $queue['environment']);
        self::assertSame($date, $queue['production_date']);
        self::assertSame('2', $queue['day_zip']['version']);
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
