<?php
declare(strict_types=1);

namespace App\Test\TestCase\Database;

use App\Model\Entity\Source;
use App\Model\Table\CategoriesTable;
use App\Model\Table\KnowledgeItemsTable;
use App\Model\Table\SourcesTable;
use App\Service\Question\ExplanationService;
use App\Service\Question\QuestionReader;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\Locator\TableLocator;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use DomainException;
use Migrations\Migrations;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

#[Group('dev004-foundation')]
final class FoundationTest extends TestCase
{
    use IntegrationTestTrait;

    private const CONNECTION = 'dev004';
    private const TABLES = ['categories', 'knowledge_items', 'sources'];

    private const EXPECTED_COLUMNS = [
        ['categories', 'id', 'bigint unsigned', 'NO', null, 'auto_increment', null],
        ['categories', 'code', 'varchar(64)', 'NO', null, '', 'utf8mb4_0900_bin'],
        ['categories', 'name', 'varchar(255)', 'NO', null, '', 'utf8mb4_0900_ai_ci'],
        ['categories', 'parent_id', 'bigint unsigned', 'YES', null, '', null],
        ['categories', 'sort_order', 'int unsigned', 'NO', '0', '', null],
        ['categories', 'status', 'varchar(32)', 'NO', null, '', 'utf8mb4_0900_ai_ci'],
        ['categories', 'created', 'datetime(6)', 'NO', null, '', null],
        ['categories', 'modified', 'datetime(6)', 'NO', null, '', null],
        ['knowledge_items', 'id', 'bigint unsigned', 'NO', null, 'auto_increment', null],
        ['knowledge_items', 'code', 'varchar(64)', 'NO', null, '', 'utf8mb4_0900_bin'],
        ['knowledge_items', 'name', 'varchar(255)', 'NO', null, '', 'utf8mb4_0900_ai_ci'],
        ['knowledge_items', 'description', 'text', 'YES', null, '', 'utf8mb4_0900_ai_ci'],
        ['knowledge_items', 'status', 'varchar(32)', 'NO', null, '', 'utf8mb4_0900_ai_ci'],
        ['knowledge_items', 'created', 'datetime(6)', 'NO', null, '', null],
        ['knowledge_items', 'modified', 'datetime(6)', 'NO', null, '', null],
        ['sources', 'id', 'bigint unsigned', 'NO', null, 'auto_increment', null],
        ['sources', 'code', 'varchar(64)', 'NO', null, '', 'utf8mb4_0900_bin'],
        ['sources', 'title', 'varchar(255)', 'NO', null, '', 'utf8mb4_0900_ai_ci'],
        ['sources', 'source_type', 'varchar(32)', 'NO', null, '', 'utf8mb4_0900_ai_ci'],
        ['sources', 'publisher', 'varchar(255)', 'NO', null, '', 'utf8mb4_0900_ai_ci'],
        ['sources', 'url', 'varchar(2048)', 'NO', null, '', 'utf8mb4_0900_ai_ci'],
        ['sources', 'edition', 'varchar(255)', 'YES', null, '', 'utf8mb4_0900_ai_ci'],
        ['sources', 'published_at', 'date', 'YES', null, '', null],
        ['sources', 'checked_at', 'datetime(6)', 'YES', null, '', null],
        ['sources', 'status', 'varchar(32)', 'NO', null, '', 'utf8mb4_0900_ai_ci'],
        ['sources', 'notes', 'text', 'YES', null, '', 'utf8mb4_0900_ai_ci'],
        ['sources', 'created', 'datetime(6)', 'NO', null, '', null],
        ['sources', 'modified', 'datetime(6)', 'NO', null, '', null],
    ];

    public function testMigrationsSchemaSeedAndOrm(): void
    {
        if (getenv('APP_ENV') !== 'dev004-isolated') {
            self::markTestSkipped('Use tests/Support/Dev004/run-mysql.sh for the isolated MySQL suite.');
        }

        $socket = getenv('DEV004_MYSQL_SOCKET');
        $password = getenv('DEV004_MYSQL_PASSWORD');
        self::assertIsString($socket);
        self::assertMatchesRegularExpression('~^/tmp/dev004-ci\.[A-Za-z0-9]+/socket/mysql\.sock$~D', $socket);
        self::assertNotSame('', $password);
        self::assertIsString($password);

        ConnectionManager::setConfig(self::CONNECTION, [
            'className' => Connection::class,
            'driver' => Mysql::class,
            'unix_socket' => $socket,
            'username' => 'dev004_sandbox',
            'password' => $password,
            'database' => 'dev004_sandbox',
            'encoding' => 'utf8mb4',
            'timezone' => '+00:00',
        ]);
        $db = ConnectionManager::get(self::CONNECTION);
        self::assertInstanceOf(Connection::class, $db);
        try {
            self::assertStringStartsWith('8.4.', (string)$db->execute('SELECT VERSION()')->fetchColumn(0));
            $this->verifyMigrationLifecycle($db);
            $this->verifySchema($db);
            $this->verifyDatabaseConstraints($db);
            $this->verifyOrm($db);
            $this->verifyCatalog($db);
        } finally {
            ConnectionManager::drop(self::CONNECTION);
        }
    }

    private function verifyQuestionReader(Connection $db): void
    {
        $exam = (int)$db->execute(
            "SELECT default_exam_version_id FROM certifications WHERE code = 'sample-ai'",
        )->fetchColumn(0);
        $locator = new TableLocator();
        $locator->setConfig('ExamQuestions', ['connection' => $db]);
        $locator->setConfig('QuestionChoices', ['connection' => $db]);
        $reader = new QuestionReader($locator);
        self::assertNull($reader->forNewExercise($exam, 'sample-2'));
        self::assertNull($reader->forNewExercise($exam, 'sample-4'));

        try {
            $reader->forNewExercise($exam, 'sample-1');
            self::fail('The catalog fixture has only one choice.');
        } catch (DomainException $exception) {
            self::assertSame('問題データに不整合があります。', $exception->getMessage());
        }

        $db->execute(
            "INSERT INTO question_choices
                (question_version_id, code, body, is_correct, explanation, sort_order, created, modified)
             SELECT qv.id, 'b', '架空の選択肢', 0, '検証用', 2, NOW(), NOW()
             FROM question_versions qv JOIN questions q ON q.id = qv.question_id
             WHERE q.code = 'sample-1'",
        );
        $question = $reader->forNewExercise($exam, 'sample-1');
        self::assertNotNull($question);
        $order = $question->newOrder(false);
        self::assertTrue($question->grade([$order[0]])['correct']);
        self::assertFalse($question->grade([$order[1]])['correct']);
        $before = $question->beforeAnswer($order);
        $db->update('exam_questions', ['status' => 'SUPERSEDED'], ['id' => $before['inclusion_id']]);
        self::assertNull($reader->forNewExercise($exam, 'sample-1'));
        self::assertNotNull($reader->forStartedSlot($exam, $before['inclusion_id'], $before['version_id']));
        $db->update('question_versions', ['content_hidden' => true], ['id' => $before['version_id']]);
        self::assertNull($reader->forStartedSlot($exam, $before['inclusion_id'], $before['version_id']));
    }

    private function verifyQualityApproval(Connection $db): void
    {
        $service = new ExplanationService($db);
        $version = (int)$db->execute(
            "SELECT v.id FROM question_versions v JOIN questions q ON q.id=v.question_id WHERE q.code='sample-5'",
        )->fetchColumn(0);
        $other = (int)$db->execute('SELECT MIN(id) FROM quality_reviews')->fetchColumn(0);
        self::assertSame([], $service->ready([$version]));
        self::assertSame('bigint unsigned', $db->execute(
            "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
             AND TABLE_NAME='question_versions' AND COLUMN_NAME='approved_quality_review_id'",
        )->fetchColumn(0));
        self::assertSame('datetime(6)', $db->execute(
            "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
             AND TABLE_NAME='quality_reviews' AND COLUMN_NAME='reviewed_at'",
        )->fetchColumn(0));
        self::assertSame(['RESTRICT', 'RESTRICT'], $db->execute(
            "SELECT DELETE_RULE, UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME='fk_qv_approved_quality_review'",
        )->fetch('num'));
        $db->execute(
            "INSERT INTO question_version_sources
                (question_version_id,source_id,reference_location,purpose,created,modified)
             SELECT ?,id,'試験用ページ','EXPLANATION',UTC_TIMESTAMP(),UTC_TIMESTAMP() FROM sources LIMIT 1",
            [$version],
        );
        $db->execute(
            "INSERT INTO quality_reviews
                (question_version_id,review_type,rule_version,content_hash,reviewed_at,result,created)
             SELECT id,'INDEPENDENT_AI','REV02-FIXTURE',content_hash,'2026-11-28 16:42:45.654321','WARN',UTC_TIMESTAMP()
             FROM question_versions WHERE id=?",
            [$version],
        );
        $review = (int)$db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
        $db->execute(
            "INSERT INTO quality_review_items (quality_review_id,check_code,result,created,modified)
             VALUES (?,'ANSWER','PASS',UTC_TIMESTAMP(),UTC_TIMESTAMP())",
            [$review],
        );
        $reject = function (int $id) use ($service, $version, $db): void {
            try {
                $service->checkReview($version, $id, 'REV02-FIXTURE', ['ANSWER', 'EXPLANATION']);
                self::fail('Invalid approval accepted.');
            } catch (DomainException) {
                self::assertSame('DRAFT', $db->execute(
                    'SELECT status FROM question_versions WHERE id=?',
                    [$version],
                )->fetchColumn(0));
                self::assertSame([], $service->ready([$version]));
            }
        };
        $reject($other); // Different version.
        $reject($review); // Missing mandatory check.
        $db->execute(
            "INSERT INTO quality_review_items (quality_review_id,check_code,result,created,modified)
             VALUES (?,'EXPLANATION','FAIL',UTC_TIMESTAMP(),UTC_TIMESTAMP())",
            [$review],
        );
        foreach (['FAIL', 'NOT_CHECKED', 'WARN', 'N/A'] as $result) {
            $db->update('quality_review_items', ['result' => $result], [
                'quality_review_id' => $review, 'check_code' => 'EXPLANATION',
            ]);
            $reject($review);
        }
        $db->execute(
            "INSERT INTO admins (login_id,password_hash,role,status,created,modified)
             VALUES ('foundation-review','unused-test-hash','OWNER','ACTIVE',UTC_TIMESTAMP(),UTC_TIMESTAMP())",
        );
        $reviewer = (int)$db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
        $db->update('quality_review_items', [
            'result' => 'WARN', 'resolution' => 'テスト用の承認理由', 'resolved_by' => $reviewer,
            'resolved_at' => '2026-11-29 00:00:00.000001',
        ], ['quality_review_id' => $review, 'check_code' => 'EXPLANATION']);
        $db->update('quality_reviews', ['review_type' => 'HUMAN'], ['id' => $review]);
        $reject($review);
        $db->update('quality_reviews', ['review_type' => 'INDEPENDENT_AI'], ['id' => $review]);
        $db->execute("UPDATE quality_reviews SET content_hash=UNHEX(SHA2('wrong',256)) WHERE id=?", [$review]);
        $reject($review);
        $db->execute(
            'UPDATE quality_reviews r JOIN question_versions v ON v.id=r.question_version_id
             SET r.content_hash=v.content_hash WHERE r.id=?',
            [$review],
        );
        $service->checkReview($version, $review, 'REV02-FIXTURE', ['ANSWER', 'EXPLANATION']);
        // Pin the adopted review to verify the learner metadata.
        $db->update(
            'question_versions',
            ['approved_quality_review_id' => $review, 'status' => 'PUBLISHED'],
            ['id' => $version],
        );
        self::assertSame('2026-11-28T16:42:45.654321Z', $service->ready([$version])[$version]['verified_at']);
        self::assertSame('PUBLISHED', $db->execute(
            'SELECT status FROM question_versions WHERE id=?',
            [$version],
        )->fetchColumn(0));
        $this->assertRejected($db, 'DELETE FROM quality_reviews WHERE id=?', [$review], 1451);
        $this->assertRejected($db, 'UPDATE quality_reviews SET id=id+100000 WHERE id=?', [$review], 1451);
        self::assertSame($review, (int)$db->execute(
            'SELECT approved_quality_review_id FROM question_versions WHERE id=?',
            [$version],
        )->fetchColumn(0));
    }

    private function verifyCatalog(Connection $db): void
    {
        $migrations = new Migrations();
        $options = ['connection' => self::CONNECTION];
        self::assertTrue($migrations->migrate($options + ['target' => 20261203000002]));
        self::assertTrue($migrations->rollback($options + ['target' => 20261130000003]));
        self::assertTrue($migrations->migrate($options + ['target' => 20261203000002]));
        self::assertTrue($migrations->seed($options + ['seed' => 'DevelopmentCatalogSeed']));
        self::assertTrue($migrations->seed($options + ['seed' => 'DevelopmentQuestionMetadataSeed']));
        $this->assertRejected(
            $db,
            "INSERT INTO certifications (code, name, status, created, modified) VALUES (?, ?, 'DRAFT', NOW(), NOW())",
            ['search', '予約済みコード'],
            3819,
        );
        $db->execute(
            "INSERT INTO categories (code, name, parent_id, status, created, modified)
            SELECT 'sample-grandchild', '検証子孫', id, 'PUBLISHED', NOW(), NOW()
            FROM categories WHERE code = 'sample-ai'",
        );
        $db->execute(
            "INSERT INTO certification_categories (certification_id, category_id)
            SELECT c.id, cat.id FROM certifications c CROSS JOIN categories cat
            WHERE c.code = 'sample-empty' AND cat.code = 'sample-grandchild'",
        );
        self::assertTrue($migrations->migrate($options + ['target' => 20261215000001]));
        $before = $db->execute('SELECT * FROM categories ORDER BY id')->fetchAll('assoc');
        $relations = $db->execute('SELECT * FROM certification_categories ORDER BY certification_id,category_id')
            ->fetchAll('assoc');
        self::assertTrue($migrations->migrate($options));
        self::assertSame(array_fill(0, 25, 'up'), array_column($migrations->status($options), 'status'));
        // Exercise the legacy approval fixtures against the upgraded schema.
        $db->begin();
        try {
            $this->verifyQualityApproval($db);
        } finally {
            $db->rollback();
        }
        self::assertSame([1, 0, 50, null, null], $db->execute(
            'SELECT id, enabled, daily_question_limit, skill_version, quality_rule_version FROM aut_system_settings',
        )->fetch('num'));
        self::assertSame(
            array_map(static fn(array $row): array => $row + ['icon_key' => null], $before),
            $db->execute('SELECT * FROM categories ORDER BY id')->fetchAll('assoc'),
        );
        self::assertSame(
            $relations,
            $db->execute('SELECT * FROM certification_categories ORDER BY certification_id,category_id')->fetchAll('assoc'),
        );
        $db->begin();
        try {
            $this->verifyQuestionReader($db);
        } finally {
            $db->rollback();
        }
        $db->execute("UPDATE categories SET icon_key='it' WHERE code='sample-it'");
        ConnectionManager::alias(self::CONNECTION, 'default');
        try {
            $this->get('/?ignored=fixture');
            $this->assertResponseOk();
            $this->assertResponseContains('<h1>資格試験の無料問題集で、合格を目指そう。</h1>');
            $this->assertResponseContains('<title>資格試験の無料問題集・問題演習サイト | シカクモ</title>');
            $description = '資格試験・検定の無料問題集サイト「シカクモ」。'
                . '問題演習、詳しい解説、復習、実力テストで資格取得をサポート。スマートフォンでも手軽に学習できます。';
            $this->assertResponseContains('<meta name="description" content="' . $description . '">');
            $this->assertResponseContains('<meta property="og:description" content="' . $description . '">');
            $this->assertResponseContains('<meta property="og:title" content="資格試験の無料問題集・問題演習サイト">');
            $this->assertResponseContains('分野から資格を探す');
            $this->assertResponseContains('data-category-icon="it"');
            $this->assertResponseContains('data-category-icon="default"');
            $this->assertResponseNotContains('中断中の演習');
            $this->get('/robots.txt');
            $this->assertResponseOk();
            $this->assertResponseContains("Allow: /\nDisallow: /api/\nDisallow: /admin/\nSitemap: ");
            $this->get('/sitemap.xml');
            $this->assertResponseOk();
            $this->assertResponseContains('/certifications</loc>');
            $this->assertResponseContains('/certifications/sample-ai</loc>');
            $this->assertResponseNotContains('/certifications/sample-draft</loc>');
            $this->assertResponseNotContains('/certifications/search');
            $this->get('/certifications');
            $this->assertResponseOk();
            $this->assertResponseContains('収録 1問');
            $this->assertResponseNotContains('非公開資格');
            $this->assertResponseNotContains('停止資格');

            $this->get('/categories/sample-it');
            $this->assertResponseOk();
            $this->assertResponseContains('2件');
            $this->assertResponseContains('架空 準備資格');
            $this->get('/certifications/search?' . http_build_query(['q' => '準備資格', 'category' => 'sample-it']));
            $this->assertResponseOk();
            $this->assertResponseContains('<title>資格検索結果 | シカクモ</title>');
            $this->assertResponseContains('content="資格検索結果から、収録資格と公開問題数を確認できます。"');
            $this->assertResponseContains('1件');
            $this->assertResponseContains('架空 準備資格');
            $this->get('/categories/sample-ai');
            $this->assertResponseOk();
            $this->assertResponseContains('検証IT');

            foreach (['ａｉ', 'AI  ＡＱ', 'サンプル', '100%_!'] as $keyword) {
                $this->get('/certifications/search?' . http_build_query([
                    'q' => $keyword, 'category' => 'sample-it',
                ]));
                $this->assertResponseOk();
                $this->assertResponseContains('1件');
                $this->assertResponseContains('noindex,follow');
            }
            foreach (['100__', "' OR 1=1 --", '<script>'] as $keyword) {
                $this->get('/certifications/search?q=' . rawurlencode($keyword));
                $this->assertResponseOk();
                $this->assertResponseContains('該当する資格がありません');
                $this->assertResponseNotContains('<script>');
            }

            $db->execute(
                "INSERT INTO certification_categories (certification_id, category_id)
                 SELECT c.id, cat.id FROM certifications c CROSS JOIN categories cat
                 WHERE c.code = 'sample-empty' AND cat.code = 'sample-it'",
            );
            $this->get('/certifications/sample-ai');
            $this->assertResponseOk();
            $this->assertResponseContains('<title>架空 ＡＩ　 資格 | シカクモ</title>');
            $this->assertResponseContains('content="架空 ＡＩ　 資格の対応試験版・公開問題数・学習情報を確認できます。"');
            $this->assertResponseContains('関連資格');
            $this->assertResponseContains('href="/certifications/sample-empty"');
            $this->assertResponseContains('対応試験版　2026年度版');
            $this->assertResponseContains('収録問題 1問');
            $this->assertResponseContains('/mock-test/setup?certification_code=sample-ai&amp;exam_version_code=2026');
            $this->assertResponseNotContains('catalog-versions');
            $this->assertResponseContains('&lt;script&gt;sample&lt;/script&gt;');
            $this->get('/certifications/sample-ai/2026');
            $this->assertResponseOk();
            $this->assertResponseContains('基礎 1問');
            $this->assertResponseContains('入門 1問');
            $this->assertResponseContains('収録問題 1問');
            $this->assertResponseContains('資格詳細へ');
            $this->assertResponseNotContains('/mock-test/setup?');
            $this->assertResponseNotContains('INTERNAL_');
            $this->assertCookieNotSet(session_name());
            $this->get('/certifications/sample-ai/2025');
            $this->assertResponseOk();
            $this->assertResponseContains('旧公開版');
            $this->assertResponseContains('資格詳細へ');
            $this->assertResponseNotContains('/mock-test/setup?');
            $this->get('/certifications/sample-ai/stopped');
            $this->assertResponseOk();
            $this->assertResponseContains('利用停止中');
            $this->assertResponseNotContains('クイック演習');

            foreach (
                [
                '/certifications/sample-draft', '/certifications/missing',
                '/certifications/sample-ai/missing', '/categories/missing', '/certifications?page=2',
                ] as $url
            ) {
                $this->get($url);
                $this->assertResponseCode(404);
            }
            $this->get('/certifications/search?q%5B%5D=value');
            $this->assertResponseCode(400);

            $this->get('/certifications/sample-empty/2026');
            $this->assertResponseOk();
            $this->assertResponseContains('収録問題 0問');
            $this->assertResponseNotContains('クイック演習');
            $this->get('/certifications/sample-stopped');
            $this->assertResponseOk();
            $this->assertResponseContains('利用停止中');
            $this->assertResponseContains('noindex,follow');

            $this->verifyCatalogPagination($db);
            $this->verifyCatalogFilters($db);
            self::assertSame(6, (int)$db->execute('SELECT COUNT(*) FROM exam_questions')->fetchColumn(0));
        } finally {
            ConnectionManager::alias('test', 'default');
        }
    }

    private function verifyCatalogPagination(Connection $db): void
    {
        $dates = ['created' => '2026-11-30 00:00:00', 'modified' => '2026-11-30 00:00:00'];
        $names = ['ＡＱ', 'AQ Professional', '実務 AQ'];
        foreach (range(1, 20) as $number) {
            $names[] = sprintf('検証 AQ %02d', $number);
        }
        foreach ($names as $index => $name) {
            $db->insert('certifications', $dates + ['code' => 'pagination-' . $index, 'name' => $name,
                'status' => 'PUBLISHED']);
        }
        $db->execute("INSERT INTO certification_categories (certification_id, category_id)
            SELECT c.id, cat.id FROM certifications c CROSS JOIN categories cat
            WHERE c.code LIKE 'pagination-%' AND cat.code = 'sample-grandchild'");
        $this->get('/');
        $this->assertResponseOk();
        self::assertSame(6, substr_count((string)$this->_response->getBody(), '<article'));
        $this->get('/certifications/pagination-0');
        $this->assertResponseOk();
        $this->assertResponseContains('演習は準備中です。');
        $this->assertResponseNotContains('クイック演習');

        $this->get('/certifications/search?q=aq');
        $this->assertResponseOk();
        $this->assertResponseContains('24件');
        $this->assertResponseContains('1 / 2ページ');
        $this->assertResponseContains('/certifications/search?q=aq&amp;page=2');
        $body = (string)$this->_response->getBody();
        $exact = strpos($body, '/certifications/pagination-0');
        $alias = strpos($body, '/certifications/sample-ai');
        $prefix = strpos($body, '/certifications/pagination-1');
        self::assertIsInt($exact);
        self::assertIsInt($alias);
        self::assertIsInt($prefix);
        self::assertTrue($exact < $alias && $alias < $prefix);

        $this->get('/certifications/search?q=aq&page=2');
        $this->assertResponseOk();
        $this->assertResponseContains('24件');
        $this->assertResponseContains('2 / 2ページ');
        $this->assertResponseNotContains('/certifications/sample-ai');
        $this->assertResponseNotContains('/certifications/pagination-0');

        $filters = [
            'q' => 'aq', 'category' => ['sample-it', 'sample-ai'],
            'qualification' => ['UNKNOWN'], 'difficulty' => ['UNKNOWN'],
        ];
        $next = '/certifications/search?' . http_build_query($filters + ['page' => 2]);
        $this->get('/certifications/search?' . http_build_query($filters));
        $this->assertResponseOk();
        $this->assertResponseContains('検索結果 24件');
        $this->assertResponseContains(h($next));
        $this->get($next);
        $this->assertResponseOk();
        $this->assertResponseContains('検索結果 24件');
        $this->assertResponseContains('2 / 2ページ');
        $this->assertResponseContains('href="/certifications/search"');
    }

    private function verifyCatalogFilters(Connection $db): void
    {
        $db->execute("INSERT INTO certification_profiles
            (certification_id, status, category, category_source_url, category_checked_on, created, modified)
            SELECT id, IF(code = 'sample-empty', 'SUSPENDED', 'PUBLISHED'),
                'NATIONAL', 'https://example.invalid', CURRENT_DATE, NOW(), NOW()
            FROM certifications WHERE code IN ('sample-ai', 'sample-empty', 'sample-draft', 'sample-stopped')");
        $db->execute("INSERT INTO exam_version_profiles
            (exam_version_id, status, difficulty_level, difficulty_basis, difficulty_source_url,
                difficulty_checked_on, created, modified)
            SELECT e.id, IF(c.code = 'sample-empty', 'SUSPENDED', 'PUBLISHED'),
                IF(e.code = '2026', 3, 5), 'OFFICIAL', 'https://example.invalid', CURRENT_DATE, NOW(), NOW()
            FROM exam_versions e JOIN certifications c ON c.id = e.certification_id
            WHERE c.code IN ('sample-ai', 'sample-empty') AND e.code IN ('2025', '2026')");
        $db->execute("UPDATE categories SET status = 'DRAFT' WHERE code = 'sample-grandchild'");
        $db->execute("INSERT INTO certification_profiles (certification_id, status, created, modified)
            SELECT id, 'PUBLISHED', NOW(), NOW() FROM certifications WHERE code = 'pagination-0'");

        $cases = [
            [['q' => 'サンプル検定'], 1],
            [['category' => ['sample-it', 'sample-ai']], 2],
            [['qualification' => ['NATIONAL']], 1],
            [['difficulty' => ['3']], 1],
            [['difficulty' => ['5']], 0],
            [['q' => 'aq', 'qualification' => ['UNKNOWN']], 23],
            [['q' => '準備資格', 'qualification' => ['UNKNOWN'], 'difficulty' => ['UNKNOWN']], 1],
            [['q' => 'AI', 'category' => ['sample-it', 'sample-ai'],
                'qualification' => ['PRIVATE', 'NATIONAL'], 'difficulty' => ['5', '3']], 1],
            [['q' => 'AI', 'category' => ['sample-it', 'sample-ai'],
                'qualification' => ['PRIVATE', 'PUBLIC'], 'difficulty' => ['5', '3']], 0],
            [['category' => ['sample-ai'], 'difficulty' => ['UNKNOWN', '3']], 1],
        ];
        foreach ($cases as [$filters, $count]) {
            $this->get('/certifications/search?' . http_build_query($filters));
            $this->assertResponseOk();
            $this->assertResponseContains("検索結果 {$count}件");
            $this->assertResponseNotContains('value="sample-grandchild"');
        }

        $db->execute("UPDATE exam_version_profiles p JOIN certifications c ON c.default_exam_version_id = p.exam_version_id
            SET p.status = 'PUBLISHED', p.difficulty_basis = 'ESTIMATE', p.difficulty_source_url = NULL,
                p.difficulty_conditions = '公開シラバスに基づく架空の検証条件'
            WHERE c.code = 'sample-empty'");
        $this->get('/certifications/search?difficulty%5B%5D=3');
        $this->assertResponseOk();
        $this->assertResponseContains('検索結果 2件');
        $this->get('/certifications/sample-ai');
        $this->assertResponseContains('公式情報');
        $this->get('/certifications/sample-empty');
        $this->assertResponseContains('独自推定');
        $this->assertResponseContains('公開シラバスに基づく架空の検証条件');
        $db->execute("UPDATE exam_version_profiles p JOIN certifications c ON c.default_exam_version_id = p.exam_version_id
            SET p.difficulty_level = NULL, p.difficulty_basis = NULL,
                p.difficulty_checked_on = NULL, p.difficulty_conditions = NULL
            WHERE c.code = 'sample-empty'");
        $this->get('/certifications/search?q=' . rawurlencode('準備資格') . '&difficulty%5B%5D=UNKNOWN');
        $this->assertResponseOk();
        $this->assertResponseContains('検索結果 1件');

        foreach (['DRAFT', 'SUSPENDED'] as $status) {
            $db->execute("UPDATE exam_versions e JOIN certifications c ON c.default_exam_version_id = e.id
                SET e.status = ? WHERE c.code = 'sample-ai'", [$status]);
            $this->get('/certifications/search?category=sample-ai&difficulty%5B%5D=UNKNOWN');
            $this->assertResponseOk();
            $this->assertResponseContains('検索結果 1件');
            $this->get('/certifications/search?category=sample-ai&difficulty%5B%5D=3');
            $this->assertResponseOk();
            $this->assertResponseContains('検索結果 0件');
        }
        $db->execute("UPDATE certifications SET default_exam_version_id = NULL WHERE code = 'sample-ai'");
        $this->get('/certifications/search?category=sample-ai&difficulty%5B%5D=UNKNOWN');
        $this->assertResponseOk();
        $this->assertResponseContains('検索結果 1件');

        $invalid = [
            'category%5B%5D=sample-grandchild', 'category%5B0%5D%5B%5D=sample-ai',
            'category%5B%5D=sample-ai&category=', 'difficulty=3', 'difficulty%5B%5D=0',
            'difficulty%5B0%5D=3&difficulty%5B0%5D=5', 'qualification%5B%5D=NATIONAL&qualification%5B%5D=bogus',
            'page%5B%5D=2', 'q=one&q=two', 'q=' . str_repeat('q', 256),
            http_build_query(['category' => array_fill(0, 51, 'sample-ai')]),
        ];
        foreach ($invalid as $query) {
            $this->get('/certifications/search?' . $query);
            $this->assertResponseCode(400);
        }
        $this->get('/certifications/search?category=sample-grandchild');
        $this->assertResponseCode(404);
    }

    private function verifyMigrationLifecycle(Connection $db): void
    {
        $migrations = new Migrations();
        $options = ['connection' => self::CONNECTION];
        self::assertSame([], $db->getSchemaCollection()->listTables());

        self::assertTrue($migrations->migrate($options + ['target' => 20261130000003]));
        $early = [...array_fill(0, 3, 'up'), ...array_fill(0, 22, 'down')];
        self::assertSame($early, array_column($migrations->status($options), 'status'));
        self::assertTrue($migrations->rollback($options + ['target' => 0]));
        self::assertSame(array_fill(0, 25, 'down'), array_column($migrations->status($options), 'status'));
        self::assertSame([], array_intersect(self::TABLES, $db->getSchemaCollection()->listTables()));

        $db->execute('CREATE TABLE existing_data (id INT PRIMARY KEY, label VARCHAR(32)) ENGINE=InnoDB');
        $db->execute("INSERT INTO existing_data VALUES (1, 'preserve me')");
        self::assertTrue($migrations->migrate($options + ['target' => 20261130000003]));
        self::assertSame($early, array_column($migrations->status($options), 'status'));
        self::assertSame('preserve me', $db->execute('SELECT label FROM existing_data')->fetchColumn(0));
        $db->execute('DROP TABLE existing_data');

        self::assertTrue($migrations->seed($options + ['seed' => 'DevelopmentMastersSeed']));
        self::assertTrue($migrations->migrate($options + ['target' => 20261130000003]));
        foreach (self::TABLES as $table) {
            self::assertSame(1, (int)$db->execute("SELECT COUNT(*) FROM `$table`")->fetchColumn(0));
        }
    }

    private function verifySchema(Connection $db): void
    {
        $columns = $db->execute(
            "SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLLATION_NAME
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME IN ('categories', 'knowledge_items', 'sources') ORDER BY TABLE_NAME, ORDINAL_POSITION",
        )->fetchAll('num');
        self::assertCount(28, $columns);
        self::assertSame(self::EXPECTED_COLUMNS, $columns);

        $tables = $db->execute(
            "SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('categories', 'knowledge_items', 'sources')
            ORDER BY TABLE_NAME",
        )->fetchAll('num');
        self::assertSame([
            ['categories', 'InnoDB', 'utf8mb4_0900_ai_ci'],
            ['knowledge_items', 'InnoDB', 'utf8mb4_0900_ai_ci'],
            ['sources', 'InnoDB', 'utf8mb4_0900_ai_ci'],
        ], $tables);

        $indexes = $db->execute(
            "SELECT TABLE_NAME, INDEX_NAME, CAST(NON_UNIQUE AS CHAR), COLUMN_NAME
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME IN ('categories', 'knowledge_items', 'sources')
            ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX",
        )->fetchAll('num');
        self::assertSame([
            ['categories', 'ix_categories_parent_order', '1', 'parent_id'],
            ['categories', 'ix_categories_parent_order', '1', 'sort_order'],
            ['categories', 'PRIMARY', '0', 'id'],
            ['categories', 'uq_categories_code', '0', 'code'],
            ['knowledge_items', 'PRIMARY', '0', 'id'],
            ['knowledge_items', 'uq_knowledge_items_code', '0', 'code'],
            ['sources', 'PRIMARY', '0', 'id'],
            ['sources', 'uq_sources_code', '0', 'code'],
        ], $indexes);

        $foreignKeys = $db->execute(
            "SELECT k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
                r.UPDATE_RULE, r.DELETE_RULE
            FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                USING (CONSTRAINT_SCHEMA, CONSTRAINT_NAME, TABLE_NAME)
            WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME IN ('categories', 'knowledge_items', 'sources')",
        )->fetchAll('num');
        self::assertSame([['categories', 'parent_id', 'categories', 'id', 'RESTRICT', 'RESTRICT']], $foreignKeys);
    }

    private function verifyDatabaseConstraints(Connection $db): void
    {
        $insert = 'INSERT INTO categories (code, name, parent_id, status, created, modified)
            VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))';
        $this->assertRejected($db, $insert, ['missing', '欠落', 999, 'DRAFT'], 1452);
        $this->assertRejected($db, $insert, ['dev004-example-category', '重複', null, 'DRAFT'], 1062);

        $parentId = (int)$db->execute("SELECT id FROM categories WHERE code = 'dev004-example-category'")
            ->fetchColumn(0);
        $db->execute($insert, ['DEV004-example-category', '子分野', $parentId, 'DRAFT']);
        $this->assertRejected($db, 'DELETE FROM categories WHERE id = ?', [$parentId], 1451);
    }

    /**
     * @param list<int|string|null> $parameters Bound SQL values.
     */
    private function assertRejected(Connection $db, string $sql, array $parameters, int $mysqlCode): void
    {
        try {
            $db->execute($sql, $parameters);
        } catch (Throwable $exception) {
            while ($exception->getPrevious() !== null) {
                $exception = $exception->getPrevious();
            }
            self::assertInstanceOf(PDOException::class, $exception);
            self::assertSame($mysqlCode, $exception->errorInfo[1] ?? null);

            return;
        }

        self::fail("Expected MySQL rejection $mysqlCode");
    }

    private function verifyOrm(Connection $db): void
    {
        $locator = new TableLocator();
        foreach (['Categories', 'ParentCategories', 'ChildCategories', 'KnowledgeItems', 'Sources'] as $alias) {
            $locator->setConfig($alias, ['connection' => $db]);
        }
        $categories = $locator->get('Categories');
        self::assertInstanceOf(CategoriesTable::class, $categories);
        $newRoot = $categories->newEntity([
            'code' => 'dev004-root', 'name' => '新しいルート', 'parent_id' => null, 'status' => 'DRAFT',
        ]);
        $categories->saveOrFail($newRoot);
        self::assertNull($newRoot->get('parent_id'));
        $categories->patchEntity($newRoot, ['parent_id' => $newRoot->get('id')]);
        self::assertFalse($categories->save($newRoot));
        self::assertArrayHasKey('parent_id', $newRoot->getErrors());

        $root = $categories->find()->where(['Categories.code' => 'dev004-example-category'])
            ->contain(['ChildCategories'])->firstOrFail();
        self::assertCount(1, $root->get('child_categories'));
        $child = $categories->find()->where(['Categories.code' => 'DEV004-example-category'])
            ->contain(['ParentCategories'])->firstOrFail();
        self::assertSame($root->get('id'), $child->get('parent_category')->get('id'));
        $categories->patchEntity($child, ['parent_id' => 999]);
        self::assertFalse($categories->save($child));
        self::assertArrayHasKey('parent_id', $child->getErrors());

        $knowledge = $locator->get('KnowledgeItems');
        self::assertInstanceOf(KnowledgeItemsTable::class, $knowledge);
        $item = $knowledge->newEntity([
            'id' => 999, 'code' => 'dev004-crud', 'name' => '新規', 'status' => 'DRAFT',
            'created' => '2000-01-01 00:00:00',
        ]);
        self::assertFalse($item->has('id'));
        self::assertFalse($item->has('created'));
        $knowledge->saveOrFail($item);
        $duplicate = $knowledge->newEntity(['code' => 'dev004-crud', 'name' => '重複', 'status' => 'DRAFT']);
        self::assertFalse($knowledge->save($duplicate));
        self::assertArrayHasKey('code', $duplicate->getErrors());
        self::assertTrue($item->has('created'));
        self::assertTrue($item->has('modified'));
        $knowledge->saveOrFail($knowledge->patchEntity($item, ['name' => '更新済み']));
        self::assertSame('更新済み', $knowledge->get($item->get('id'))->get('name'));
        $knowledge->deleteOrFail($item);
        self::assertFalse($knowledge->exists(['id' => $item->get('id')]));

        $sources = $locator->get('Sources');
        self::assertInstanceOf(SourcesTable::class, $sources);
        $source = $sources->newEntity(['url' => 'javascript:alert(1)']);
        self::assertArrayHasKey('url', $source->getErrors());
        $source = $sources->newEntity(['url' => ['unexpected']]);
        self::assertArrayHasKey('url', $source->getErrors());
        $source = $sources->find()->firstOrFail();
        self::assertInstanceOf(Source::class, $source);
        $source->set('notes', '非公開メモ');
        self::assertSame('非公開メモ', $source->get('notes'));
        self::assertArrayNotHasKey('notes', $source->jsonSerialize());
    }
}
