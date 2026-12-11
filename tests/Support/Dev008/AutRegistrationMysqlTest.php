<?php
declare(strict_types=1);

namespace App\Test\Support\Dev008;

use App\Service\Content\AutContentArchive;
use App\Service\Content\AutContentPackage;
use App\Service\Content\AutRegistration;
use App\Service\Content\AutRegistrationRequest;
use App\Service\Content\ImportPackage;
use App\Service\Content\ImportPlan;
use App\Service\Content\PreregistrationReview;
use App\Service\Content\QuestionContent;
use App\Service\Drive\DriveRun;
use App\Service\Drive\DriveSettings;
use App\Service\Drive\RegistrationDrive;
use App\Service\Drive\SupportArchive;
use App\Service\Drive\SupportReceipts;
use App\Test\TestCase\Service\Drive\DriveClientTest;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Database\Exception\QueryException;
use Cake\Database\StatementInterface;
use Closure;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use ZipArchive;

final class AutRegistrationMysqlTest extends DriveClientTest
{
    private const LIMIT = 33554432;
    private const SCOPE = ['staging', 'FIXTURE-CERT', 'FIXTURE-EXAM'];

    private ?Connection $db = null;
    private array $documents = [];
    private array $support = [];
    private array $upload = [];
    private array $audits = [];
    private bool $ownsMasters = false;

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $db = $this->db;
            $this->removeFixtureRegistrations($db);
            $cert = "(SELECT id FROM certifications WHERE code='FIXTURE-CERT')";
            if ($this->ownsMasters) {
                $exam = "(SELECT id FROM exam_versions WHERE certification_id=$cert)";
                $db->execute("DELETE FROM exam_domain_knowledge_items WHERE exam_domain_id IN
                    (SELECT id FROM exam_domains WHERE exam_version_id IN $exam)");
                $db->execute("DELETE FROM exam_domains WHERE exam_version_id IN $exam");
                $db->execute("DELETE FROM exam_versions WHERE certification_id=$cert");
                $db->execute("DELETE FROM certifications WHERE code='FIXTURE-CERT'");
                $db->execute("DELETE FROM knowledge_items WHERE code='FIXTURE-KNOWLEDGE'");
                $db->execute("DELETE FROM sources WHERE code='FIXTURE-SOURCE'");
            }
        }

        parent::tearDown();
    }

    private function removeFixtureRegistrations(Connection $db): void
    {
        $db->execute('DELETE FROM aut_preregistration_reviews');
        $db->execute('DELETE FROM aut_registration_results');
        $cert = "(SELECT id FROM certifications WHERE code='FIXTURE-CERT')";
        $questions = "(SELECT id FROM questions WHERE certification_id=$cert)";
        $versions = "(SELECT id FROM question_versions WHERE question_id IN $questions)";
        $db->execute("DELETE FROM exam_question_domains WHERE exam_question_id IN
            (SELECT id FROM exam_questions WHERE question_id IN $questions)");
        $db->execute("DELETE FROM exam_questions WHERE question_id IN $questions");
        $db->execute("DELETE FROM question_choices WHERE question_version_id IN $versions");
        $db->execute("DELETE FROM question_version_sources WHERE question_version_id IN $versions");
        $db->execute("DELETE FROM question_versions WHERE question_id IN $questions ORDER BY version_no DESC");
        $db->execute("DELETE FROM questions WHERE certification_id=$cert");
    }

    public function testDraftsEvidenceIdempotencyAndDriveDeliveryFailure(): void
    {
        $this->fixture();
        $first = $this->pack();
        $db = $this->db;
        $old = $db->execute("SELECT id,HEX(content_hash) FROM question_versions WHERE status='PUBLISHED' ORDER BY id")
            ->fetchAll('num');
        $this->commit = false;
        $this->disconnect = true;
        self::assertTrue($this->failure('integrity', fn() => $this->registerPackage())->updateUnconfirmed);
        $result = $this->audits[0];
        self::assertSame('REGISTERED', $result['status']);
        self::assertSame(2, $result['counts']['registered']);
        $saved = $db->execute('SELECT actor,reviews,evidence,duration_ms FROM aut_registration_results')->fetch('assoc');
        self::assertSame('content-drive', $saved['actor']);
        self::assertSame($first['reviews.json'], $saved['reviews']);
        self::assertSame($first['evidence.json'], $saved['evidence']);
        self::assertGreaterThanOrEqual(0, $saved['duration_ms']);

        $actual = $db->execute(
            'SELECT v.id, v.status, i.status AS inclusion, h.production_id, HEX(h.registered_version_hash) AS digest,
             HEX(v.content_hash) AS saved, HEX(h.registered_scope_hash) AS scope_hash, v.approved_quality_review_id
             FROM aut_preregistration_reviews h JOIN question_versions v ON v.id=h.question_version_id
             JOIN exam_questions i ON i.id=h.exam_question_id ORDER BY h.production_id',
        )->fetchAll('assoc');
        self::assertCount(2, $actual);
        foreach ($actual as $row) {
            self::assertSame('DRAFT', $row['status']);
            self::assertSame('DRAFT', $row['inclusion']);
            self::assertSame($row['saved'], $row['digest']);
            self::assertMatchesRegularExpression('/\A[A-F0-9]{64}\z/', $row['scope_hash']);
            self::assertNull($row['approved_quality_review_id']);
        }
        self::assertSame($old, $db->execute(
            "SELECT id,HEX(content_hash) FROM question_versions WHERE status='PUBLISHED' ORDER BY id",
        )->fetchAll('num'));

        $this->commit = true;
        $this->disconnect = false;
        $recovered = $this->registerPackage();
        self::assertSame($result, $recovered['registration']);
        self::assertSame('updated', $recovered['delivery']);
        self::assertSame('current', $this->resend()['result']);
        $remote = json_decode($this->results, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('aut-registration-results-1', $remote['format']);
        self::assertSame([$result], $remote['results']);
        self::assertSame($result, $this->registerPackage(static fn() => self::fail('No queue lookup on replay'))['registration']);
        self::assertSame(2, $this->patches);

        $this->pack(comment: 'Different compressed bytes');
        $this->commit = false;
        $this->disconnect = true;
        self::assertTrue($this->failure('integrity', fn() => $this->registerPackage())->updateUnconfirmed);
        self::assertSame([$result], json_decode($this->results, true, flags: JSON_THROW_ON_ERROR)['results']);
        $this->commit = true;
        $this->disconnect = false;
        self::assertSame('updated', $this->resend()['result']);
        self::assertSame('package_collision', $this->registerPackage()['registration']['error']);
        $this->documents['manifest.json']['package_id'] = 'dc02920b-715f-4000-b50a-9e105ec88825';
        $this->pack();
        self::assertSame('request_registered', $this->registerPackage()['registration']['error']);
        $remote = json_decode($this->results, true, flags: JSON_THROW_ON_ERROR)['results'];
        self::assertSame($result, $remote[0]);
        self::assertSame(['REGISTERED', 'REJECTED', 'REJECTED'], array_column($remote, 'status'));
        self::assertSame(2, $this->reviewCount());

        // A restored DB older than its Drive mirror may not replace the unseen result.
        $remote[2]['request_id'] = 'NEWER-EXTERNAL-RESULT';
        $this->results = self::encode(['format' => 'aut-registration-results-1', 'environment' => 'staging', 'results' => $remote]);
        $this->failure('results_conflict', fn() => $this->resend());
    }

    public function testRestoredDatabaseRejectsBothOriginalAndNewPackageBeforeWrites(): void
    {
        $this->fixture();
        $db = $this->db;
        $this->pack();
        $before = $this->registrationCounts($db);
        self::assertSame('REGISTERED', $this->registerPackage()['registration']['status']);
        $remote = $this->results;
        $patches = $this->patches;

        // Restore the fixture's registered rows to their pre-registration state and keep Drive at its later state.
        $db->transactional($this->removeFixtureRegistrations(...));
        self::assertSame($before, $this->registrationCounts($db));
        $this->failure('results_conflict', fn() => $this->registerPackage());
        self::assertSame($before, $this->registrationCounts($db));

        $this->documents['manifest.json']['package_id'] = 'f2bce5e4-ed38-4660-b8e7-3434c75c0934';
        $this->documents['manifest.json']['request_id'] = 'NEW-REQUEST-AFTER-RESTORE';
        $this->pack();
        $this->failure('results_conflict', fn() => $this->registerPackage());
        self::assertSame($before, $this->registrationCounts($db));
        self::assertSame($remote, $this->results);
        self::assertSame($patches, $this->patches);
        self::assertCount(1, $this->audits);
    }

    public function testPreflightRejectsConflictingResultsAndInvalidEnvelopes(): void
    {
        $this->fixture();
        $this->pack();
        $original = $this->registerPackage()['registration'];
        $ledger = json_decode($this->results, true, flags: JSON_THROW_ON_ERROR);
        $before = $this->registrationCounts($this->db);
        $this->documents['manifest.json']['package_id'] = '2142240b-9cb3-4d3c-8d94-51d655d246c6';
        $this->documents['manifest.json']['request_id'] = 'NEW-REQUEST-WITH-CONFLICT';
        $this->pack();

        $changed = ['request_id' => 'ANOTHER-REQUEST'] + $original;
        $wrongListType = ['registered' => (object)$original['registered']] + $original;
        foreach (
            [
            self::encode(['results' => [$changed]] + $ledger),
            self::encode(['results' => [$wrongListType]] + $ledger),
            self::encode(['results' => [$original, $original]] + $ledger),
            self::encode(['results' => (object)[]] + $ledger),
            self::encode(['environment' => 'production'] + $ledger),
            self::encode(['format' => 'unknown-format'] + $ledger),
            '{"format":',
            ] as $remote
        ) {
            $this->results = $remote;
            $this->failure('results_conflict', fn() => $this->registerPackage());
            self::assertSame($before, $this->registrationCounts($this->db));
            self::assertSame($remote, $this->results);
        }
        self::assertSame(1, $this->patches);
        self::assertCount(1, $this->audits);
    }

    public function testDeliveryRechecksDriveAfterCommit(): void
    {
        $this->fixture();
        $this->pack();
        $changed = '{"format":"another-ledger"}';
        $this->failure('results_conflict', fn() => $this->registerPackage(afterRecord: function () use ($changed): void {
            $this->results = $changed;
        }));
        self::assertSame(2, $this->reviewCount());
        self::assertSame('REGISTERED', $this->audits[0]['status']);
        self::assertSame($changed, $this->results);
        self::assertSame(0, $this->patches);
    }

    public function testUntrustedScopeAndUnapprovedRuleAreRejectedBeforeContentWrites(): void
    {
        $this->fixture();
        foreach (
            [
            'environment' => ['production', 'request_mismatch'],
            'requestId' => ['OTHER-REQUEST', 'request_mismatch'],
            'runId' => ['OTHER-RUN', 'request_mismatch'],
            'certification' => ['OTHER-CERT', 'package_invalid'],
            'exam' => ['OTHER-EXAM', 'package_invalid'],
            'requested' => [3, 'request_mismatch'],
            'driveFileId' => ['package2', 'request_mismatch'],
            'driveVersion' => ['99', 'request_mismatch'],
            'zipSha256' => [str_repeat('0', 64), 'request_mismatch'],
            'rule' => ['UNAPPROVED', 'rule_unapproved'],
            'externalEvidenceVerified' => [false, 'external_evidence'],
            'snapshotId' => [str_repeat('0', 32), 'support_receipt'],
            ] as $field => [$value, $error]
        ) {
            $this->pack(comment: $field);
            $result = $this->registerPackage(fn($record) => $this->request($record, [$field => $value]))['registration'];
            self::assertSame($error, $result['error'], $field);
            self::assertSame(0, $result['counts']['registered']);
        }
        self::assertSame(0, $this->reviewCount());
        self::assertSame(0, $this->questionCount());
    }

    public function testMissingMastersAreHeldAndLatestDigestPreventsRegistration(): void
    {
        $this->fixture(seed: false);
        $this->pack();
        self::assertSame('draft_conflict', $this->registerPackage()['registration']['error']);
        self::assertSame(0, $this->questionCount());
        $this->seedMasters();
        $this->documents['manifest.json']['package_id'] = 'dc02920b-715f-4000-b50a-9e105ec88825';
        $this->pack(comment: 'Database changed after the support snapshot');
        self::assertSame('support_stale', $this->registerPackage()['registration']['error']);
        self::assertSame(0, $this->reviewCount());
    }

    public function testMasterChangesAndMissingPersistedScopeLeaveNoDrafts(): void
    {
        $this->fixture();
        $certification = &$this->documents['content.json']['certifications'][0];
        $original = $certification['name'];
        $certification['name'] = '自動登録では更新不可';
        $certification['update'] = true;
        $this->pack();
        self::assertSame('draft_conflict', $this->registerPackage()['registration']['error']);
        self::assertSame($original, $this->db->execute(
            "SELECT name FROM certifications WHERE code='FIXTURE-CERT'",
        )->fetchColumn(0));

        $certification['name'] = $original;
        unset($certification['update']);
        $this->documents['manifest.json']['package_id'] = '4b0920e0-f9de-4bbc-8d93-17a740625fd3';
        $domain = &$this->documents['content.json']['exam_domains'][0];
        unset($domain['knowledge']);
        $this->db->execute("DELETE l FROM exam_domain_knowledge_items l
            JOIN exam_domains d ON d.id=l.exam_domain_id WHERE d.code='FIXTURE-DOMAIN'");
        $this->captureSupport();
        $this->pack();
        self::assertSame('draft_scope', $this->registerPackage()['registration']['error']);
        self::assertSame(0, $this->questionCount());
        self::assertSame(0, $this->reviewCount());
    }

    public function testOnlyTheNextVersionCanBeRegisteredAndPreviouslyPublishedVersionIsPreserved(): void
    {
        $this->fixture();
        $this->pack();
        $first = $this->registerPackage()['registration'];
        $code = $first['registered'][0]['question_code'];
        $db = $this->db;
        $db->execute("UPDATE questions SET status='PUBLISHED' WHERE code=?", [$code]);
        $db->execute("UPDATE question_versions v JOIN questions q ON q.id=v.question_id SET v.status='PUBLISHED'
            WHERE q.code=?", [$code]);
        $db->execute("UPDATE exam_questions i JOIN questions q ON q.id=i.question_id SET i.status='ACTIVE'
            WHERE q.code=?", [$code]);
        $published = $db->execute('SELECT v.* FROM question_versions v JOIN questions q ON q.id=v.question_id
            WHERE q.code=?', [$code])->fetch('assoc');
        $this->captureSupport();

        $manifest = &$this->documents['manifest.json'];
        $manifest['package_id'] = 'ab22f55a-60ae-4bf3-8d3d-52fb9d311773';
        $manifest['request_id'] = 'SUCCESSOR-REQUEST';
        $manifest['counts'] = ['requested' => 1, 'produced' => 1, 'passed' => 1, 'held' => 0, 'failed' => 0];
        $content = &$this->documents['content.json'];
        $content['questions'] = [$content['questions'][0]];
        $content['exam_questions'] = [$content['exam_questions'][0]];
        $content['manifest']['expected_counts']['questions'] = $content['manifest']['expected_counts']['exam_questions'] = 1;
        $this->documents['reviews.json']['reviews'] = [$this->documents['reviews.json']['reviews'][0]];
        $this->documents['evidence.json']['items'] = [$this->documents['evidence.json']['items'][0]];
        $question = &$content['questions'][0];
        unset($question['local_id']);
        $question['code'] = $content['exam_questions'][0]['question'] = $code;
        $question['update'] = true;
        $question['change_type'] = 'MINOR';
        $question['change_reason'] = '架空の解説を追記。';
        $question['explanation'] .= "\n\n架空の追記。";
        $question['version_no'] = $content['exam_questions'][0]['version_no'] = 3;
        $this->pack();
        self::assertSame('draft_conflict', $this->registerPackage()['registration']['error']);

        $manifest['package_id'] = '903dd10d-0d14-4ba6-8c46-a3811fed5c42';
        $question['version_no'] = $content['exam_questions'][0]['version_no'] = 2;
        $this->pack();
        $next = $this->registerPackage()['registration'];
        self::assertSame('REGISTERED', $next['status']);
        self::assertEquals([['version_no' => 2, 'question_code' => $code]], $next['registered']);
        self::assertSame($published, $db->execute('SELECT * FROM question_versions WHERE id=?', [$published['id']])
            ->fetch('assoc'));
        self::assertSame('ACTIVE', $db->execute(
            'SELECT status FROM exam_questions WHERE question_version_id=?',
            [$published['id']],
        )->fetchColumn(0));
        self::assertSame($published['id'], $db->execute('SELECT v.predecessor_version_id FROM question_versions v
            JOIN questions q ON q.id=v.question_id WHERE q.code=? AND v.version_no=2 AND v.status=\'DRAFT\'', [$code])
            ->fetchColumn(0));

        $this->captureSupport();
        $manifest['package_id'] = '84899c3b-abe0-4c7f-ba86-2fa44c40e2c8';
        $manifest['request_id'] = 'DIFFERENT-REQUEST';
        $this->pack();
        self::assertSame('draft_conflict', $this->registerPackage()['registration']['error']);
        self::assertSame(3, $this->reviewCount());
    }

    public function testFailureOnSecondEvidenceInsertRollsBackFirstDraftAndReceipt(): void
    {
        $this->fixture();
        $this->pack();
        $db = $this->db;
        $db->execute("ALTER TABLE aut_preregistration_reviews
            ADD CONSTRAINT ck_fixture_second CHECK (production_id <> 'PRODUCTION-2')");
        try {
            $this->failure('database_retry', fn() => $this->registerPackage());
            self::assertSame(0, $this->reviewCount());
            self::assertSame(0, $this->questionCount());
            self::assertSame(0, (int)$db->execute('SELECT COUNT(*) FROM aut_registration_results')->fetchColumn(0));
            self::assertSame(0, $this->patches);
        } finally {
            $db->execute('ALTER TABLE aut_preregistration_reviews DROP CHECK ck_fixture_second');
        }
        self::assertSame('REGISTERED', $this->registerPackage()['registration']['status']);
    }

    public function testLostCommitResponseIsReconciledAndContentWritersCannotInterleave(): void
    {
        $driver = new class ($this->config()) extends Mysql {
            public bool $loseCommit = false;
            public ?Closure $beforePlanning = null;

            public function execute(string $sql, array $params = [], array $types = []): StatementInterface
            {
                if ($this->beforePlanning !== null && str_contains($sql, 'CAST(v.body AS BINARY)')) {
                    $check = $this->beforePlanning;
                    $this->beforePlanning = null;
                    $check();
                }

                return parent::execute($sql, $params, $types);
            }

            public function commitTransaction(): bool
            {
                $result = parent::commitTransaction();
                if ($this->loseCommit) {
                    $this->loseCommit = false;
                    $this->disconnect();
                    throw new RuntimeException('Fixture disconnected after commit.');
                }

                return $result;
            }
        };
        $this->fixture(driver: $driver);
        $this->pack();
        $other = new Connection($this->config());
        $other->execute('SET SESSION innodb_lock_wait_timeout=1');
        $this->db->execute('SET SESSION innodb_lock_wait_timeout=1');
        $other->begin();
        $other->execute('SELECT id FROM aut_registration_results FORCE INDEX(PRIMARY) FOR UPDATE')->closeCursor();
        try {
            $this->failure('database_retry', fn() => $this->registerPackage());
        } finally {
            $other->rollback(true);
        }

        $blocked = [];
        $driver->beforePlanning = static function () use ($other, &$blocked): void {
            foreach (
                [
                "UPDATE exam_versions SET name='Concurrent admin update' WHERE code='FIXTURE-EXAM'",
                "INSERT INTO knowledge_items(code,name,status,created,modified)
                 VALUES ('CONCURRENT-MASTER','Race','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
                ] as $sql
            ) {
                try {
                    $other->execute($sql);
                    self::fail('Concurrent content write was allowed after the comparison.');
                } catch (QueryException $failure) {
                    self::assertStringContainsString('Lock wait timeout exceeded', $failure->getMessage());
                    $blocked[] = $sql;
                }
            }
        };
        $driver->loseCommit = true;
        $saved = $this->registerPackage()['registration'];
        self::assertCount(2, $blocked);
        self::assertSame('REGISTERED', $saved['status']);
        self::assertSame($saved, $this->registerPackage()['registration']);
        self::assertSame(2, $this->reviewCount());
    }

    public function testTerminatedWorkerLeavesNoPartialRegistrationAndCanBeResent(): void
    {
        $this->fixture();
        $this->pack();
        $file = $this->upload + ['id' => 'package1', 'mimeType' => DriveSettings::ZIP];
        $file['size'] = (int)$file['size'];
        $request = $this->request($file);
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            require 'config/bootstrap.php';
            $config = Cake\Datasource\ConnectionManager::get('default')->config();
            $driver = new class ($config) extends Cake\Database\Driver\Mysql {
                public function execute(string $sql, array $params = [], array $types = []): Cake\Database\StatementInterface
                {
                    $result = parent::execute($sql, $params, $types);
                    if (str_contains($sql, 'INSERT INTO aut_preregistration_reviews')) {
                        fwrite(STDOUT, "draft and receipt written\n");
                        sleep(30);
                    }
                    return $result;
                }
            };
            $db = new Cake\Database\Connection(['driver' => $driver] + $config);
            $record = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
            $request = new App\Service\Content\AutRegistrationRequest(
                ...json_decode($argv[3], true, flags: JSON_THROW_ON_ERROR)
            );
            App\Service\Content\AutRegistration::process(
                $db, $argv[1], $argv[1] . '/completion.zip', 'staging', $record, 33554432,
                static fn() => $request, static fn() => null
            );
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-r', $script, $this->work, self::encode($file), self::encode((array)$request)],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            ROOT,
        );
        self::assertIsResource($process);
        try {
            stream_set_timeout($pipes[1], 6);
            self::assertSame("draft and receipt written\n", fgets($pipes[1]));
            self::assertSame(0, $this->questionCount());
            self::assertSame(0, $this->reviewCount());
        } finally {
            proc_terminate($process, 9);
            fclose($pipes[1]);
            proc_close($process);
        }
        self::assertSame('REGISTERED', $this->registerPackage()['registration']['status']);
        self::assertSame(2, $this->reviewCount());
    }

    public function testCLIAdmissionStaysClosedAndMaintenanceStopsBeforeAnyHTTP(): void
    {
        $run = new DriveRun($this->private, 'staging');
        $register = fn() => $run->exclusive(fn() => RegistrationDrive::register(
            DriveSettings::load($this->private, 'staging'),
            $run,
            $this->work,
            'package1',
            static fn() => self::fail('No database may be contacted'),
            static fn() => self::fail('No Drive may be contacted'),
            null,
            static fn() => self::fail('No result may be recorded'),
        ));
        $this->failure('registration_disabled', $register);
        $this->profile(['registration_enabled' => '1']);
        $this->failure('registration_disabled', $register);
        $this->write($this->private . '/write-window', '');
        $this->failure('maintenance', $register);
        self::assertSame([], $this->history);
    }

    /** @return array<string,mixed> */
    private function config(): array
    {
        $socket = getenv('DEV004_MYSQL_SOCKET');
        self::assertSame('dev004-isolated', getenv('APP_ENV'));
        self::assertMatchesRegularExpression('~\A/tmp/dev008-ci\.[A-Za-z0-9]+/socket/mysql\.sock\z~', $socket ?: '');

        return [
            'driver' => Mysql::class, 'database' => 'dev004_sandbox', 'username' => 'dev004_sandbox',
            'password' => getenv('DEV004_MYSQL_PASSWORD'), 'persistent' => false, 'unix_socket' => $socket,
            'timezone' => 'UTC',
        ];
    }

    private function fixture(bool $seed = true, ?Mysql $driver = null): void
    {
        $this->db = new Connection(($driver !== null ? ['driver' => $driver] : []) + $this->config());
        AutRegistration::requireIsolatedDatabase($this->db);
        $archive = AutContentArchive::read(ROOT . '/tools/content/examples/aut-004/completion.zip');
        $this->documents = array_map(static fn($bytes) => json_decode($bytes, true, flags: JSON_THROW_ON_ERROR), $archive['files']);
        if ($seed) {
            $this->seedMasters();
        }
        $this->captureSupport();
        $this->profile(['registration_enabled' => '1']);
    }

    private function captureSupport(): void
    {
        $dir = $this->work . '/snapshot-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($dir, 0700));
        $support = SupportArchive::create($this->db, $dir, 'staging', self::LIMIT);
        // Replay the synthetic AUT-004 review timeline against a fixture snapshot of the current DB.
        $this->support = array_intersect_key($this->documents['manifest.json']['support'], [
            'acquired_at' => true, 'generated_at' => true,
        ]) + $support;
        SupportReceipts::confirm($this->work, $this->support);
    }

    private function seedMasters(): void
    {
        $content = $this->documents['content.json'];
        $content['manifest']['expected_counts']['questions'] = 0;
        $content['manifest']['expected_counts']['exam_questions'] = 0;
        $content['questions'] = $content['exam_questions'] = [];
        $this->db->transactional(static function (Connection $db) use ($content): void {
            $plan = new ImportPlan($db, ImportPackage::readJson(self::encode($content)));
            self::assertSame([], $plan->issues);
            $plan->apply();
        });
        $this->ownsMasters = true;
    }

    /** @return array<string,string> Exact archived documents. */
    private function pack(string $comment = ''): array
    {
        $docs = $this->documents;
        $manifest = &$docs['manifest.json'];
        $content = &$docs['content.json'];
        $content['manifest']['package_id'] = $manifest['package_id'];
        $manifest['support'] = array_intersect_key($this->support, $manifest['support']) + $manifest['support'];
        $source = $this->support['files'][SupportArchive::AUTHORING]['sha256'];
        $coverage = $this->support['files'][SupportArchive::COVERAGE]['sha256'];
        $count = $this->support['counts']['questions'];
        $identity = array_intersect_key($manifest, $docs['reviews.json']);
        $docs['reviews.json'] = $identity + $docs['reviews.json'];
        $docs['reviews.json']['format'] = 'aut-reviews-1';
        $docs['evidence.json'] = $identity + $docs['evidence.json'];
        $docs['evidence.json']['format'] = 'aut-evidence-1';
        $docs['evidence.json']['support'] = [
            'identity' => $manifest['support'], 'environment' => 'staging',
            'authoring_sha256' => $source, 'coverage_sha256' => $coverage, 'registered_versions' => $count,
        ];
        foreach ($docs['reviews.json']['reviews'] as $index => &$review) {
            $question = $content['questions'][$index];
            $review['target']['import_id'] = $question['local_id'] ?? $question['code'];
            $review['target']['import_version_no'] = $question['version_no'];
            $review['target']['content_hash'] = QuestionContent::registrationDigest($question);
            $review['target']['scope_hash'] = AutContentPackage::scopeDigest(
                AutContentPackage::masterDigest($content),
                $question,
                $content['exam_questions'][$index],
                $manifest,
            );
            $item = &$docs['evidence.json']['items'][$index];
            $item['target'] = $review['target'];
            $item['duplicate_checks']['registered']['sha256'] = $source;
            $item['duplicate_checks']['registered']['count'] = $count;
            $history = &$item['history'][0];
            $history['scope_hash'] = $review['target']['scope_hash'];
            $history['content_hash'] = $review['target']['content_hash'];
            $history['support_sha256'] = ImportPackage::digest($manifest['support']);
            $history['answer_sha256'] = $review['answer_sha256'] = PreregistrationReview::answerDigest($review, $item, $history);
            $history['review_sha256'] = ImportPackage::digest($review);
            $history['disclosure_sha256'] = PreregistrationReview::disclosureDigest($review, $item, $question);
        }
        unset($review, $item, $history);
        $files = array_map(self::encode(...), array_diff_key($docs, ['manifest.json' => true]));
        $manifest['files'] = array_map(static fn($bytes) => ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], $files);
        $files = ['manifest.json' => self::encode($manifest)] + $files;
        $path = $this->work . '/completion.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($files as $name => $bytes) {
            self::assertTrue($zip->addFromString($name, $bytes));
        }
        self::assertTrue($zip->setArchiveComment($comment));
        self::assertTrue($zip->close());

        $bytes = file_get_contents($path);
        self::assertIsString($bytes);
        $this->upload = [
            'size' => (string)strlen($bytes), 'sha256Checksum' => hash('sha256', $bytes), 'version' => '9',
        ];
        $this->override = function (RequestInterface $request) use ($bytes): ?array {
            self::assertFalse($this->db->inTransaction());
            self::assertFalse($this->db->getWriteDriver()->inTransaction());
            if ($request->getMethod() !== 'GET' || basename($request->getUri()->getPath()) !== 'package1') {
                return null;
            }

            return [200, str_contains($request->getUri()->getQuery(), 'alt=media')
                ? $bytes : $this->upload + $this->record('package1')];
        };

        return $files;
    }

    private function registerPackage(?Closure $request = null, ?Closure $afterRecord = null): array
    {
        $settings = DriveSettings::load($this->private, 'staging');
        $run = new DriveRun($this->private, 'staging');

        return $run->exclusive(fn() => RegistrationDrive::register(
            $settings,
            $run,
            $this->work,
            'package1',
            fn() => $this->db,
            $this->client(...),
            $request ?? $this->request(...),
            function (array $result) use ($afterRecord): void {
                self::assertFalse($this->db->inTransaction());
                $this->audits[] = $result;
                $afterRecord?->__invoke();
            },
        ));
    }

    private function resend(): array
    {
        $run = new DriveRun($this->private, 'staging');

        return $run->exclusive(fn() => RegistrationDrive::resend(
            DriveSettings::load($this->private, 'staging'),
            $this->db,
            $this->client(),
            $this->work,
        ));
    }

    private function request(array $record, array $changes = []): AutRegistrationRequest
    {
        return new AutRegistrationRequest(...$changes + [
            'environment' => self::SCOPE[0],
            'certification' => self::SCOPE[1],
            'exam' => self::SCOPE[2],
            'requestId' => $this->documents['manifest.json']['request_id'],
            'runId' => $this->documents['manifest.json']['run_id'],
            'requested' => $this->documents['manifest.json']['counts']['requested'],
            'rule' => AutContentPackage::RULE_VERSION,
            'driveFileId' => $record['id'],
            'driveVersion' => $record['version'],
            'zipSha256' => $record['sha256Checksum'],
            'snapshotId' => $this->support['snapshot_id'],
            'externalEvidenceVerified' => true,
        ]);
    }

    /** @return array<string,int> */
    private function registrationCounts(Connection $db): array
    {
        $counts = [];
        foreach (
            [
            'questions', 'question_versions', 'question_choices', 'question_version_sources', 'exam_questions',
            'exam_question_domains', 'aut_preregistration_reviews', 'aut_registration_results',
            ] as $table
        ) {
            $counts[$table] = (int)$db->execute("SELECT COUNT(*) FROM $table")->fetchColumn(0);
        }

        return $counts;
    }

    private function reviewCount(): int
    {
        return (int)$this->db->execute('SELECT COUNT(*) FROM aut_preregistration_reviews')->fetchColumn(0);
    }

    private function questionCount(): int
    {
        return (int)$this->db->execute(
            "SELECT COUNT(*) FROM questions q JOIN certifications c ON c.id=q.certification_id WHERE c.code='FIXTURE-CERT'",
        )->fetchColumn(0);
    }

    private static function encode(array $array): string
    {
        return json_encode($array, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
