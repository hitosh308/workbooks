<?php
declare(strict_types=1);

namespace App\Test\Support\Dev008;

use App\Service\Content\ContentExport;
use App\Service\Content\Queue\BatchQueue;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Content\SupportSnapshot;
use App\Service\Drive\DriveFailure;
use App\Service\Drive\DriveRun;
use App\Service\Drive\DriveSettings;
use App\Service\Drive\SupportArchive;
use App\Service\Drive\SupportReceipts;
use App\Service\Drive\SupportRefresh;
use App\Service\MaterialImages;
use App\Test\TestCase\Service\Drive\DriveClientTest;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Database\Exception\QueryException;
use Closure;
use FilesystemIterator;
use Laminas\Diactoros\Stream;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use ZipArchive;

final class SupportSnapshotMysqlTest extends DriveClientTest
{
    private const LIMIT = 33554432;

    private Connection $reader;
    private Connection $writer;

    protected function setUp(): void
    {
        parent::setUp();
        $socket = getenv('DEV004_MYSQL_SOCKET');
        $password = getenv('DEV004_MYSQL_PASSWORD');
        self::assertSame('dev004-isolated', getenv('APP_ENV'));
        self::assertMatchesRegularExpression('~\A/tmp/dev008-ci\.[A-Za-z0-9]+/socket/mysql\.sock\z~', $socket ?: '');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{40}\z/', $password ?: '');
        $config = [
            'driver' => Mysql::class, 'database' => 'dev004_sandbox', 'username' => 'dev004_sandbox',
            'password' => $password, 'persistent' => false, 'unix_socket' => $socket, 'timezone' => 'UTC',
        ];
        $this->reader = new Connection($config);
        $this->writer = new Connection($config);
    }

    public function testRefreshStagesMysqlArchiveAndReconcilesLostPatchResponse(): void
    {
        $this->assertMysqlArchiveUpdate($this->reader);
    }

    #[TestWith(['before_patch', false, 0])]
    #[TestWith(['uncommitted', false, 1])]
    #[TestWith(['committed', true, 1])]
    public function testDailySupportRecoveryKeepsTheSameSnapshot(
        string $fault,
        bool $committed,
        int $firstPatches,
    ): void {
        $this->profile(['support_enabled' => '1', 'max_attempts' => '1']);
        $run = new DriveRun($this->private, 'staging');
        $settings = DriveSettings::load($this->private, 'staging');
        $pending = $this->work . '/' . SupportRefresh::PENDING;
        $previous = $this->results;
        $previousLocal = file_get_contents($this->work . '/support.zip');
        $projection = ['format' => 'aut-comparison-2', 'cutoff' => BatchQueue::now(), 'counts' => [], 'rows' => []];
        $dbReads = 0;
        $prepared = [];
        $refresh = function () use ($run, $settings, $projection, &$dbReads, &$prepared): array {
            return $run->exclusive(function () use ($run, $settings, $projection, &$dbReads, &$prepared): array {
                return SupportRefresh::run(
                    $settings,
                    $run,
                    $this->work,
                    function () use (&$dbReads): Connection {
                        $dbReads++;

                        return $this->reader;
                    },
                    $this->client(...),
                    static function (array $manifest) use (&$prepared): void {
                        $prepared[] = $manifest['snapshot_id'];
                    },
                    $projection,
                );
            });
        };
        $this->override = function (RequestInterface $http) use ($fault, $pending): ?array {
            if (
                $http->getMethod() === 'GET' && basename($http->getUri()->getPath()) === 'support'
                && ($fault === 'before_patch' ? is_file($pending) : $this->patches > 0)
            ) {
                return [503, 'fixture response'];
            }

            return null;
        };
        $this->disconnect = true;
        $this->commit = $committed;
        self::assertTrue($this->failure('transport', $refresh)->retryable);
        self::assertSame($firstPatches, $this->patches);
        self::assertSame($previousLocal, file_get_contents($this->work . '/support.zip'));
        self::assertFileExists($pending);
        $candidate = file_get_contents($pending);
        self::assertIsString($candidate);
        $snapshot = $prepared[0];
        self::assertFileDoesNotExist($this->work . '/support-issuance-' . $snapshot . '.json');
        self::assertSame($committed ? $candidate : $previous, $this->results);

        $this->override = null;
        $this->disconnect = false;
        $this->commit = true;
        if ($fault === 'before_patch') {
            $this->results = 'third remote content';
            $this->failure('support_integrity', $refresh);
            self::assertSame($candidate, file_get_contents($pending));
            self::assertSame(0, $this->patches);
            $this->results = $previous;

            $zip = new ZipArchive();
            self::assertTrue($zip->open($pending));
            self::assertTrue($zip->setArchiveComment('different bytes with the same manifest'));
            self::assertTrue($zip->close());
            self::assertTrue(chmod($pending, 0600));
            $this->failure('support_integrity', $refresh);
            self::assertSame(0, $this->patches);
            $this->write($pending, $candidate);
        }

        // Invoke the daily refresh again with a new client and the preceding run's files.
        $result = $refresh();
        self::assertSame($snapshot, $result['snapshot_id']);
        self::assertSame($committed ? 'verified' : 'updated', $result['result']);
        self::assertSame($firstPatches + ($committed ? 0 : 1), $this->patches);
        self::assertSame([$snapshot], array_values(array_unique($prepared)));
        self::assertSame(1, $dbReads);
        self::assertSame($candidate, $this->results);
        self::assertSame($candidate, file_get_contents($this->work . '/support.zip'));
        self::assertSame(SupportArchive::BATCH, SupportReceipts::readIssuance($this->work, $snapshot)['manifest']['format']);
        self::assertFileDoesNotExist($pending);
        self::assertCount(1, glob($this->work . '/support-issuance-*.json'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testExpiredPendingIsPreservedBeforeAFreshSnapshot(bool $alreadySent): void
    {
        $this->profile(['support_enabled' => '1']);
        $run = new DriveRun($this->private, 'staging');
        $settings = DriveSettings::load($this->private, 'staging');
        $id = str_repeat('a', 32);
        $pending = $this->work . '/' . SupportRefresh::PENDING;
        $this->supportCandidate($pending, $id, '-37 hours');
        $expired = file_get_contents($pending);
        self::assertIsString($expired);
        $base = $this->client()->metadata('support');
        QueueDocument::save($this->work . '/support-publication.json', [
            'target' => ['environment' => 'staging'] + $settings->writable('support'),
            'base' => $base,
            'candidate' => ['snapshot_id' => $id, 'size' => strlen($expired), 'sha256Checksum' => hash('sha256', $expired)],
        ]);
        if ($alreadySent) {
            $this->disconnect = true;
            $sent = $this->client()->update('support', localName: SupportRefresh::PENDING, expectedBase: $base);
            self::assertSame('reconciled', $sent['result']);
            $this->disconnect = false;
        }
        $previousPatches = $this->patches;
        $result = $run->exclusive(fn() => SupportRefresh::run(
            $settings,
            $run,
            $this->work,
            fn() => $this->reader,
            $this->client(...),
            static function (): void {
            },
        ));
        self::assertNotSame($id, $result['snapshot_id']);
        self::assertSame($expired, file_get_contents($this->work . '/support-' . $id . '.zip'));
        self::assertFileDoesNotExist($pending);
        self::assertSame($previousPatches + 1, $this->patches);
        self::assertSame($result['snapshot_id'], SupportReceipts::readIssuance($this->work, $result['snapshot_id'])['manifest']['snapshot_id']);
        self::assertSame($this->results, file_get_contents($this->work . '/support.zip'));
        $expiryReceipt = $this->work . '/support-issuance-' . $id . '.json';
        if ($alreadySent) {
            self::assertSame(hash('sha256', $expired), SupportReceipts::readIssuance($this->work, $id)['zip_sha256']);
        } else {
            self::assertFileDoesNotExist($expiryReceipt);
        }
    }

    public function testLegacyPendingWithConfirmedBaseIsPreservedAndRebuilt(): void
    {
        $this->profile(['support_enabled' => '1']);
        $settings = DriveSettings::load($this->private, 'staging');
        $run = new DriveRun($this->private, 'staging');
        $prior = $this->work . '/support.zip';
        unlink($prior);
        $this->supportCandidate($prior, str_repeat('b', 32));
        $this->results = file_get_contents($prior);
        $manifest = SupportArchive::verify($prior, 'staging', self::LIMIT);
        SupportReceipts::confirm($this->work, $manifest);
        SupportReceipts::confirmIssuance($this->work, $manifest, $this->client()->metadata('support'), 'support-folder');
        $legacy = str_repeat('c', 32);
        $pending = $this->work . '/' . SupportRefresh::PENDING;
        $this->supportCandidate($pending, $legacy);
        $bytes = file_get_contents($pending);

        $result = $run->exclusive(fn() => SupportRefresh::run(
            $settings,
            $run,
            $this->work,
            fn() => $this->reader,
            $this->client(...),
            static function (): void {
            },
        ));

        self::assertNotSame($legacy, $result['snapshot_id']);
        self::assertSame($bytes, file_get_contents($this->work . '/support-' . $legacy . '.zip'));
        self::assertFileDoesNotExist($this->work . '/support-issuance-' . $legacy . '.json');
        self::assertSame(1, $this->patches);
    }

    public function testContentAndCoverageStayOnTheSameReadViewAcrossAConcurrentCommit(): void
    {
        // Deliberately override the session default and intercept the first write after the read view is pinned.
        $this->reader->execute('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $before = (string)ContentExport::stream($this->reader);
        self::assertNotSame(
            $this->reader->execute('SELECT CONNECTION_ID()')->fetchColumn(0),
            $this->writer->execute('SELECT CONNECTION_ID()')->fetchColumn(0),
        );
        $action = function (): void {
            try {
                $this->reader->execute("UPDATE questions SET status='DRAFT' WHERE code='sample-1'");
                self::fail('The snapshot must be read only.');
            } catch (QueryException $error) {
                self::assertStringContainsString('25006', $error->getMessage());
            }
            $this->writer->transactional(static function (Connection $db): void {
                $db->execute("UPDATE questions SET status='SUSPENDED' WHERE code='sample-1'");
                $db->execute("UPDATE certifications SET name='AUT-003 concurrent update' WHERE code='sample-ai'");
                $db->execute("UPDATE question_versions v JOIN questions q ON q.id=v.question_id
                    SET v.body='AUT-003 concurrent body',v.status='SUSPENDED' WHERE q.code='sample-1'");
                $db->execute("UPDATE question_choices c JOIN question_versions v ON v.id=c.question_version_id
                    JOIN questions q ON q.id=v.question_id SET c.body='AUT-003 concurrent choice' WHERE q.code='sample-1' AND c.code='a'");
            });
        };
        $output = new class ($action) extends Stream {
            public function __construct(private ?Closure $action)
            {
                parent::__construct('php://memory', 'w+b');
            }

            public function write($string): int
            {
                if ($this->action !== null) {
                    $action = $this->action;
                    $this->action = null;
                    $action();
                }

                return parent::write($string);
            }
        };

        $expectedCoverage = $this->capture()[1]['coverage'];
        $questions = json_decode($before, true, flags: JSON_THROW_ON_ERROR)['questions'];
        $question = array_column($questions, null, 'code')['sample-1'];
        $cert = $this->writer->execute("SELECT name FROM certifications WHERE code='sample-ai'")->fetchColumn(0);
        try {
            $snapshot = SupportSnapshot::capture($this->reader, $output, self::LIMIT);
            self::assertSame($before, (string)$output);
            self::assertSame($expectedCoverage, $snapshot['coverage']);
            [$newAuthoring, $newSnapshot] = $this->capture();
            self::assertStringContainsString('AUT-003 concurrent body', $newAuthoring);
            self::assertStringContainsString('AUT-003 concurrent choice', $newAuthoring);
            self::assertStringContainsString('AUT-003 concurrent update', $newAuthoring);
            self::assertNotSame($expectedCoverage, $newSnapshot['coverage']);
            self::assertFalse($this->reader->inTransaction());
            self::assertSame('READ-COMMITTED', $this->reader->execute('SELECT @@transaction_isolation')->fetchColumn(0));
        } finally {
            $this->writer->execute("UPDATE questions SET status='PUBLISHED' WHERE code='sample-1'");
            $this->writer->execute("UPDATE certifications SET name=? WHERE code='sample-ai'", [$cert]);
            $this->writer->execute("UPDATE question_versions v JOIN questions q ON q.id=v.question_id
                SET v.body=?,v.status='PUBLISHED' WHERE q.code='sample-1'", [$question['body']]);
            $this->writer->execute(
                "UPDATE question_choices c JOIN question_versions v ON v.id=c.question_version_id
                JOIN questions q ON q.id=v.question_id SET c.body=? WHERE q.code='sample-1' AND c.code='a'",
                [$question['choices'][0]['body']],
            );
        }
    }

    public function testCoverageKeepsVersionsAndDeduplicatesMultidomainInclusions(): void
    {
        $db = $this->writer;
        // Add an inactive version and an unassigned draft in a different certification.
        $db->execute("INSERT INTO questions (certification_id,code,status,created,modified)
            SELECT id,'aut003-cross-cert','DRAFT',UTC_TIMESTAMP(),UTC_TIMESTAMP()
            FROM certifications WHERE code='sample-stopped'");
        try {
            $db->execute("INSERT INTO knowledge_items (code,name,status,created,modified)
                VALUES ('aut003-empty-topic','AUT-003 empty topic','PUBLISHED',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
            $db->execute("INSERT INTO exam_domain_knowledge_items (exam_domain_id,knowledge_item_id)
                SELECT d.id,k.id FROM exam_domains d JOIN exam_versions e ON e.id=d.exam_version_id
                JOIN certifications c ON c.id=e.certification_id
                JOIN knowledge_items k ON k.code='aut003-empty-topic'
                WHERE d.code='basics' AND e.code='2026' AND c.code='sample-ai'");
            $db->execute("INSERT INTO question_versions
                (question_id,version_no,knowledge_item_id,question_type,body,explanation,difficulty,
                    shuffle_enabled,status,content_hash,created,modified)
                SELECT q.id,IF(q.code='sample-1',2,1),k.id,'SINGLE','AUT-003 body','AUT-003 explanation','BASIC',
                    0,IF(q.code='sample-1','SUSPENDED','DRAFT'),UNHEX(REPEAT('ab',32)),UTC_TIMESTAMP(),UTC_TIMESTAMP()
                FROM questions q JOIN knowledge_items k ON k.code='dev004-example-knowledge'
                WHERE q.code IN ('sample-1','aut003-cross-cert')");
            [$authoring, $snapshot] = $this->capture();
            $content = json_decode($authoring, true, flags: JSON_THROW_ON_ERROR);
            $coverage = json_decode($snapshot['coverage'], true, flags: JSON_THROW_ON_ERROR);
            $questions = array_values(array_filter($content['questions'], static fn(array $q): bool => in_array($q['code'], ['sample-1', 'aut003-cross-cert'], true)));
            self::assertCount(3, $questions);
            self::assertContains('SUSPENDED', array_column($questions, 'status'));
            self::assertSame('sample-stopped', array_column($questions, 'certification', 'code')['aut003-cross-cert']);
            self::assertSame(str_repeat('ab', 32), array_column($questions, 'content_hash', 'code')['aut003-cross-cert']);
            self::assertSame(0, $this->bucket($coverage['certifications'], 'certification', 'sample-stopped')['inclusions']);

            $exam = $this->bucket(
                array_values(array_filter(
                    $coverage['exam_versions'],
                    static fn(array $row): bool => $row['certification'] === 'sample-ai',
                )),
                'exam',
                '2026',
            );
            self::assertSame(11, $exam['logical_questions']);
            self::assertSame(11, $exam['versions']);
            self::assertSame(11, $exam['inclusions']);
            self::assertSame(['ACTIVE' => 10, 'SUPERSEDED' => 1], $exam['inclusions_by_status']);
            self::assertSame(7, $exam['published_active_inclusions']);
            $cert = $this->bucket($coverage['certifications'], 'certification', 'sample-ai');
            self::assertSame(11, $cert['logical_questions']);
            self::assertSame(12, $cert['versions']);
            self::assertSame(12, $cert['inclusions']);
            self::assertSame(['DRAFT' => 1, 'PUBLISHED' => 10, 'SUSPENDED' => 1], $cert['versions_by_status']);
            foreach (['basics' => 1, 'intro' => 7] as $domain => $count) {
                $row = $this->bucket($coverage['exam_domains'], 'domain', $domain);
                self::assertSame($count, $row['inclusions']);
                self::assertSame($count, $row['published_active_inclusions']);
            }
            $examKnowledge = array_values(array_filter(
                $coverage['exam_knowledge'],
                static fn(array $row): bool => $row['certification'] === 'sample-ai' && $row['exam'] === '2026',
            ));
            self::assertCount(2, $examKnowledge);
            self::assertSame(11, $this->bucket($examKnowledge, 'knowledge', 'dev004-example-knowledge')['inclusions']);
            self::assertSame(0, $this->bucket($examKnowledge, 'knowledge', 'aut003-empty-topic')['inclusions']);
            $emptyDomainTopic = $this->bucket($coverage['domain_knowledge'], 'knowledge', 'aut003-empty-topic');
            self::assertSame('basics', $emptyDomainTopic['domain']);
            self::assertSame(0, $emptyDomainTopic['versions']);
            $knowledge = $this->bucket($coverage['knowledge_items'], 'knowledge', 'dev004-example-knowledge');
            self::assertSame($snapshot['counts']['questions'], $knowledge['versions']);

            self::assertSame(count($content['questions']), $snapshot['counts']['questions']);
            foreach (['password_hash', 'token_hash', 'storage_path', 'member_id', 'admin_id', 'verification_notes'] as $key) {
                self::assertStringNotContainsString('"' . $key . '"', $authoring . $snapshot['coverage']);
            }
        } finally {
            $db->execute("DELETE v FROM question_versions v JOIN questions q ON q.id=v.question_id
                WHERE q.code='aut003-cross-cert' OR (q.code='sample-1' AND v.version_no=2)");
            $db->execute("DELETE FROM questions WHERE code='aut003-cross-cert'");
            $db->execute("DELETE r FROM exam_domain_knowledge_items r JOIN knowledge_items k ON k.id=r.knowledge_item_id
                WHERE k.code='aut003-empty-topic'");
            $db->execute("DELETE FROM knowledge_items WHERE code='aut003-empty-topic'");
        }
    }

    public function testArchiveIntegrityAndComparisonDigest(): void
    {
        $directory = sys_get_temp_dir() . '/aut003-mysql-' . bin2hex(random_bytes(16));
        self::assertTrue(mkdir($directory, 0700));
        $archive = $directory . '/support.zip';
        $authoring = $directory . '/' . SupportArchive::AUTHORING;
        try {
            $first = SupportArchive::create($this->reader, $directory, 'staging', self::LIMIT);
            self::assertSame($first, SupportArchive::verify($archive, 'staging', self::LIMIT));
            $compressed = filesize($archive);
            self::assertIsInt($compressed);
            $this->archiveFailure('capacity', static fn() => SupportArchive::verify($archive, 'staging', $compressed));
            $this->archiveFailure('environment', static fn() => SupportArchive::verify($archive, 'production', self::LIMIT));
            $this->archiveFailure('capacity', static fn() => SupportArchive::verify($archive, 'staging', 16));
            unlink($archive);
            unlink($authoring);
            $second = SupportArchive::create($this->reader, $directory, 'staging', self::LIMIT);
            self::assertNotSame($first['snapshot_id'], $second['snapshot_id']);
            self::assertNotSame($first['generated_at'], $second['generated_at']);
            self::assertSame($first['comparison_digest'], $second['comparison_digest']);
            $zip = new ZipArchive();
            self::assertTrue($zip->open($archive));
            self::assertTrue($zip->setCompressionName(SupportArchive::AUTHORING, ZipArchive::CM_STORE));
            self::assertTrue($zip->close());
            self::assertSame($second, SupportArchive::verify($archive, 'staging', self::LIMIT));

            unlink($archive);
            unlink($authoring);
            $this->writer->execute("UPDATE exam_questions r JOIN questions q ON q.id=r.question_id
                SET r.status='SUSPENDED' WHERE q.code='sample-5'");
            try {
                $third = SupportArchive::create($this->reader, $directory, 'staging', self::LIMIT);
                self::assertNotSame($first['comparison_digest'], $third['comparison_digest']);
            } finally {
                $this->writer->execute("UPDATE exam_questions r JOIN questions q ON q.id=r.question_id
                    SET r.status='ACTIVE' WHERE q.code='sample-5'");
            }
            self::assertTrue($zip->open($archive));
            $coverage = $zip->getFromName(SupportArchive::COVERAGE);
            self::assertIsString($coverage);
            self::assertTrue($zip->addFromString(SupportArchive::COVERAGE, str_repeat('x', strlen($coverage))));
            self::assertTrue($zip->close());
            $this->archiveFailure('support_integrity', static fn() => SupportArchive::verify($archive, 'staging', self::LIMIT));
            self::assertTrue($zip->open($archive));
            self::assertTrue($zip->deleteName(SupportArchive::AUTHORING));
            self::assertTrue($zip->close());
            $this->archiveFailure('support_integrity', static fn() => SupportArchive::verify($archive, 'staging', self::LIMIT));
        } finally {
            unlink($archive);
            unlink($authoring);
            rmdir($directory);
        }
    }

    /** Both archive formats compare the same bytes while presentation data changes independently. */
    public function testPresentationCatalogAndMaterialImagesDoNotChangeSupportArchives(): void
    {
        $root = sys_get_temp_dir() . '/presentation-mysql-' . bin2hex(random_bytes(16));
        self::assertTrue(mkdir($root, 0700));
        $oldRoot = getenv('QUESTION_MEDIA_ROOT');
        putenv("QUESTION_MEDIA_ROOT=$root");
        $db = $this->writer;
        $driver = $db->getWriteDriver();
        self::assertInstanceOf(Mysql::class, $driver);
        $images = new MaterialImages($db);
        [$exam, $cert] = $db->execute("SELECT e.id,e.certification_id FROM exam_versions e
            LEFT JOIN exam_version_profiles p ON p.exam_version_id=e.id
            ORDER BY e.id LIMIT 1")->fetch('num');
        $png = imagecreatetruecolor(1, 1);
        self::assertNotFalse($png);
        ob_start();
        imagepng($png);
        $bytes = (string)ob_get_clean();
        $directory = "$root/material-images";
        try {
            $before = $this->presentationArchives($root);
            $this->rejectMaterialImage(fn() => $images->store('denied', $bytes, 'Image', 'Unverified', false));
            $this->rejectMaterialImage(fn() => $images->store('wrong-type', 'text', 'Image', 'Fixture license', true));
            self::assertDirectoryDoesNotExist($directory);
            $id = $images->store('presentation-cover', $bytes, 'Cover', 'Fixture license', true);
            $db->execute("INSERT INTO certification_profiles (certification_id,status,created,modified)
                VALUES (?,'PUBLISHED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", [$cert]);
            $db->execute("INSERT INTO exam_version_profiles (exam_version_id,status,created,modified)
                VALUES (?,'PUBLISHED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", [$exam]);
            $db->execute("INSERT INTO exam_occurrences (exam_version_id,code,kind,status,checked_on,official_url,created,modified)
                VALUES (?,'presentation-fixture','CBT','PUBLISHED','2026-01-01','https://example.invalid/exam',
                    UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", [$exam]);
            $db->execute("INSERT INTO materials (code,material_type,title,status,material_image_id,created,modified)
                VALUES ('presentation-book','WORKBOOK','Catalog fixture','PUBLISHED',?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", [$id]);
            $material = (int)$db->execute("SELECT id FROM materials WHERE code='presentation-book'")->fetchColumn(0);
            $db->insert('material_exam_versions', ['material_id' => $material, 'exam_version_id' => $exam]);
            self::assertNull($images->publishedPath($material));
            self::assertSame($before, $this->presentationArchives($root));

            $db->execute("UPDATE certification_profiles SET category='OTHER', category_checked_on='2026-01-01',
                category_source_url='https://example.invalid/profile' WHERE certification_id=?", [$cert]);
            $db->execute("UPDATE exam_version_profiles SET pass_rate_pct=0,pass_exam_year=2025,
                pass_source_url='https://example.invalid/rate',pass_checked_on='2026-01-01',pass_conditions='年度集計'
                WHERE exam_version_id=?", [$exam]);
            $db->execute("UPDATE exam_occurrences SET rolling=1 WHERE code='presentation-fixture'");
            $replacement = $images->store('presentation-cover-v2', $bytes, 'Second cover', 'Fixture license', true);
            $db->update('materials', ['title' => 'Updated', 'material_image_id' => $replacement], ['id' => $material]);
            $db->update('material_images', ['status' => 'PUBLISHED'], ['id' => $replacement]);
            $file = $images->publishedPath($material);
            self::assertIsString($file);
            $inventory = MaterialImages::inventory($driver, $root, true);
            self::assertCount(2, $inventory);
            self::assertSame(array_fill(0, 2, hash('sha256', $bytes)), array_values($inventory));
            self::assertSame($before, $this->presentationArchives($root));

            file_put_contents($file, str_repeat('x', strlen($bytes)));
            $this->rejectMaterialImage(fn() => MaterialImages::inventory($driver, $root, true));
            self::assertNull($images->publishedPath($material));
            unlink($file);
            $this->rejectMaterialImage(fn() => MaterialImages::inventory($driver, $root, true));
            $outside = "$root/other.png";
            file_put_contents($outside, $bytes);
            symlink($outside, $file);
            self::assertNull($images->publishedPath($material));
            $this->rejectMaterialImage(fn() => MaterialImages::inventory($driver, $root, true));
            unlink($file);
            unlink($outside);
            file_put_contents($file, $bytes);
            self::assertSame($inventory, MaterialImages::inventory($driver, $root, true));

            $db->update('certification_profiles', ['status' => 'SUSPENDED'], ['certification_id' => $cert]);
            $db->update('exam_version_profiles', ['status' => 'SUSPENDED'], ['exam_version_id' => $exam]);
            $db->update('exam_occurrences', ['status' => 'SUSPENDED'], ['code' => 'presentation-fixture']);
            $db->update('material_images', ['status' => 'SUSPENDED'], ['id' => $replacement]);
            self::assertNull($images->publishedPath($material));
            $db->update('materials', ['status' => 'SUSPENDED'], ['id' => $material]);
            self::assertSame($before, $this->presentationArchives($root));

            $db->execute("UPDATE exam_questions r JOIN questions q ON q.id=r.question_id
                SET r.status='SUSPENDED' WHERE q.code='sample-5'");
            try {
                $changed = $this->presentationArchives($root);
                self::assertNotSame($before[0][0], $changed[0][0]);
                self::assertNotSame($before[1][0], $changed[1][0]);
            } finally {
                $db->execute("UPDATE exam_questions r JOIN questions q ON q.id=r.question_id
                    SET r.status='ACTIVE' WHERE q.code='sample-5'");
            }
        } finally {
            $db->execute("DELETE x FROM material_exam_versions x JOIN materials m ON m.id=x.material_id
                WHERE m.code='presentation-book'");
            $db->delete('materials', ['code' => 'presentation-book']);
            $db->delete('material_images', ['code IN' => ['presentation-cover', 'presentation-cover-v2']]);
            $db->delete('certification_profiles', ['certification_id' => $cert]);
            $db->delete('exam_version_profiles', ['exam_version_id' => $exam]);
            $db->delete('exam_occurrences', ['code' => 'presentation-fixture']);
            foreach (glob("$directory/*") ?: [] as $path) {
                unlink($path);
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
            unlink("$root/imports/.material-images.lock");
            rmdir("$root/imports");
            rmdir($root);
            putenv($oldRoot === false ? 'QUESTION_MEDIA_ROOT' : "QUESTION_MEDIA_ROOT=$oldRoot");
        }
    }

    /** Inject genuine rollback and lost acknowledgement on an isolated MySQL writer. */
    public function testMaterialImageCommitRecovery(): void
    {
        $root = sys_get_temp_dir() . '/material-retry-' . bin2hex(random_bytes(16));
        $previousRoot = getenv('QUESTION_MEDIA_ROOT');
        putenv("QUESTION_MEDIA_ROOT=$root");
        $driver = $this->writer->getWriteDriver();
        self::assertInstanceOf(Mysql::class, $driver);
        $fault = new class ($driver->config()) extends Mysql {
            public string $case = 'rollback';

            public function commitTransaction(): bool
            {
                if ($this->case === 'rollback') {
                    // Leave the original transaction active for the caller to roll back.
                    return false;
                }
                if (!parent::commitTransaction()) {
                    throw new RuntimeException('Fixture could not commit.');
                }

                throw new RuntimeException('Fixture lost the commit acknowledgement.');
            }
        };
        $failing = new MaterialImages(new Connection(['driver' => $fault]));
        $images = new MaterialImages($this->writer);
        $codes = ['retry-rollback', 'retry-confirm', 'retry-crash'];
        $png = imagecreatetruecolor(1, 1);
        self::assertNotFalse($png);
        ob_start();
        imagepng($png);
        $bytes = (string)ob_get_clean();
        try {
            $this->rejectMaterialImage(fn() => $failing->store($codes[0], $bytes, 'Cover', 'Fixture license', true));
            self::assertFalse($fault->inTransaction());
            self::assertSame([], MaterialImages::inventory($driver, $root, true));

            $fault->case = 'acknowledgement';
            $this->rejectMaterialImage(fn() => $failing->store($codes[1], $bytes, 'Cover', 'Fixture license', true));
            $id = (int)$driver->execute('SELECT id FROM material_images WHERE code=?', [$codes[1]])->fetchColumn(0);
            self::assertGreaterThan(0, $id);
            $committed = MaterialImages::inventory($driver, $root, true);
            self::assertCount(1, $committed);
            self::assertSame($id, $images->store($codes[1], $bytes, 'Cover', 'Fixture license', true));
            $this->rejectMaterialImage(fn() => $images->store($codes[1], $bytes, 'Changed', 'Fixture license', true));
            $fault->case = 'rollback';
            $this->rejectMaterialImage(fn() => $failing->store($codes[1], $bytes, 'Cover', 'Fixture license', true));
            self::assertSame($committed, MaterialImages::inventory($driver, $root, true));

            $this->interruptMaterialImageStore($codes[2], $bytes);
            self::assertFalse($driver->execute('SELECT id FROM material_images WHERE code=?', [$codes[2]])->fetchColumn(0));
            $this->rejectMaterialImage(fn() => MaterialImages::inventory($driver, $root, true));
            $files = glob("$root/material-images/*") ?: [];
            self::assertCount(2, $files);
            $inodes = array_map('fileinode', $files);
            $recovered = $images->store($codes[2], $bytes, 'Cover', 'Fixture license', true);
            self::assertGreaterThan(0, $recovered);
            self::assertSame($inodes, array_map('fileinode', $files));
            self::assertCount(2, MaterialImages::inventory($driver, $root, true));
            self::assertSame($recovered, $images->store($codes[2], $bytes, 'Cover', 'Fixture license', true));

            $pending = "$root/material-images/.pending-interrupted";
            file_put_contents($pending, 'partial');
            $this->rejectMaterialImage(fn() => MaterialImages::inventory($driver, $root, true));
            self::assertSame($id, $images->store($codes[1], $bytes, 'Cover', 'Fixture license', true));
            self::assertFileExists($pending);
        } finally {
            $this->writer->delete('material_images', ['code IN' => $codes]);
            if (is_dir($root)) {
                foreach (['material-images', 'imports'] as $subdirectory) {
                    foreach (new FilesystemIterator("$root/$subdirectory") as $entry) {
                        unlink($entry->getPathname());
                    }
                    rmdir("$root/$subdirectory");
                }
                rmdir($root);
            }
            putenv($previousRoot === false ? 'QUESTION_MEDIA_ROOT' : "QUESTION_MEDIA_ROOT=$previousRoot");
        }
    }

    /** Kill the receipt-less writer once it has written the file but before it can send COMMIT. */
    private function interruptMaterialImageStore(string $code, string $bytes): void
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            require 'config/bootstrap.php';
            $config = Cake\Datasource\ConnectionManager::get('default')->getWriteDriver()->config();
            $driver = new class ($config) extends Cake\Database\Driver\Mysql {
                public function commitTransaction(): bool
                {
                    fwrite(STDOUT, "ready\n");
                    fgets(STDIN);
                    return false;
                }
            };
            $connection = new Cake\Database\Connection(['driver' => $driver]);
            (new App\Service\MaterialImages($connection))->store(
                $argv[1], base64_decode($argv[2], true), 'Cover', 'Fixture license', true,
            );
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-r', $script, $code, base64_encode($bytes)],
            [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        try {
            stream_set_timeout($pipes[1], 10);
            self::assertSame("ready\n", fgets($pipes[1]));
            $this->rejectMaterialImage(fn() => (new MaterialImages($this->writer))
                ->store($code, $bytes, 'Cover', 'Fixture license', true));
            self::assertTrue(proc_terminate($process, 9));
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($process);
        }
    }

    /** @return list<array{mixed,list<string|false>}> Digests and raw ZIP members in matching acquisition conditions. */
    private function presentationArchives(string $directory): array
    {
        $output = [];
        $projection = [
            'format' => 'aut-comparison-2', 'cutoff' => '2026-01-01T00:00:00.000000Z', 'counts' => [], 'rows' => [],
        ];
        foreach ([null, $projection] as $candidate) {
            $manifest = SupportArchive::create($this->reader, $directory, 'staging', self::LIMIT, $candidate);
            $zip = new ZipArchive();
            self::assertTrue($zip->open("$directory/support.zip"));
            $names = [SupportArchive::AUTHORING, SupportArchive::COVERAGE];
            if ($candidate !== null) {
                $names[] = SupportArchive::COMPARISON;
            }
            $output[] = [$manifest['comparison_digest'], array_map($zip->getFromName(...), $names)];
            $zip->close();
            unlink("$directory/support.zip");
            unlink($directory . '/' . SupportArchive::AUTHORING);
        }

        return $output;
    }

    /** Refuse writes and use of inconsistent media without silently accepting an empty result. */
    private function rejectMaterialImage(Closure $operation): void
    {
        try {
            $operation();
            self::fail('An invalid material image was accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Material image', $error->getMessage());
        }
    }

    /** @return array{string,array{acquired_at:string,coverage:string,counts:array<string,int>}} */
    private function capture(): array
    {
        $output = new Stream('php://memory', 'w+b');
        $snapshot = SupportSnapshot::capture($this->reader, $output, self::LIMIT);

        return [(string)$output, $snapshot];
    }

    /**
     * @param list<array<string,mixed>> $buckets Coverage dimension rows.
     * @return array<string,mixed>
     */
    private function bucket(array $buckets, string $key, string $value): array
    {
        foreach ($buckets as $bucket) {
            if ($bucket[$key] === $value) {
                return $bucket;
            }
        }
        self::fail("Missing $key: $value");
    }

    private function archiveFailure(string $category, Closure $operation): void
    {
        try {
            $operation();
            self::fail("Expected $category");
        } catch (DriveFailure $failure) {
            self::assertSame($category, $failure->category);
        }
    }
}
