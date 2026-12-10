<?php
declare(strict_types=1);

namespace App\Test\Support\Dev008;

use App\Service\Content\ContentExport;
use App\Service\Content\SupportSnapshot;
use App\Service\Drive\DriveFailure;
use App\Service\Drive\SupportArchive;
use App\Test\TestCase\Service\Drive\DriveClientTest;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Database\Exception\QueryException;
use Closure;
use Laminas\Diactoros\Stream;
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
