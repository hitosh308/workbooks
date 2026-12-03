<?php
declare(strict_types=1);

namespace App\Test\TestCase\Database;

use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Datasource\ConnectionManager;
use Cake\Utility\Text;
use Migrations\Migrations;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PracticePhysicalDesignTest extends TestCase
{
    private const NAME = 'gap007';
    private const BASELINE = 20261202000001;
    private const NOW = '2026-12-03 01:02:03.123456';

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
        $options = ['connection' => self::NAME];
        $legacy = $options + ['target' => self::BASELINE];

        try {
            self::assertStringStartsWith('8.4.', (string)$db->execute('SELECT VERSION()')->fetchColumn(0));
            self::assertTrue($migrations->migrate($legacy));
            $this->assertTotals($db);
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
            self::assertTrue($migrations->migrate($options));
            self::assertTrue($migrations->migrate($options));
            $this->assertTotals($db);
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

    /** Check original constraints and the new relations independently of one another. */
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
    private function assertTotals(Connection $db): void
    {
        $totals = $db->execute("SELECT COUNT(DISTINCT table_name), COUNT(*)
            FROM information_schema.columns WHERE table_schema=DATABASE()
            AND table_name NOT IN ('cake_migrations', 'cake_seeds')")->fetch('num');
        self::assertSame([28, 249], array_map('intval', $totals));
    }
}
