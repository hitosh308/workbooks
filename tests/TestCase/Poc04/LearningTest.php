<?php
declare(strict_types=1);

namespace App\Test\TestCase\Poc04;

use App\Poc02\SessionKind;
use App\Poc02\Sessions;
use App\Poc02\SessionStore;
use App\Poc04\Learning;
use App\Poc04\Rejected;
use App\Poc04\Store;
use App\Test\Support\Poc04\Connection;
use App\Test\Support\Poc04\Worker;
use Closure;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LearningTest extends TestCase
{
    private PDO $admin;
    private PDO $db;
    private Learning $learning;
    private string $database;
    /**
     * @var list<Worker>
     */
    private array $workers = [];

    protected function setUp(): void
    {
        if (getenv('POC04_MYSQL_PORT') === false) {
            self::markTestSkipped('BLOCKED: disposable MySQL POC04_MYSQL_PORT is not configured.');
        }
        $this->admin = Connection::open();
        self::assertMatchesRegularExpression('/^8\.(?:0|4)\./', $this->admin->query('SELECT VERSION()')->fetchColumn());
        $this->database = 'poc04_' . bin2hex(random_bytes(8));
        $this->admin->exec("CREATE DATABASE `$this->database`");
        $this->db = Connection::open($this->database);
        foreach (['schema.sql', 'seed.sql'] as $file) {
            $sql = file_get_contents(dirname(__DIR__, 2) . '/Support/Poc04/' . $file);
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                $this->db->exec($statement);
            }
        }
        $this->learning = new Learning(new Store($this->db));
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            $worker->close();
        }
        if (isset($this->db) && $this->db->inTransaction()) {
            $this->db->rollBack();
        }
        if (isset($this->database)) {
            $this->admin->exec("DROP DATABASE `$this->database`");
        }
    }

    public function testParallelRevisionAndIndependentSessions(): void
    {
        $root = sys_get_temp_dir() . '/' . $this->database;
        $kind = SessionKind::Member;
        $store = new SessionStore($root, $kind);
        $store->provisionAccounts();
        $members = new Sessions($store, $kind);
        try {
            $deviceA = $members->handle(null, 'login', ['subject' => 'sample-a'])['cookie']->getValue();
            $deviceB = $members->handle(null, 'login', ['subject' => 'sample-a'])['cookie']->getValue();
            $memberId = static function (string $cookie) use ($members): int {
                // POC-02's fixture subject maps to the POC-04 fixture account.
                self::assertSame('sample-a', $members->memberSubject($cookie));

                return 1;
            };
            $id = $this->session();
            $other = $this->session();
            $firstArgs = [$memberId($deviceA), $this->uuid(1), $id, 0, 1, $this->uuid(11), 1];
            $first = $this->worker('answer', $firstArgs, 'answer_saved');
            self::assertSame(['event' => 'answer_saved'], $first->receive());
            $stale = $this->worker('answer', [$memberId($deviceB), $this->uuid(2), $id, 0, 2, $this->uuid(12), 2]);
            $this->waitForLock($stale, $first->connection);
            $independent = $this->worker('answer', [$memberId($deviceB), $this->uuid(3), $other, 0, 1, $this->uuid(13), 1]);
            self::assertSame(1, $independent->receive()['result']['revision']);
            $first->resume();
            $receipt = $first->receive()['result'];
            self::assertSame(1, $receipt['revision']);
            self::assertSame(['rejected' => 'stale_revision'], $stale->receive());
            $firstArgs[0] = $memberId($deviceA);
            self::assertEquals($receipt, $this->learning->answer(...$firstArgs));
            self::assertCount(1, $this->learning->history($memberId($deviceB), $id));
            $retry = [$memberId($deviceB), $this->uuid(2), $id, 1, 2, $this->uuid(12), 2];
            self::assertSame(2, $this->learning->answer(...$retry)['revision']);
            self::assertCount(2, $this->learning->history($memberId($deviceB), $id));
            $members->handle($deviceA, 'logout');
            self::assertNull($members->memberSubject($deviceA));
            self::assertSame(2, $this->learning->state($memberId($deviceB), $id)['revision']);
            $this->rejects('not_found', fn() => $this->learning->answer(2, $this->uuid(4), $id, 2, 2, $this->uuid(14), 2));
        } finally {
            foreach (glob($root . '/member/{*,.lock}', GLOB_BRACE) as $file) {
                unlink($file);
            }
            rmdir($root . '/member');
            rmdir($root);
        }
    }

    public function testLostResponseRepeatAndConflictingOperation(): void
    {
        $id = $this->session();
        $op = 'abcdef12-abcd-4abc-8abc-abcdef123456';
        $answer = 'abcdef12-abcd-4abc-8abc-abcdef123457';
        $lost = $this->worker('answer_without_response', [1, $op, $id, 0, 1, $answer, 1]);
        self::assertTrue($lost->reachedEof());
        self::assertSame(1, $this->learning->state(1, $id)['revision']);
        $this->learning->answer(1, $this->uuid(2), $id, 1, 2, $this->uuid(3), 2);
        $replay = $this->learning->answer(1, strtoupper($op), $id, 0, 1, strtoupper($answer), 1);
        self::assertEquals(['answer_id' => $answer, 'revision' => 1], $replay);
        $this->rejects('operation_id_conflict', fn() => $this->learning->answer(1, $op, $id, 0, 1, $answer, 2));
        $this->rejects('not_found', fn() => $this->learning->answer(2, $op, $id, 0, 1, $answer, 1));
        $other = $this->learning->start(2, 1, 1, 'practice');
        $secondResult = $this->learning->answer(2, $op, $other, 0, 1, $this->uuid(4), 1);
        self::assertSame($this->uuid(4), $secondResult['answer_id']);
        $this->db->exec('UPDATE members SET active=0 WHERE id=1');
        $this->rejects('unauthorized', fn() => $this->learning->answer(1, $op, $id, 0, 1, $answer, 1));
    }

    public function testParallelOperationIdOnDifferentSessions(): void
    {
        $id = $this->session();
        $other = $this->session();
        $args = [1, $this->uuid(1), $id, 0, 1, $this->uuid(2), 1];
        $first = $this->worker('answer', $args, 'receipt_saved');
        self::assertSame(['event' => 'receipt_saved'], $first->receive());
        $same = $this->worker('answer', $args);
        $conflict = $this->worker('answer', [1, $this->uuid(1), $other, 0, 1, $this->uuid(3), 1]);
        $this->waitForLock($same, $first->connection);
        $this->waitForLock($conflict, $first->connection);
        $first->resume();
        self::assertEquals($first->receive()['result'], $same->receive()['result']);
        self::assertSame(['rejected' => 'operation_id_conflict'], $conflict->receive());
        self::assertSame(0, $this->learning->state(1, $other)['revision']);
    }

    public function testConcurrentDifferentAnswerIdsCannotGradeTheSameSlotTwice(): void
    {
        $id = $this->session();
        $first = $this->worker('answer', [1, $this->uuid(1), $id, 0, 1, $this->uuid(11), 1], 'answer_saved');
        self::assertSame(['event' => 'answer_saved'], $first->receive());
        $second = $this->worker('answer', [1, $this->uuid(2), $id, 0, 1, $this->uuid(12), 4]);
        $this->waitForLock($second, $first->connection);
        $first->resume();
        self::assertSame($this->uuid(11), $first->receive()['result']['answer_id']);
        self::assertSame(['rejected' => 'already_answered'], $second->receive());
        $answers = $this->learning->history(1, $id);
        self::assertCount(1, $answers);
        self::assertSame(1, $answers[0]['correct']);
        self::assertSame($this->uuid(11), $answers[0]['answer_id']);
        self::assertSame(1, $this->rowCount('operations'));
    }

    public function testAnswerUuidCollisionAcrossSessionsRollsBackTheLosingRevision(): void
    {
        $id = $this->session();
        $other = $this->session();
        $uuid = $this->uuid(11);
        $first = $this->worker('answer', [1, $this->uuid(1), $id, 0, 1, $uuid, 1], 'answer_saved');
        self::assertSame(['event' => 'answer_saved'], $first->receive());
        $second = $this->worker('answer', [1, $this->uuid(2), $other, 0, 1, $uuid, 4]);
        $this->waitForLock($second, $first->connection);
        $first->resume();
        self::assertSame($uuid, $first->receive()['result']['answer_id']);
        self::assertSame(['rejected' => 'answer_id_used'], $second->receive());
        self::assertSame(0, $this->learning->state(1, $other)['revision']);
        self::assertSame(1, $this->rowCount('answers'));
        self::assertSame(1, $this->rowCount('operations'));
    }

    public function testSubmissionSerializesConcurrentSubmitAndDraft(): void
    {
        $id = $this->session('test');
        $this->learning->draft(1, $this->uuid(1), $id, 0, 1, 1);
        self::assertNull($this->learning->state(1, $id)['grade']);
        self::assertSame(0, $this->rowCount('grades'));
        $submit = $this->worker('submit', [1, $this->uuid(2), $id, 1], 'test_answer_saved');
        self::assertSame(['event' => 'test_answer_saved'], $submit->receive());
        $edit = $this->worker('draft', [1, $this->uuid(3), $id, 1, 1, 3]);
        $repeat = $this->worker('submit', [1, $this->uuid(4), $id, 1]);
        $this->waitForLock($edit, $submit->connection);
        $this->waitForLock($repeat, $submit->connection);
        $submit->resume();
        self::assertEquals($submit->receive()['result'], $repeat->receive()['result']);
        self::assertSame(['rejected' => 'invalid_state'], $edit->receive());
        $this->rejects('invalid_state', fn() => $this->learning->draft(1, $this->uuid(5), $id, 2, 2, 2));
        self::assertSame(['effective' => 2, 'correct' => 1, 'rate' => 0.5], $this->learning->state(1, $id)['grade']);
        self::assertSame(1, $this->rowCount('grades'));
        self::assertSame(1, $this->rowCount('answers'));
    }

    public function testRollbackOfScoringAndReceiptThenRetry(): void
    {
        $id = $this->session('test');
        $this->learning->draft(1, $this->uuid(1), $id, 0, 1, 1);
        $this->learning->draft(1, $this->uuid(2), $id, 1, 2, 2);
        foreach (['test_answer_saved', 'receipt_saved'] as $failAt) {
            $faulty = new Learning(new Store($this->db), static function (string $event) use ($failAt): void {
                if ($event === $failAt) {
                    throw new RuntimeException('injected failure');
                }
            });
            try {
                $faulty->submit(1, $this->uuid(3), $id, 2);
                self::fail('Expected the injected failure.');
            } catch (RuntimeException $failure) {
                self::assertSame('injected failure', $failure->getMessage());
            }
            $state = $this->learning->state(1, $id);
            self::assertSame('open', $state['state']);
            self::assertSame(2, $state['revision']);
            self::assertCount(2, $state['drafts']);
            self::assertSame(0, $this->rowCount('answers'));
            self::assertSame(0, $this->rowCount('grades'));
            self::assertSame(2, $this->rowCount('operations'));
        }
        $this->learning->submit(1, $this->uuid(3), $id, 2);
        self::assertSame(2, $this->rowCount('answers'));
        self::assertSame(1, $this->rowCount('grades'));
    }

    public function testBookmarkReplayAndExpiredReceipt(): void
    {
        $add = [1, $this->uuid(1), 0, 1, 1, true];
        $remove = [1, $this->uuid(2), 1, 1, 1, false];
        self::assertSame(['sequence' => 1], $this->learning->bookmark(...$add));
        self::assertSame(['sequence' => 1], $this->learning->bookmark(...$add));
        self::assertSame(['sequence' => 2], $this->learning->bookmark(...$remove));
        self::assertSame(['sequence' => 2], $this->learning->bookmark(...$remove));
        self::assertSame(['sequence' => 1], $this->learning->bookmark(...$add));
        self::assertSame([], $this->learning->syncState(1)['bookmarks']);
        $this->db->exec('DELETE FROM operations');
        $this->rejects('stale_sequence', fn() => $this->learning->bookmark(...$add));
        self::assertSame([], $this->learning->syncState(1)['bookmarks']);
    }

    public function testParallelDeviceSyncAndLastAcceptedMutationWins(): void
    {
        $add = $this->worker('bookmark', [1, $this->uuid(1), 0, 1, 1, true], 'receipt_saved');
        self::assertSame(['event' => 'receipt_saved'], $add->receive());
        $remove = $this->worker('bookmark', [1, $this->uuid(2), 1, 1, 1, false]);
        $stale = $this->worker('settings', [1, $this->uuid(3), 0, 25]);
        $this->waitForLock($remove, $add->connection);
        $this->waitForLock($stale, $add->connection);
        $add->resume();
        self::assertSame(['sequence' => 1], $add->receive()['result']);
        self::assertSame(['sequence' => 2], $remove->receive()['result']);
        self::assertSame(['rejected' => 'stale_sequence'], $stale->receive());
        self::assertSame(['sequence' => 3], $this->learning->settings(1, $this->uuid(3), 2, 25));
        self::assertSame(['sequence' => 4], $this->learning->settings(1, $this->uuid(4), 3, 30));
        self::assertSame(['sequence' => 3], $this->learning->settings(1, $this->uuid(3), 2, 25));
        self::assertSame(
            ['sequence' => 4, 'question_count' => 30, 'bookmarks' => []],
            $this->learning->syncState(1),
        );
    }

    public function testNormalVersionSwitchKeepsStartedSessionsPinned(): void
    {
        $original = $this->session();
        $this->learning->publish(1, 1, 1, 2);
        $new = $this->session();
        $this->learning->publish(1, 1, 1, 3);
        $latest = $this->session();
        foreach ([$original => 1, $new => 2, $latest => 3] as $id => $version) {
            self::assertSame($version, $this->learning->state(1, $id)['slots'][0]['version_no']);
            $this->learning->answer(1, $this->uuid($version), $id, 0, 1, $this->uuid(10 + $version), $version);
            $answer = $this->learning->history(1, $id)[0];
            self::assertSame($version, $answer['version_no']);
            self::assertSame(1, $answer['correct']);
        }
        self::assertSame(2, (int)$this->db->query('SELECT COUNT(*) FROM offerings WHERE active_problem IS NULL')->fetchColumn());
    }

    public static function stopScopes(): iterable
    {
        yield 'qualification' => ['qualification', [1], true];
        yield 'exam' => ['exam', [1, 1], true];
        yield 'problem' => ['problem', [1, 1], false];
        yield 'version' => ['version', [1, 1, 1], false];
        yield 'offering' => ['offering', [1, 1, 1, 1], false];
    }

    #[DataProvider('stopScopes')]
    public function testStopScopesExcludeFromFutureQuestionsAndExistingSessions(string $scope, array $key, bool $ends): void
    {
        $id = $this->session();
        $this->learning->stop($scope, $key);
        $expected = $ends ? 'ended' : 'excluded_slot';
        $this->rejects($expected, fn() => $this->learning->answer(1, $this->uuid(1), $id, 0, 1, $this->uuid(2), 1));
        self::assertSame($ends ? 'ended' : 'open', $this->learning->state(1, $id)['state']);
        if ($ends) {
            $this->rejects('ended', fn() => $this->session());
        } else {
            $fresh = $this->session();
            self::assertSame([2], array_column($this->learning->state(1, $fresh)['slots'], 'problem_id'));
            $this->learning->stop('problem', [1, 2]);
            self::assertSame('ended', $this->learning->state(1, $id)['state']);
            $this->rejects('ended', fn() => $this->session());
        }
        self::assertSame(0, $this->rowCount('answers'));
    }

    public function testAnswerThenConcurrentStopPreservesOriginalResultAndHidesBody(): void
    {
        $id = $this->session();
        $args = [1, $this->uuid(1), $id, 0, 1, $this->uuid(11), 1];
        $answer = $this->worker('answer', $args, 'answer_saved');
        self::assertSame(['event' => 'answer_saved'], $answer->receive());
        $stop = $this->worker('stop', ['version', [1, 1, 1]]);
        $this->waitForLock($stop, $answer->connection);
        $answer->resume();
        $original = $answer->receive()['result'];
        self::assertSame(['result' => null, 'retries' => []], $stop->receive());
        self::assertEquals($original, $this->learning->answer(...$args));
        $history = $this->learning->history(1, $id);
        self::assertSame(1, $history[0]['correct']);
        self::assertFalse($history[0]['valid']);
        self::assertNull($history[0]['body']);
        self::assertSame([], $this->learning->review(1, $id));
        self::assertSame([2], array_column($this->learning->state(1, $id)['slots'], 'problem_id'));
    }

    public function testStopThenConcurrentAnswerDoesNotScore(): void
    {
        $id = $this->session();
        $stop = $this->worker('stop', ['offering', [1, 1, 1, 1]], 'scope_stopped');
        self::assertSame(['event' => 'scope_stopped'], $stop->receive());
        $answer = $this->worker('answer', [1, $this->uuid(1), $id, 0, 1, $this->uuid(11), 1]);
        $this->waitForLock($answer, $stop->connection);
        $stop->resume();
        self::assertSame(['result' => null, 'retries' => []], $stop->receive());
        self::assertSame(['rejected' => 'excluded_slot'], $answer->receive());
        self::assertSame(0, $this->rowCount('answers'));
        self::assertSame(0, $this->rowCount('operations'));
        self::assertSame(0, $this->learning->state(1, $id)['revision']);
    }

    public function testTestGradeExcludesStoppedSlotsAndReturnsNullRateForNoQuestions(): void
    {
        $id = $this->session('test');
        $pending = $this->session('test');
        $this->learning->draft(1, $this->uuid(1), $id, 0, 1, 1);
        $this->learning->draft(1, $this->uuid(2), $id, 1, 2, 2);
        $this->learning->stop('problem', [1, 1]);
        $this->learning->submit(1, $this->uuid(3), $id, 2);
        self::assertSame(['effective' => 1, 'correct' => 1, 'rate' => 1], $this->learning->state(1, $id)['grade']);
        self::assertSame([2], array_column($this->learning->review(1, $id), 'slot_no'));
        $this->learning->stop('problem', [1, 2]);
        self::assertSame(['effective' => 0, 'correct' => 0, 'rate' => null], $this->learning->state(1, $id)['grade']);
        self::assertSame(1, $this->learning->history(1, $id)[0]['correct']);
        self::assertFalse($this->learning->history(1, $id)[0]['valid']);
        self::assertNull($this->learning->state(1, $pending)['grade']);
        $this->rejects('ended', fn() => $this->learning->submit(1, $this->uuid(4), $pending, 0));
        self::assertSame('ended', $this->learning->state(1, $pending)['state']);
        self::assertSame(1, $this->rowCount('grades'));
    }

    public function testDatabaseRejectsInvalidReferencesAndConstraints(): void
    {
        $id = $this->session();
        $sql = 'INSERT INTO answers (answer_id,session_id,member_id,slot_no,qualification_id,exam_id,problem_id,'
            . 'version_no,choice,correct,revision) VALUES ';
        $this->learning->answer(1, $this->uuid(1), $id, 0, 1, $this->uuid(2), 1);
        $this->learning->bookmark(1, $this->uuid(3), 0, 1, 1, true);
        $statements = [
            ['INSERT INTO members (id) VALUES (1)', 1062],
            ['INSERT INTO members (id,active) VALUES (3,NULL)', 1048],
            ['INSERT INTO exams (qualification_id,exam_id) VALUES (99,1)', 1452],
            ['INSERT INTO offerings (qualification_id,exam_id,problem_id,version_no) VALUES (1,1,1,2)', 1062],
            ['INSERT INTO offerings (qualification_id,exam_id,problem_id,version_no) VALUES (2,1,2,1)', 1452],
            ["INSERT INTO slots VALUES ($id,3,1,2,1,1)", 1452],
            ["UPDATE learning_sessions SET state='broken' WHERE id=$id", 3819],
            ["UPDATE learning_sessions SET state='OPEN' WHERE id=$id", 3819],
            ["UPDATE learning_sessions SET qualification_id=99 WHERE id=$id", 1451],
            [$sql . "('duplicate-slot',$id,1,1,1,1,1,1,1,1,1)", 1062],
            [$sql . "('wrong-owner',$id,2,2,1,1,2,1,1,0,1)", 1452],
            [$sql . "('bad-version',$id,1,2,1,1,2,99,1,0,1)", 1452],
            [$sql . "('wrong-problem',$id,1,2,1,1,1,1,1,0,1)", 1452],
            ['INSERT INTO bookmarks VALUES (1,1,1)', 1062],
            ['INSERT INTO operations (member_id,operation_id,kind,target_id,request_hash)'
                . ' SELECT member_id,operation_id,kind,target_id,request_hash FROM operations LIMIT 1', 1062],
            ['DELETE FROM versions WHERE qualification_id=1 AND problem_id=1 AND version_no=1', 1451],
        ];
        foreach ($statements as [$statement, $errno]) {
            try {
                $this->db->exec($statement);
                self::fail("Expected MySQL error $errno for $statement");
            } catch (PDOException $failure) {
                self::assertSame($errno, $failure->errorInfo[1], $statement);
            }
        }
    }

    public function testRealDeadlockRetriesWholeTransaction(): void
    {
        $worker = $this->worker('deadlock');
        self::assertSame(['event' => 'second_locked'], $worker->receive());
        $this->db->beginTransaction();
        $this->db->exec('UPDATE preferences SET question_count=20 WHERE member_id=1');
        $this->db->exec('UPDATE versions SET body=CONCAT(body,\' extra\')');
        $worker->resume();
        $this->waitForLock($worker, (int)$this->db->query('SELECT CONNECTION_ID()')->fetchColumn());
        $this->db->query('SELECT member_id FROM preferences WHERE member_id=2 FOR UPDATE')->closeCursor();
        $this->db->commit();
        self::assertSame(['result' => 1, 'retries' => [1213]], $worker->receive());
        self::assertSame(11, $this->learning->syncState(2)['question_count']);
    }

    public function testLockTimeoutRetriesAreBoundedAndRollBackPreviousStatements(): void
    {
        $this->db->beginTransaction();
        $this->db->query('SELECT member_id FROM preferences WHERE member_id=1 FOR UPDATE')->closeCursor();
        $worker = $this->worker('timeout');
        $this->waitForLock($worker, (int)$this->db->query('SELECT CONNECTION_ID()')->fetchColumn());
        $failed = $worker->receive();
        self::assertSame(1205, $failed['errno']);
        self::assertSame([1205, 1205], $failed['retries']);
        $this->db->rollBack();
        self::assertSame(10, $this->learning->syncState(2)['question_count']);
    }

    public function testUtcJstAndIdenticalImportedTimestamps(): void
    {
        $id = $this->session();
        $this->learning->answer(1, $this->uuid(1), $id, 0, 1, $this->uuid(2), 1);
        $utc = $this->db->query('SELECT ABS(TIMESTAMPDIFF(SECOND,answered_at,UTC_TIMESTAMP())) FROM answers')->fetchColumn();
        self::assertLessThan(5, $utc);
        $firstImport = $this->session();
        $secondImport = $this->session();
        // Model inserting legacy rows with the original UTC timestamp.
        $insert = $this->db->prepare(
            'INSERT INTO answers (answer_id,session_id,member_id,slot_no,qualification_id,exam_id,problem_id,'
            . 'version_no,choice,correct,revision,answered_at) VALUES (?,?,1,1,1,1,1,1,1,1,1,?)',
        );
        foreach ([$firstImport, $secondImport] as $session) {
            $insert->execute([$this->uuid($session + 10), $session, '2025-01-01 00:00:00.123456']);
        }
        $history = $this->learning->history(1, $firstImport);
        self::assertSame('2025-01-01 00:00:00.123456', $history[0]['answered_at']);
        self::assertSame('2025-01-01T09:00:00.123456+09:00', $history[0]['answered_at_jst']);
        $latest = $this->db->query(
            'SELECT session_id FROM answers WHERE member_id=1 AND qualification_id=1 AND problem_id=1'
            . ' ORDER BY answered_at DESC,id DESC',
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([$id, $secondImport, $firstImport], $latest);
    }

    private function worker(string $method, array $args = [], ?string $pauseAt = null): Worker
    {
        $worker = new Worker($this->database, $method, $args, $pauseAt);
        $this->workers[] = $worker;

        return $worker;
    }

    private function waitForLock(Worker $worker, int $blocker): void
    {
        $deadline = hrtime(true) + 1_500_000_000;
        $query = $this->admin->prepare(
            'SELECT 1 FROM performance_schema.data_lock_waits w'
            . ' JOIN performance_schema.threads r ON r.thread_id=w.requesting_thread_id'
            . ' JOIN performance_schema.threads b ON b.thread_id=w.blocking_thread_id'
            // InnoDB can materialize an implicit insert lock on the waiting thread.
            . ' LEFT JOIN information_schema.innodb_trx t'
            . ' ON t.trx_id=CAST(w.blocking_engine_transaction_id AS CHAR)'
            . ' WHERE r.processlist_id=? AND (t.trx_mysql_thread_id=? OR (t.trx_id IS NULL AND b.processlist_id=?))',
        );
        do {
            $query->execute([$worker->connection, $blocker, $blocker]);
            if ($query->fetchColumn() !== false) {
                return;
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);
        self::fail("Connection $worker->connection did not wait for $blocker in InnoDB.");
    }

    private function session(string $mode = 'practice'): int
    {
        return $this->learning->start(1, 1, 1, $mode);
    }

    private function uuid(int $number): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $number);
    }

    private function rowCount(string $table): int
    {
        return (int)$this->db->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    }

    private function rejects(string $reason, Closure $operation): void
    {
        try {
            $operation();
            self::fail("Expected the operation to be rejected with $reason.");
        } catch (Rejected $failure) {
            self::assertSame($reason, $failure->getMessage());
        }
    }
}
