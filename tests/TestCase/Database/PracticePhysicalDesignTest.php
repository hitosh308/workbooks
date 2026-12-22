<?php
declare(strict_types=1);

namespace App\Test\TestCase\Database;

use App\Service\Operations\ContactIntake;
use App\Service\Operations\ReportNotifications;
use App\Service\Practice\MemberStore;
use App\Service\Practice\OperationContext;
use App\Service\Release\GuestSchema;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Exception\TooManyRequestsException;
use Cake\Utility\Text;
use Migrations\Migrations;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PracticePhysicalDesignTest extends TestCase
{
    private const NAME = 'gap007';
    private const BASELINE = 20261202000001;
    private const STEP_ONE = 20261203000001;
    private const NOW = '2026-12-03 01:02:03.123456';

    /** Exercise the pending inbox contract using a transaction-local fictional inbox, with no mail transport. */
    private function verifyContactIntake(Connection $db): void
    {
        $db->execute('CREATE TEMPORARY TABLE fixture_inbox (reply VARCHAR(254),body TEXT)');
        $intake = new ContactIntake($db, static function (Connection $db, string $reply, string $kind, string $body) {
            $db->execute('INSERT INTO fixture_inbox VALUES (?,?)', [$reply, $body]);
        });
        for ($i = 0; $i < 5; $i++) {
            $intake->accept('192.0.2.1', 'example@example.invalid', 'service', 'fixture');
        }
        try {
            $intake->accept('192.0.2.1', 'example@example.invalid', 'service', 'fixture');
            self::fail('Sixth inquiry within one hour was accepted');
        } catch (TooManyRequestsException $error) {
            self::assertSame(429, $error->getCode());
        }
        self::assertSame(5, (int)$db->execute('SELECT COUNT(*) FROM fixture_inbox')->fetchColumn(0));
        self::assertSame(['{}'], array_column($db->execute("SELECT DISTINCT CAST(payload AS CHAR)
            FROM notification_outbox WHERE notification_type='CONTACT'")->fetchAll('num'), 0));
        $worker = new ReportNotifications($db);
        self::assertTrue($worker->nextContact(static fn() => throw new RuntimeException('offline')));
        $retry = $db->execute("SELECT id FROM notification_outbox WHERE notification_type='CONTACT'
            AND retry_count=1 AND next_retry_at>UTC_TIMESTAMP(6)")->fetchColumn(0);
        self::assertNotFalse($retry);
        $db->execute('UPDATE notification_outbox SET next_retry_at=UTC_TIMESTAMP(6) WHERE id=?', [$retry]);
        self::assertTrue($worker->nextContact(static fn() => true));
        self::assertSame('SENT', $db->execute('SELECT status FROM notification_outbox WHERE id=?', [$retry])
            ->fetchColumn(0));
    }

    /** Exercise the official application migrations, including upgrades from duplicate legacy sequences. */
    public function testUpgradeConstraintsAndInterleavedInserts(): void
    {
        if (getenv('APP_ENV') !== 'dev004-isolated') {
            self::markTestSkipped('Use tests/Support/Dev004/run-mysql.sh for the isolated MySQL suite.');
        }
        $socket = getenv('DEV004_MYSQL_SOCKET');
        $password = getenv('DEV004_MYSQL_PASSWORD');
        self::assertIsString($socket);
        self::assertMatchesRegularExpression('~^/tmp/dev004-ci\.[A-Za-z0-9]+/socket/mysql\.sock$~D', $socket);
        self::assertIsString($password);
        $config = [
            'className' => Connection::class, 'driver' => Mysql::class, 'unix_socket' => $socket,
            'username' => 'dev004_sandbox', 'password' => $password, 'database' => 'dev004_sandbox',
            'encoding' => 'utf8mb4', 'timezone' => '+00:00', 'persistent' => false,
        ];
        ConnectionManager::setConfig(self::NAME, $config);
        /** @var \Cake\Database\Connection $db */
        $db = ConnectionManager::get(self::NAME);
        $writer = new Connection($config);
        $otherDb = new Connection($config);
        $migrations = new Migrations();
        $connection = ['connection' => self::NAME];
        $options = $connection + ['target' => 20261203000002];
        $legacy = $connection + ['target' => self::BASELINE];
        $stepOne = $connection + ['target' => self::STEP_ONE];

        try {
            self::assertStringStartsWith('8.4.', (string)$db->execute('SELECT VERSION()')->fetchColumn(0));
            self::assertTrue($migrations->migrate($legacy));
            $this->assertTotals($db, [28, 249]);
            foreach (['DevelopmentMastersSeed', 'DevelopmentCatalogSeed'] as $seed) {
                self::assertTrue($migrations->seed($options + ['seed' => $seed]));
            }
            $slot = $db->execute('SELECT id, exam_version_id, question_id, question_version_id
                FROM exam_questions ORDER BY id LIMIT 1')->fetch('assoc');
            $anotherVersion = $db->execute('SELECT id, question_id FROM question_versions WHERE question_id <> ? LIMIT 1', [
                $slot['question_id'],
            ])->fetch('assoc');
            $anotherExam = $db->execute(
                'SELECT id FROM exam_versions WHERE id <> ? LIMIT 1',
                [$slot['exam_version_id']],
            )->fetchColumn(0);
            $members = [];
            foreach (['a', 'b'] as $label) {
                $db->insert('members', [
                    'google_sub' => "gap007-$label", 'email' => "$label@example.invalid", 'status' => 'ACTIVE',
                    'incarnation_uuid' => Text::uuid(), 'created' => self::NOW, 'modified' => self::NOW,
                ]);
                $members[] = (int)$db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
            }
            $owner = $members[0];
            $other = $members[1];
            $answerA = $this->fixture($db, $slot, $owner);
            $answerB = $this->fixture($db, $slot, $owner);
            $answerC = $this->fixture($db, $slot, $other);
            $db->insert('answers', $answerB + ['accepted_sequence' => 9]);
            $db->insert('answers', $answerA + ['accepted_sequence' => 2]);
            $db->insert('answers', $answerC + ['accepted_sequence' => 2, 'invalidated_at' => self::NOW]);

            $this->receipt($db, Text::uuid());
            $this->stops($migrations, $options, 'invalid actor');
            $db->execute('UPDATE operation_receipts SET member_id=?', [$owner]);
            $db->update('answers', ['member_id' => $other], ['id' => $answerB['id']]);
            $this->stops($migrations, $options, 'inconsistent answer references');
            $db->update('answers', ['member_id' => $owner], ['id' => $answerB['id']]);
            $before = $this->answerContents($db);
            $receipts = $db->execute('SELECT * FROM operation_receipts')->fetchAll('assoc');

            // Force the conversion to fail after the old UQ has been dropped by an implicit DDL commit.
            $db->execute('ALTER TABLE answers ADD CONSTRAINT gap007_conversion_fault CHECK (accepted_sequence >= 2)');
            $this->rejectSql(fn() => $migrations->migrate($options), 3819, 'gap007_conversion_fault');
            self::assertSame(2, $this->sequence($db, $answerA['id']));
            self::assertSame(9, $this->sequence($db, $answerB['id']));
            self::assertSame(2, $this->sequence($db, $answerC['id']));
            self::assertSame($before, $this->answerContents($db));
            $db->execute('ALTER TABLE answers DROP CHECK gap007_conversion_fault');
            self::assertTrue($migrations->migrate($stepOne));
            $this->assertTotals($db, [28, 249]);
            self::assertSame($before, $this->answerContents($db));
            self::assertSame($receipts, $db->execute('SELECT * FROM operation_receipts')->fetchAll('assoc'));
            self::assertSame([$answerA['id'], $answerB['id'], $answerC['id']], array_column($db->execute(
                'SELECT id FROM answers ORDER BY answered_at, accepted_sequence',
            )->fetchAll('num'), 0));
            self::assertSame([1, 2, 3], array_map('intval', array_column($db->execute(
                'SELECT accepted_sequence FROM answers ORDER BY accepted_sequence',
            )->fetchAll('num'), 0)));
            try {
                $migrations->rollback($legacy);
                self::fail('Rollback must preserve existing answers and receipts.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('requires empty', $exception->getMessage());
            }
            self::assertSame($before, $this->answerContents($db));

            self::assertTrue($migrations->migrate($options));
            $this->assertTotals($db, [32, 283]);
            self::assertTrue($migrations->rollback($stepOne));
            $this->assertTotals($db, [28, 249]);
            self::assertTrue($migrations->migrate($options));
            $this->assertTotals($db, [32, 283]);
            self::assertSame($before, $this->answerContents($db));
            self::assertSame($receipts, $db->execute('SELECT * FROM operation_receipts')->fetchAll('assoc'));

            $this->verifyConstraints($db, $slot, $owner, $other, (int)$anotherExam, $anotherVersion);
            $newA = $this->fixture($db, $slot, $owner);
            $newB = $this->fixture($db, $slot, $other);
            $newC = $this->fixture($db, $slot, $owner);
            self::assertNotSame(
                $writer->execute('SELECT CONNECTION_ID()')->fetchColumn(0),
                $otherDb->execute('SELECT CONNECTION_ID()')->fetchColumn(0),
            );
            $writer->begin();
            $writer->insert('answers', $newA);
            $sequenceA = $this->sequence($writer, $newA['id']);
            $otherDb->begin();
            $otherDb->insert('answers', $newB);
            $sequenceB = $this->sequence($otherDb, $newB['id']);
            self::assertGreaterThan(3, $sequenceA);
            self::assertGreaterThan($sequenceA, $sequenceB);
            self::assertTrue($otherDb->commit());
            self::assertSame(0, $this->sequence($otherDb, $newA['id']));
            self::assertSame($sequenceB, $this->sequence($otherDb, $newB['id']));
            self::assertTrue($writer->rollback());
            $db->insert('answers', $newC);
            self::assertGreaterThan($sequenceB, $this->sequence($db, $newC['id']));

            $this->verifyHistoryStorage($db);
            self::assertTrue($migrations->seed($options + ['seed' => 'DevelopmentPracticeSeed']));
            $this->verifyTestStorage($writer, $otherDb, $owner);
            $this->verifyGuestImport($otherDb, $owner, $slot, $answerA['id']);
            try {
                $migrations->rollback($stepOne);
                self::fail('Rollback must preserve existing migration and test rows.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('requires empty migration and test tables', $exception->getMessage());
            }
            $this->assertTotals($db, [32, 283]);
            $before = $this->answerContents($db);
            $receipts = $db->execute('SELECT * FROM operation_receipts')->fetchAll('assoc');
            self::assertTrue($migrations->migrate($connection + ['target' => 20261205000001]));
            $this->assertTotals($db, [33, 288]);
            self::assertSame($before, $this->answerContents($db));
            self::assertSame($receipts, $db->execute('SELECT * FROM operation_receipts')->fetchAll('assoc'));
            self::assertSame(0, (int)$db->execute(
                'SELECT COUNT(*) FROM withdrawal_deletion_receipts',
            )->fetchColumn(0));
            $this->verifyWithdrawalReceiptConstraints($db, $migrations, $connection);
            // The pre-TB35 fixture deliberately includes administrator receipts without an identity.
            $this->stops($migrations, $connection, 'Review existing administrator receipts');
            $db->execute('DELETE FROM operation_receipts WHERE admin_id IS NOT NULL');
            self::assertTrue($migrations->migrate($connection + ['target' => 20261206000001]));
            $this->assertTotals($db, [36, 315]);
            self::assertTrue($migrations->migrate($connection + ['target' => 20261206000002]));
            $this->assertTotals($db, [38, 327]);
            self::assertTrue($migrations->migrate($connection + ['target' => 20261206000003]));
            $this->assertTotals($db, [39, 338]);
            self::assertTrue($migrations->migrate($connection + ['target' => 20261206000004]));
            $this->assertTotals($db, [40, 349]);
            self::assertTrue($migrations->migrate($connection + ['target' => 20261206000005]));
            $this->assertTotals($db, [44, 386]);
            self::assertTrue($migrations->migrate($connection + ['target' => 20261206000006]));
            $this->assertTotals($db, [47, 411]);
            $this->verifyPresentationMigration($db, $migrations, $connection);
            $this->verifyContactIntake($db);
            self::assertSame([
                'certification_requests' => 7, 'notification_outbox' => 9,
                'question_reports' => 13, 'rate_limit_counters' => 8,
            ], array_map('intval', array_column($db->execute("SELECT TABLE_NAME,COUNT(*) AS n
                FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN
                ('question_reports','certification_requests','notification_outbox','rate_limit_counters')
                GROUP BY TABLE_NAME ORDER BY TABLE_NAME")->fetchAll('assoc'), 'n', 'TABLE_NAME')));
            self::assertSame([
                ['certification_requests', 'member_id', 'members'],
                ['question_reports', 'exam_version_id', 'exam_versions'],
                ['question_reports', 'handled_by', 'admins'],
                ['question_reports', 'member_id', 'members'],
                ['question_reports', 'question_version_id', 'question_versions'],
            ], $db->execute("SELECT TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME
                FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE()
                AND TABLE_NAME IN ('question_reports','certification_requests') AND REFERENCED_TABLE_NAME IS NOT NULL
                ORDER BY TABLE_NAME,COLUMN_NAME")->fetchAll('num'));
            self::assertSame([
                ['publication_events', 'admin_id', 'admins'],
                ['quality_review_items', 'resolved_by', 'admins'],
                ['quality_reviews', 'import_batch_id', 'import_batches'],
            ], $db->execute("SELECT TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA=DATABASE() AND (TABLE_NAME,COLUMN_NAME) IN
                (('quality_reviews','import_batch_id'),('quality_review_items','resolved_by'),
                ('publication_events','admin_id')) AND REFERENCED_TABLE_NAME IS NOT NULL
                ORDER BY TABLE_NAME")->fetchAll('num'));
            $this->verifyContentReferences($db);
            $this->rejectSql(fn() => $this->receipt($db, Text::uuid(), null, $owner), 1452, 'fk_receipts_admin');
        } finally {
            if ($writer->inTransaction()) {
                $writer->rollback();
            }
            $writer->getDriver()->disconnect();
            if ($otherDb->inTransaction()) {
                $otherDb->rollback();
            }
            $otherDb->getDriver()->disconnect();
            if ($db->inTransaction()) {
                $db->rollback();
            }
            ConnectionManager::drop(self::NAME);
        }
    }

    /** Verify both keys of TB08 and same-exam membership of optional TB16 domains. */
    private function verifyContentReferences(Connection $db): void
    {
        $domain = $db->execute('SELECT id,exam_version_id FROM exam_domains LIMIT 1')->fetch('assoc');
        $knowledge = $db->execute('SELECT id FROM knowledge_items LIMIT 1')->fetchColumn(0);
        $link = ['exam_domain_id' => $domain['id'], 'knowledge_item_id' => $knowledge];
        $db->insert('exam_domain_knowledge_items', $link);
        $this->rejectSql(fn() => $db->insert('exam_domain_knowledge_items', $link), 1062, 'PRIMARY');
        $this->rejectSql(fn() => $db->insert('exam_domain_knowledge_items', [
            'exam_domain_id' => $domain['id'], 'knowledge_item_id' => 0,
        ]), 1452, 'knowledge_item_id');
        $reference = [
            'exam_version_id' => $domain['exam_version_id'], 'exam_domain_id' => $domain['id'],
            'source_id' => $db->execute('SELECT id FROM sources LIMIT 1')->fetchColumn(0),
            'reference_location' => 'scope', 'purpose' => 'SCOPE', 'created' => self::NOW, 'modified' => self::NOW,
        ];
        $db->insert('exam_version_sources', $reference);
        $db->insert('exam_version_sources', ['exam_domain_id' => null] + $reference);
        $other = $db->execute('SELECT id FROM exam_versions WHERE id<>? LIMIT 1', [$domain['exam_version_id']])
            ->fetchColumn(0);
        $this->rejectSql(
            fn() => $db->insert('exam_version_sources', ['exam_version_id' => $other] + $reference),
            1452,
            'exam_domain_id',
        );
    }

    /** Check original constraints and the new relations independently of one another. */

    /** @param array<string,string> $connection Isolated migration options. */
    private function verifyWithdrawalReceiptConstraints(Connection $db, Migrations $migrations, array $connection): void
    {
        $table = 'withdrawal_deletion_receipts';
        $ddl = $db->execute("SHOW CREATE TABLE $table")->fetch('num')[1];
        $record = [
            'operation_uuid' => Text::uuid(), 'incarnation_uuid' => Text::uuid(),
            'verified_at' => self::NOW, 'verification_version' => 1,
            'verification_mac' => str_repeat('x', 32),
        ];
        $db->insert($table, $record);
        $this->rejectSql(fn() => $db->insert($table, array_replace(
            $record,
            ['operation_uuid' => 'invalid', 'incarnation_uuid' => Text::uuid()],
        )), 3819, 'chk_wdr_operation_uuid');
        $this->rejectSql(fn() => $db->insert($table, array_replace(
            $record,
            ['operation_uuid' => Text::uuid(), 'incarnation_uuid' => 'invalid'],
        )), 3819, 'chk_wdr_incarnation_uuid');
        $this->rejectSql(fn() => $db->insert($table, array_replace(
            $record,
            ['incarnation_uuid' => Text::uuid()],
        )), 1062, 'Duplicate entry');
        $this->rejectSql(fn() => $db->insert($table, array_replace(
            $record,
            ['operation_uuid' => Text::uuid()],
        )), 1062, 'Duplicate entry');
        $this->rejectSql(fn() => $db->insert($table, array_replace(
            $record,
            ['operation_uuid' => Text::uuid(), 'incarnation_uuid' => Text::uuid(), 'verification_version' => 2],
        )), 3819, 'chk_wdr_verification_version');
        $db->execute('DELETE FROM cake_migrations WHERE version = 20261205000001');
        $db->execute('ALTER TABLE withdrawal_deletion_receipts ALTER CHECK chk_wdr_verified_at NOT ENFORCED');
        $this->stops($migrations, $connection + ['target' => 20261205000001], 'definition requires review');
        $db->execute('ALTER TABLE withdrawal_deletion_receipts ALTER CHECK chk_wdr_verified_at ENFORCED');
        self::assertTrue($migrations->migrate($connection + ['target' => 20261205000001]));
        self::assertSame($record['verification_mac'], $db->execute(
            'SELECT verification_mac FROM withdrawal_deletion_receipts',
        )->fetchColumn(0));
        try {
            $migrations->rollback($connection + ['target' => 20261203000002]);
            self::fail('The receipt migration must require forward recovery.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('requires forward recovery', $exception->getMessage());
        }
        $db->delete($table, ['operation_uuid' => $record['operation_uuid']]);
        // ALTER CHECK can rewrite MySQL's literal introducers. Restore the original empty fixture definition.
        self::assertSame(0, (int)$db->execute("SELECT COUNT(*) FROM $table")->fetchColumn(0));
        $db->execute("DROP TABLE $table");
        $db->execute($ddl);
    }

    private function verifyConstraints(
        Connection $db,
        array $slot,
        int $owner,
        int $other,
        int $anotherExam,
        array $anotherVersion,
    ): void {
        $uuid = Text::uuid();
        $this->receipt($db, $uuid, $owner);
        $this->receipt($db, $uuid, $other);
        $this->receipt($db, $uuid, null, $owner);
        $this->receipt($db, $uuid, null, $other);
        $this->rejectSql(fn() => $this->receipt($db, $uuid, $owner), 1062, 'uq_receipts_member_operation');
        $this->rejectSql(fn() => $this->receipt($db, $uuid, null, $owner), 1062, 'uq_receipts_admin_operation');
        $this->rejectSql(fn() => $this->receipt($db, Text::uuid()), 3819, 'ck_receipts_one_actor');
        $this->rejectSql(fn() => $this->receipt($db, Text::uuid(), $owner, $other), 3819, 'ck_receipts_one_actor');
        $this->rejectSql(fn() => $this->receipt($db, Text::uuid(), PHP_INT_MAX), 1452, 'operation_receipts_ibfk_1');

        $answer = $this->fixture($db, $slot, $owner);
        $otherSession = $this->fixture($db, $slot, $owner);
        foreach (
            [
            [['member_id' => $other], 'fk_answers_session_scope'],
            [['exam_version_id' => $anotherExam], 'fk_answers_session_scope'],
            [['learning_session_item_id' => $otherSession['learning_session_item_id']], 'fk_answers_item_scope'],
            [['learning_session_id' => $otherSession['learning_session_id']], 'fk_answers_item_scope'],
            [
                ['question_version_id' => $anotherVersion['id'], 'question_id' => $anotherVersion['question_id']],
                'fk_answers_item_scope',
            ],
            ] as [$change, $constraint]
        ) {
            $this->rejectSql(fn() => $db->insert('answers', $change + $answer), 1452, $constraint);
        }
        $this->rejectSql(fn() => $db->insert('answers', [
            'question_id' => $anotherVersion['question_id'],
        ] + $answer), 1452, 'answers_ibfk_5');
        $this->rejectSql(fn() => $db->insert('answers', [
            'learning_session_item_id' => PHP_INT_MAX,
        ] + $answer), 1452, 'foreign key');
        $db->insert('answers', $answer);
        $this->rejectSql(fn() => $db->update(
            'learning_sessions',
            ['member_id' => $other],
            ['id' => $answer['learning_session_id']],
        ), 1451, 'fk_answers_session_scope');
        $this->rejectSql(fn() => $db->delete('learning_session_items', [
            'id' => $answer['learning_session_item_id'],
        ]), 1451, 'foreign key');
        $this->rejectSql(fn() => $db->insert('answers', ['id' => Text::uuid()] + $answer), 1062, 'learning_session_item_id');
    }

    /** Verify the two TB26 row forms and the approved PK, UQ, hash and member indexes. */
    private function verifyHistoryStorage(Connection $db): void
    {
        $incarnation = Text::uuid();
        $db->insert('members', [
            'google_sub' => 'gap007-withdrawal', 'email' => 'withdrawal@example.invalid', 'status' => 'ACTIVE',
            'incarnation_uuid' => $incarnation, 'created' => self::NOW, 'modified' => self::NOW,
        ]);
        $member = (int)$db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
        $guestExpiry = '2026-12-08 10:11:12.345678';
        $retention = '2026-12-10 01:02:03.123456';
        $guestHash = hash('sha256', 'gap007-source-fixture');
        $json = [
            'counts' => ['sessions' => 1, 'answers' => 1, 'bookmarks' => 0, 'tests' => 0],
            'member_incarnation_uuid' => $incarnation,
            'guest_absolute_expires_at' => str_replace(' ', 'T', $guestExpiry) . 'Z',
            'cleanup_pending' => true,
        ];
        $history = [
            'migration_uuid' => Text::uuid(), 'source_snapshot_uuid' => Text::uuid(), 'member_id' => $member,
            'snapshot_hash' => hash('sha256', 'gap007-snapshot-fixture', true),
            'source_guest_hash' => hex2bin($guestHash),
            'migrated_counts' => json_encode($json, JSON_THROW_ON_ERROR),
            'completed_at' => self::NOW, 'expires_at' => $retention, 'created' => self::NOW,
        ];
        $db->insert('history_migrations', $history);
        $this->rejectSql(fn() => $db->insert(
            'history_migrations',
            ['migration_uuid' => Text::uuid()] + $history,
        ), 1062, 'uq_history_snapshot_uuid');
        $this->rejectSql(fn() => $db->insert(
            'history_migrations',
            ['source_snapshot_uuid' => Text::uuid()] + $history,
        ), 1062, 'uq_history_migration_uuid');
        $otherSnapshot = ['source_snapshot_uuid' => Text::uuid(), 'migration_uuid' => Text::uuid()];
        $this->rejectSql(fn() => $db->insert(
            'history_migrations',
            ['member_id' => PHP_INT_MAX] + $otherSnapshot + $history,
        ), 1452, 'fk_history_member');
        $this->rejectSql(fn() => $db->insert(
            'history_migrations',
            ['source_guest_hash' => null] + $otherSnapshot + $history,
        ), 1048, 'source_guest_hash');
        $db->insert('history_migrations', $otherSnapshot + $history);
        $byGuest = 'SELECT member_id, OCTET_LENGTH(source_guest_hash) AS hash_bytes, expires_at, migrated_counts
            FROM history_migrations WHERE source_guest_hash=UNHEX(?) ORDER BY completed_at, id';
        $rows = $db->execute($byGuest, [$guestHash])->fetchAll('assoc');
        self::assertCount(2, $rows);
        self::assertSame(32, (int)$rows[0]['hash_bytes']);
        self::assertSame($retention, $rows[0]['expires_at']);
        self::assertEquals($json, json_decode($rows[0]['migrated_counts'], true, 32, JSON_THROW_ON_ERROR));
        self::assertSame(
            'source_guest_hash,completed_at',
            $db->execute("SELECT GROUP_CONCAT(column_name ORDER BY seq_in_index)
                FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='history_migrations'
                AND index_name='ix_history_guest_completed' AND non_unique=1")->fetchColumn(0),
        );
        $this->rejectSql(fn() => $db->delete('members', ['id' => $member]), 1451, 'fk_history_member');
        $db->update('history_migrations', [
            'member_id' => null, 'migrated_counts' => '{}', 'expires_at' => $guestExpiry,
        ], ['member_id' => $member]);
        $db->delete('members', ['id' => $member]);
        $rows = $db->execute($byGuest, [$guestHash])->fetchAll('assoc');
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            self::assertNull($row['member_id']);
            self::assertSame('{}', $row['migrated_counts']);
            self::assertSame($guestExpiry, $row['expires_at']);
        }
    }

    /** Exercise a submitted snapshot and a separate view of currently eligible answers. */
    private function verifyTestStorage(Connection $db, Connection $reader, int $member): void
    {
        $questions = $db->execute("SELECT e.id, e.exam_version_id, e.question_id, e.question_version_id, d.exam_domain_id
            FROM exam_questions e JOIN questions q ON q.id=e.question_id
            JOIN exam_question_domains d ON d.exam_question_id=e.id
            WHERE q.code LIKE 'practice-example-%' ORDER BY e.id LIMIT 4")->fetchAll('assoc');
        self::assertCount(4, $questions);
        $exam = $questions[0]['exam_version_id'];
        $session = Text::uuid();
        $db->insert('learning_sessions', [
            'id' => $session, 'member_id' => $member, 'exam_version_id' => $exam,
            'mode' => 'MOCK_TEST', 'status' => 'IN_PROGRESS', 'settings' => '{}',
            'started_at' => self::NOW, 'created' => self::NOW, 'modified' => self::NOW,
        ]);
        self::assertSame(0, (int)$db->execute(
            'SELECT COUNT(*) FROM test_results WHERE learning_session_id=?',
            [$session],
        )->fetchColumn(0));
        $slots = [];
        $choiceOrders = [];
        foreach ($questions as $position => $question) {
            $choiceOrders[$position] = array_map('intval', array_column($db->execute(
                'SELECT id FROM question_choices WHERE question_version_id=? ORDER BY sort_order, id',
                [$question['question_version_id']],
            )->fetchAll('num'), 0));
            $db->insert('learning_session_items', [
                'learning_session_id' => $session, 'exam_question_id' => $question['id'],
                'question_version_id' => $question['question_version_id'], 'position' => $position + 1,
                'choice_order' => json_encode($choiceOrders[$position], JSON_THROW_ON_ERROR),
                'status' => $position === 3 ? 'EXCLUDED' : 'UNANSWERED',
                'created' => self::NOW, 'modified' => self::NOW,
            ]);
            $slots[] = (int)$db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
        }
        $draft = [
            'learning_session_item_id' => $slots[0],
            'selected_choices' => json_encode([$choiceOrders[0][0]], JSON_THROW_ON_ERROR),
            'confidence' => null,
            'created' => self::NOW, 'modified' => self::NOW,
        ];
        $db->insert('test_draft_answers', $draft);
        $this->rejectSql(fn() => $db->insert('test_draft_answers', $draft), 1062, 'uq_test_draft_item');
        $this->rejectSql(fn() => $db->insert(
            'test_draft_answers',
            ['learning_session_item_id' => PHP_INT_MAX] + $draft,
        ), 1452, 'fk_test_draft_item');
        $this->rejectSql(fn() => $db->delete('learning_session_items', ['id' => $slots[0]]), 1451, 'fk_test_draft_item');
        $db->update('test_draft_answers', ['selected_choices' => '[]'], ['learning_session_item_id' => $slots[0]]);
        self::assertSame('[]', $db->execute(
            'SELECT selected_choices FROM test_draft_answers WHERE learning_session_item_id=?',
            [$slots[0]],
        )->fetchColumn(0));
        self::assertSame(0, (int)$db->execute(
            'SELECT COUNT(*) FROM answers WHERE learning_session_id=?',
            [$session],
        )->fetchColumn(0));

        $counts = [
            'question_count' => 4, 'answered_count' => 2, 'correct_count' => 1,
            'unanswered_count' => 1, 'excluded_count' => 1,
        ];
        $result = [
            'id' => Text::uuid(), 'learning_session_id' => $session, 'submitted_at' => self::NOW, 'created' => self::NOW,
        ] + $counts;
        $domain = [
            'test_result_id' => $result['id'], 'exam_domain_id' => $questions[0]['exam_domain_id'], 'created' => self::NOW,
        ] + $counts;
        $db->begin();
        $db->delete('test_draft_answers', ['learning_session_item_id' => $slots[0]]);
        $selections = [[$choiceOrders[0][0]], [$choiceOrders[1][0], $choiceOrders[1][2]]];
        foreach (array_slice($questions, 0, 2) as $position => $question) {
            $db->insert('answers', [
                'id' => Text::uuid(), 'learning_session_item_id' => $slots[$position], 'member_id' => $member,
                'learning_session_id' => $session, 'exam_version_id' => $exam, 'question_id' => $question['question_id'],
                'question_version_id' => $question['question_version_id'],
                'selected_choices' => json_encode($selections[$position], JSON_THROW_ON_ERROR),
                'is_correct' => (int)($position === 0), 'answered_at' => self::NOW, 'created' => self::NOW,
            ]);
            $db->update('learning_session_items', ['status' => 'ANSWERED'], ['id' => $slots[$position]]);
        }
        $db->insert('test_results', $result);
        $db->insert('test_domain_results', $domain);
        $db->update('learning_sessions', ['status' => 'COMPLETED', 'completed_at' => self::NOW], ['id' => $session]);
        self::assertSame(0, (int)$reader->execute(
            'SELECT COUNT(*) FROM test_results WHERE learning_session_id=?',
            [$session],
        )->fetchColumn(0));
        self::assertTrue($db->commit());

        $this->rejectSql(
            fn() => $db->insert('test_results', ['id' => Text::uuid()] + $result),
            1062,
            'uq_test_result_session',
        );
        $this->rejectSql(fn() => $db->insert(
            'test_results',
            ['id' => Text::uuid(), 'learning_session_id' => Text::uuid()] + $result,
        ), 1452, 'fk_test_result_session');
        $this->rejectSql(
            fn() => $db->update('test_results', ['unanswered_count' => 2], ['id' => $result['id']]),
            3819,
            'ck_test_result_counts',
        );
        $this->rejectSql(fn() => $db->insert('test_domain_results', $domain), 1062, 'uq_test_domain_result');
        $this->rejectSql(fn() => $db->insert(
            'test_domain_results',
            ['exam_domain_id' => PHP_INT_MAX] + $domain,
        ), 1452, 'fk_test_domain');
        $this->rejectSql(fn() => $db->insert(
            'test_domain_results',
            ['test_result_id' => Text::uuid()] + $domain,
        ), 1452, 'fk_test_domain_result');
        $this->rejectSql(fn() => $db->update('test_domain_results', [
            'correct_count' => 3,
        ], ['test_result_id' => $result['id']]), 3819, 'ck_test_domain_counts');
        $this->rejectSql(fn() => $db->delete('test_results', ['id' => $result['id']]), 1451, 'fk_test_domain_result');
        $this->rejectSql(fn() => $db->delete(
            'learning_sessions',
            ['id' => $session],
        ), 1451, 'foreign key');

        foreach (['zero' => [1, 0], 'unmeasured' => [0, 1]] as $label => [$answered, $excluded]) {
            $db->insert('exam_domains', [
                'exam_version_id' => $exam, 'code' => "gap007-$label", 'name' => $label, 'status' => 'PUBLISHED',
                'created' => self::NOW, 'modified' => self::NOW,
            ]);
            $domainId = (int)$db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
            $db->insert('exam_question_domains', [
                'exam_question_id' => $questions[$excluded ? 3 : 1]['id'], 'exam_domain_id' => $domainId,
            ]);
            $db->insert('test_domain_results', [
                'exam_domain_id' => $domainId, 'question_count' => 1, 'answered_count' => $answered,
                'correct_count' => 0, 'unanswered_count' => 0, 'excluded_count' => $excluded,
            ] + $domain);
            $score = $db->execute('SELECT correct_count / NULLIF(question_count - excluded_count, 0)
                FROM test_domain_results WHERE test_result_id=? AND exam_domain_id=?', [
                $result['id'], $domainId,
            ])->fetch('num');
            self::assertSame($excluded ? null : '0.0000', $score[0]);
        }

        $snapshot = $reader->execute('SELECT * FROM test_results WHERE id=?', [$result['id']])->fetch('assoc');
        $domainSql = 'SELECT * FROM test_domain_results WHERE test_result_id=? ORDER BY exam_domain_id';
        $domainSnapshot = $reader->execute($domainSql, [$result['id']])->fetchAll('assoc');
        $current = "SELECT COUNT(a.id), COALESCE(SUM(a.is_correct),0) FROM answers a
            JOIN question_versions v ON v.id=a.question_version_id
            WHERE a.learning_session_id=? AND a.invalidated_at IS NULL AND v.content_hidden=0";
        self::assertSame([2, 1], array_map('intval', $reader->execute($current, [$session])->fetch('num')));
        $db->transactional(function (Connection $db) use ($questions, $slots, $domain): void {
            $db->update('question_versions', ['content_hidden' => true], ['id' => $questions[0]['question_version_id']]);
            $db->update('answers', ['invalidated_at' => self::NOW], ['learning_session_item_id' => $slots[0]]);
            $db->delete('exam_question_domains', [
                'exam_question_id' => $questions[0]['id'], 'exam_domain_id' => $domain['exam_domain_id'],
            ]);
        });
        self::assertSame([1, 0], array_map('intval', $reader->execute($current, [$session])->fetch('num')));
        self::assertSame(
            $snapshot,
            $reader->execute('SELECT * FROM test_results WHERE id=?', [$result['id']])->fetch('assoc'),
        );
        self::assertSame($domainSnapshot, $reader->execute($domainSql, [$result['id']])->fetchAll('assoc'));
        self::assertSame(1, (int)$db->execute(
            'SELECT is_correct FROM answers WHERE learning_session_item_id=?',
            [$slots[0]],
        )->fetchColumn(0));

        // Verify the approved child-first order while keeping the fixture available for the rollback guard.
        $db->begin();
        $db->delete('test_domain_results', ['test_result_id' => $result['id']]);
        $db->delete('test_results', ['id' => $result['id']]);
        $db->delete('answers', ['learning_session_id' => $session]);
        $db->delete('learning_session_items', ['learning_session_id' => $session]);
        self::assertSame(1, $db->delete('learning_sessions', ['id' => $session])->rowCount());
        self::assertTrue($db->rollback());
    }

    /** Import multiple exam versions with equal timestamps, stopped bookmarks and conflicting member settings. */
    private function verifyGuestImport(Connection $db, int $member, array $slot, string $existingAnswer): void
    {
        $other = $db->execute(
            'SELECT id, exam_version_id, question_id, question_version_id FROM exam_questions
             WHERE exam_version_id <> ? ORDER BY id LIMIT 1',
            [$slot['exam_version_id']],
        )->fetch('assoc');
        self::assertIsArray($other);
        $stoppedBookmark = $db->execute(
            'SELECT id FROM questions WHERE id <> ? ORDER BY id LIMIT 1',
            [$slot['question_id']],
        )->fetchColumn(0);
        self::assertNotFalse($stoppedBookmark);
        $sessions = [];
        $last = Text::uuid();
        $first = Text::uuid();
        foreach ([[$slot, $last, 2, false], [$other, $first, 1, true]] as [$item, $answer, $order, $valid]) {
            $id = Text::uuid();
            $sessions[$id] = [
                'id' => $id, 'settings' => [], 'question_code' => null, 'reason' => null,
                'exam_id' => $item['exam_version_id'], 'mode' => 'PRACTICE', 'status' => 'PAUSED',
                'revision' => 4, 'position' => 1, 'started_at' => 1796259723, 'ended_at' => null,
                'slots' => [1 => [
                    'inclusion' => $item['id'], 'version' => $item['question_version_id'],
                    'question' => $item['question_id'], 'choices' => [2, 1], 'excluded' => false,
                ]],
                'answers' => [1 => [
                    'id' => $answer, 'selected' => [2], 'correct' => true, 'confidence' => 'HIGH',
                    'answered_at' => '2026-12-03T01:02:03.123456Z', 'valid' => $valid,
                    'guest_order' => $order, 'sequence' => 1,
                ]],
            ];
        }
        $data = [
            'sessions' => $sessions, 'bookmarks' => [$slot['question_id'] => 1796259723, $stoppedBookmark => 1796259723],
            'preferences' => [$slot['exam_version_id'] => ['question_count' => 20],
                $other['exam_version_id'] => ['question_count' => 5]],
        ];
        $store = new MemberStore($db, $member, 'isolated-insert-fixture', new OperationContext($db));
        $existingWhere = ['member_id' => $member, 'exam_version_id' => $slot['exam_version_id']];
        $db->begin();
        try {
            $db->insert('bookmarks', [
                'member_id' => $member, 'question_id' => $slot['question_id'],
                'created' => self::NOW, 'modified' => self::NOW,
            ]);
            $db->insert('learning_preferences', $existingWhere + [
                'settings' => '{"question_count":10}', 'revision' => 2, 'created' => self::NOW, 'modified' => self::NOW,
            ]);
            $db->update('questions', ['status' => 'SUSPENDED'], ['id' => $stoppedBookmark]);
            $counts = $store->importGuest($data);
            self::assertSame(['sessions' => 2, 'answers' => 2, 'bookmarks' => 1, 'tests' => 0], $counts);
            $rows = $db->execute(
                'SELECT id, exam_version_id, question_version_id, selected_choices, is_correct, confidence,
                    answered_at, invalidated_at FROM answers WHERE member_id = ? ORDER BY answered_at, accepted_sequence',
                [$member],
            )->fetchAll('assoc');
            [$left, $right] = array_slice($rows, -2);
            self::assertSame($first, $left['id']);
            self::assertSame($last, $right['id']);
            self::assertContains($existingAnswer, array_column(array_slice($rows, 0, -2), 'id'));
            self::assertSame($other['exam_version_id'], $left['exam_version_id']);
            self::assertSame($slot['question_version_id'], $right['question_version_id']);
            self::assertSame([2], json_decode($right['selected_choices'], true, 4, JSON_THROW_ON_ERROR));
            self::assertSame(1, (int)$right['is_correct']);
            self::assertSame('HIGH', $right['confidence']);
            self::assertSame(self::NOW, $right['answered_at']);
            self::assertNotNull($right['invalidated_at']);
            self::assertNull($left['invalidated_at']);
            self::assertSame(2, (int)$db->execute(
                'SELECT COUNT(*) FROM bookmarks WHERE member_id = ?',
                [$member],
            )->fetchColumn(0));
            [$kept, $imported] = array_map('intval', array_column($db->execute(
                'SELECT JSON_EXTRACT(settings, "$.question_count") AS count FROM learning_preferences
                 WHERE member_id = ? ORDER BY exam_version_id = ? DESC',
                [$member, $slot['exam_version_id']],
            )->fetchAll('assoc'), 'count'));
            self::assertSame([10, 5], [$kept, $imported]);
        } finally {
            self::assertTrue($db->rollback(true));
        }
        $id = array_key_first($sessions);
        $sessions[$id]['answers'][1]['id'] = $existingAnswer;
        $db->begin();
        try {
            $this->rejectSql(fn() => $store->importGuest(['sessions' => $sessions] + $data), 1062, 'PRIMARY');
        } finally {
            self::assertTrue($db->rollback(true));
        }
        self::assertFalse($db->execute('SELECT 1 FROM learning_sessions WHERE id = ?', [$id])->fetchColumn(0));
    }

    /** Create a fixed learning session and return the matching answer payload. */
    private function fixture(Connection $db, array $slot, int $member): array
    {
        $session = Text::uuid();
        $db->insert('learning_sessions', [
            'id' => $session, 'member_id' => $member, 'exam_version_id' => $slot['exam_version_id'],
            'mode' => 'PRACTICE', 'status' => 'IN_PROGRESS', 'settings' => '{}',
            'started_at' => self::NOW, 'created' => self::NOW, 'modified' => self::NOW,
        ]);
        $db->insert('learning_session_items', [
            'learning_session_id' => $session, 'exam_question_id' => $slot['id'],
            'question_version_id' => $slot['question_version_id'], 'position' => 1, 'choice_order' => '[1, 2]',
            'status' => 'ANSWERED', 'created' => self::NOW, 'modified' => self::NOW,
        ]);

        return [
            'id' => Text::uuid(), 'learning_session_item_id' => (int)$db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0),
            'member_id' => $member, 'learning_session_id' => $session, 'exam_version_id' => $slot['exam_version_id'],
            'question_id' => $slot['question_id'], 'question_version_id' => $slot['question_version_id'],
            'selected_choices' => '[2]', 'is_correct' => 0, 'confidence' => 'HIGH',
            'answered_at' => self::NOW, 'created' => self::NOW,
        ];
    }

    /** Insert a representative receipt without bypassing database checks. */
    private function receipt(Connection $db, string $op, ?int $member = null, ?int $admin = null): void
    {
        $db->execute(
            "INSERT INTO operation_receipts
            (operation_uuid, member_id, admin_id, operation_type, request_hash, result_reference, expires_at, created, modified)
            VALUES (?, ?, ?, 'PREFERENCE', UNHEX(SHA2('fixture',256)), JSON_QUOTE('bookmark'), NOW(6), ?, ?)",
            [$op, $member, $admin, self::NOW, self::NOW],
        );
    }

    /** Verify the additive migration with old rows and a failed retry on partial or unknown schema. */
    private function verifyPresentationMigration(Connection $db, Migrations $migrations, array $connection): void
    {
        $db->execute("INSERT INTO media_assets (code,media_type,rights_notes,status,created,modified)
            VALUES ('old-cover','IMAGE','Fixture rights','PUBLISHED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $db->execute("INSERT INTO materials (code,material_type,title,status,image_asset_id,created,modified)
            SELECT 'migration-book','WORKBOOK','Migration fixture','PUBLISHED',id,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)
            FROM media_assets WHERE code='old-cover'");
        $db->execute("INSERT INTO material_links (material_id,provider,affiliate_url,status,created,modified)
            SELECT id,'rakuten','https://shop.invalid/book','PUBLISHED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)
            FROM materials WHERE code='migration-book'");
        $db->execute("INSERT INTO material_exam_versions (material_id,exam_version_id,sort_order)
            SELECT m.id, v.id, 42 FROM materials m CROSS JOIN exam_versions v WHERE m.code='migration-book'
            ORDER BY v.id LIMIT 1");
        self::assertTrue($migrations->migrate($connection + ['target' => 20261211000001]));
        $this->assertTotals($db, [49, 432]);
        $db->execute(
            "UPDATE material_links SET affiliate_html=? WHERE provider='rakuten'",
            ['<a href="https://shop.invalid/book">元のHTML</a>'],
        );
        $preserved = ['materials', 'material_links', 'material_exam_versions', 'media_assets', 'certifications',
            'exam_versions', 'questions', 'question_versions', 'quality_reviews', 'learning_sessions', 'answers',
            'sources', 'exam_version_sources', 'question_version_sources'];
        $old = [];
        foreach ($preserved as $table) {
            $old[$table] = $db->execute("SELECT * FROM $table")->fetchAll('assoc');
        }
        $db->execute('ALTER TABLE materials ADD checked_on DATE');
        $this->stops($migrations, $connection, 'Guest column inventory mismatch');
        $db->execute('ALTER TABLE materials DROP checked_on');
        $db->execute("INSERT INTO cake_migrations(version,migration_name,breakpoint)
            VALUES (20261212000000,'Unknown',0)");
        $this->stops($migrations, $connection, 'Guest migration inventory mismatch');
        $db->execute('DELETE FROM cake_migrations WHERE version=20261212000000');

        self::assertTrue($migrations->migrate($connection));
        $this->assertTotals($db, [64, 591]);
        $driver = $db->getWriteDriver();
        self::assertInstanceOf(Mysql::class, $driver);
        self::assertCount(25, GuestSchema::verify($driver, GuestSchema::mysqlVersion($driver), allowSeedLedger: true));
        foreach ($old as $table => $rows) {
            $actual = $db->execute("SELECT * FROM $table")->fetchAll('assoc');
            if ($table === 'materials') {
                self::assertSame([null, null, null, null, null, null, null], array_slice(array_values($actual[0]), 12));
                $actual = array_map(static fn(array $row): array => array_slice($row, 0, 12), $actual);
            }
            if ($table === 'sources') {
                $actual = array_map(static function (array $source): array {
                    self::assertSame([null, null, null], array_slice(array_values($source), -3));

                    return array_slice($source, 0, -3);
                }, $actual);
            }
            self::assertSame($rows, $actual, $table);
        }
        foreach (
            ['certification_profiles', 'exam_version_profiles', 'exam_occurrences',
            'material_images', 'catalog_import_batches', 'catalog_import_items', 'aut_profiles',
            'aut_profile_revisions', 'aut_jobs', 'aut_job_attempts'] as $table
        ) {
            self::assertSame(0, (int)$db->execute("SELECT COUNT(*) FROM $table")->fetchColumn(0));
        }
        $exam = $db->execute('SELECT MIN(id) FROM exam_versions')->fetchColumn(0);
        $db->execute("INSERT INTO exam_version_profiles (exam_version_id,status,pass_rate_pct,pass_exam_year,
            pass_source_url,pass_checked_on,pass_conditions,fee_jpy,fee_source_url,fee_checked_on,created,modified)
            VALUES (?,'PUBLISHED',0,2025,'https://example.invalid/passes','2026-01-01','年度集計',
                0,'https://example.invalid/fees','2026-01-01',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", [$exam]);
        self::assertSame(['0.00', null, '年度集計', 0], $db->execute(
            'SELECT pass_rate_pct, pass_exam_session, pass_conditions, fee_jpy FROM exam_version_profiles',
        )->fetch('num'));
        $this->rejectSql(
            fn() => $db->execute('UPDATE exam_version_profiles SET pass_conditions=NULL'),
            3819,
            'ck_exam_version_profiles_pass',
        );
        $this->rejectSql(
            fn() => $db->execute('UPDATE exam_version_profiles SET study_hours_min=5'),
            3819,
            'ck_exam_version_profiles_study',
        );
        $this->rejectSql(fn() => $db->execute("UPDATE exam_version_profiles SET difficulty_level=1,
            difficulty_basis='ESTIMATE', difficulty_checked_on='2026-01-01'"), 3819, 'ck_exam_version_profiles_difficulty');
        $this->rejectSql(
            fn() => $db->execute("UPDATE exam_version_profiles SET status='PUBLISHED '"),
            3819,
            'ck_exam_version_profiles_status',
        );
        $occurrence = "INSERT INTO exam_occurrences (exam_version_id,code,kind,status,official_url,checked_on,created,modified)
            VALUES (?,'test','CBT','PUBLISHED','https://example.invalid/exam','2026-01-01',
                UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))";
        $this->rejectSql(fn() => $db->execute($occurrence, [4294967295]), 1452, 'fk_exam_occurrences_version');
        $db->execute($occurrence, [$exam]);
        $this->rejectSql(fn() => $db->execute($occurrence, [$exam]), 1062, 'uq_exam_occurrences_version_code');
        $this->rejectSql(
            fn() => $db->execute("UPDATE exam_occurrences SET kind='FIXED'"),
            3819,
            'ck_exam_occurrences_kind',
        );
        $this->rejectSql(
            fn() => $db->execute("UPDATE exam_occurrences SET apply_starts_precision='TIME'"),
            3819,
            'ck_exam_occurrences_apply_precision',
        );
        $this->rejectSql(
            fn() => $db->execute("UPDATE materials SET duration_seconds=0 WHERE code='migration-book'"),
            3819,
            'ck_materials_duration',
        );
        $this->rejectSql(
            fn() => $db->execute("UPDATE materials SET material_image_id=1 WHERE code='migration-book'"),
            3819,
            'ck_materials_image_reference',
        );
        $db->execute("DELETE FROM material_links WHERE provider='rakuten'");
        $db->execute("DELETE x FROM material_exam_versions x JOIN materials m ON m.id=x.material_id
            WHERE m.code='migration-book'");
        $db->execute("DELETE FROM materials WHERE code='migration-book'");
    }

    /** Check MySQL's error number and the constraint named in the rejection. */
    private function rejectSql(callable $write, int $number, string $constraint): void
    {
        try {
            $write();
            self::fail('Expected database rejection.');
        } catch (PDOException $exception) {
            $cause = $exception->getPrevious() ?? $exception;
            self::assertInstanceOf(PDOException::class, $cause);
            self::assertSame($number, $cause->errorInfo[1]);
            self::assertStringContainsStringIgnoringCase($constraint, $cause->getMessage());
        }
    }

    /** Check that migration stops on inconsistency before writing any DDL. */
    private function stops(Migrations $migrations, array $options, string $reason): void
    {
        try {
            $migrations->migrate($options);
            self::fail('Expected migration preflight failure.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString($reason, $exception->getMessage());
            $status = $migrations->status($options);
            self::assertSame('down', end($status)['status']);
        }
    }

    /** Snapshot all columns whose values must survive renumbering byte-for-byte. */
    private function answerContents(Connection $db): array
    {
        return $db->execute('SELECT id, learning_session_id, learning_session_item_id, member_id, exam_version_id,
            question_id, question_version_id, selected_choices, is_correct, confidence, answered_at, invalidated_at,
            created FROM answers ORDER BY id')->fetchAll('assoc');
    }

    /** Return the generated sequence, or zero for a row outside this connection's committed view. */
    private function sequence(Connection $db, string $id): int
    {
        return (int)$db->execute('SELECT accepted_sequence FROM answers WHERE id=?', [$id])->fetchColumn(0);
    }

    /** Exclude CakePHP's migration bookkeeping from application totals. */
    private function assertTotals(Connection $db, array $expected): void
    {
        $totals = $db->execute("SELECT COUNT(DISTINCT table_name), COUNT(*)
            FROM information_schema.columns WHERE table_schema=DATABASE()
            AND table_name NOT IN ('cake_migrations', 'cake_seeds')")->fetch('num');
        self::assertSame($expected, array_map('intval', $totals));
    }
}
