<?php
declare(strict_types=1);

namespace App\Test\TestCase\Poc03;

use App\Poc03\Learning;
use App\Poc03\Rejected;
use App\Poc03\Sandbox;
use App\Poc03\Transfer;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class TransferTest extends TestCase
{
    private PDO $db;
    private Transfer $transfer;
    private string $guest;
    private array $records;
    private int $now = 100;
    private const ANSWER = 'answer:00000000-0000-4000-8000-000000000002';

    protected function setUp(): void
    {
        if (getenv('POC03_TEST_MYSQL') === '1') {
            self::assertContains('mysql', PDO::getAvailableDrivers(), 'PDO MySQL is required');
            $this->db = Sandbox::mysql();
            $server = $this->db->query('SELECT VERSION()')->fetchColumn();
            self::assertStringNotContainsStringIgnoringCase('mariadb', $server);
            $engines = $this->db->query(
                "SELECT ENGINE FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN
                 ('poc03_transfers', 'poc03_learning', 'poc03_guests', 'poc03_members')",
            )->fetchAll(PDO::FETCH_COLUMN);
            self::assertSame(array_fill(0, 4, 'InnoDB'), $engines);
            foreach (['poc03_transfers', 'poc03_learning', 'poc03_guests'] as $table) {
                $this->db->exec('DELETE FROM ' . $table);
            }
        } else {
            $this->db = new PDO('sqlite::memory:');
            $this->db->exec('PRAGMA foreign_keys = ON');
            $schema = file_get_contents(dirname(__DIR__, 2) . '/Support/Poc03/schema.sql');
            $this->db->exec(str_replace(' ENGINE=InnoDB', '', $schema));
        }
        $this->transfer = new Transfer($this->db, fn(): int => $this->now);
        $this->records = Sandbox::records();
        $this->guest = $this->transfer->createGuest($this->records, 200);
    }

    public function testNewMemberAndCleanup(): void
    {
        $snapshot = $this->transfer->preview('sample-a', $this->guest);
        self::assertSame(6, array_sum($snapshot['counts']));
        $result = $this->migrate($snapshot);
        self::assertSame(6, $result['inserted']);
        self::assertSame(1, $result['progress']['correct']);
        self::assertEquals($this->records, $this->transfer->memberRecords('sample-a'));
        self::assertSame([], $this->guestRecords());
        self::assertSame([], $this->transfer->memberRecords('sample-b'));
    }

    public function testExistingMemberMerge(): void
    {
        $existing = $this->records;
        unset($existing['test:00000000-0000-4000-8000-000000000004']);
        $existing['setting:mode']['value'] = 'exam';
        $existing['bookmark:00000000-0000-4000-8000-000000000011'] = ['question' => 8];
        $existing['session:00000000-0000-4000-8000-000000000012'] = ['state' => 'interrupted'];
        $existing['answer:00000000-0000-4000-8000-000000000013'] = $existing[self::ANSWER];
        $incoming = $this->records;
        $incoming['bookmark:00000000-0000-4000-8000-000000000014'] = ['question' => 8];
        $incoming['answer:00000000-0000-4000-8000-000000000015'] = ['stopped' => true] + $incoming[self::ANSWER];
        $incoming['answer:00000000-0000-4000-8000-000000000016'] = ['void' => true] + $incoming[self::ANSWER];
        $this->seedMember($existing);
        $this->transfer->replaceGuestRecords($this->guest, 0, $incoming);
        $result = $this->migrate($this->transfer->preview('sample-a', $this->guest));
        self::assertEquals($existing + $incoming, $this->transfer->memberRecords('sample-a'));
        self::assertSame(['answers' => 2, 'correct' => 2, 'bookmarks' => [7, 8]], $result['progress']);
    }

    public function testReplayWithTwoPreviewsAndExpiry(): void
    {
        $first = $this->transfer->preview('sample-a', $this->guest);
        $second = $this->transfer->preview('sample-a', $this->guest);
        $otherMember = $this->transfer->preview('sample-b', $this->guest);
        $result = $this->migrate($first);
        $this->now = 200;
        self::assertSame($result, $this->migrate($first));
        self::assertSame($result, $this->migrate($second));
        $this->reject('guest-already-bound', fn() => $this->migrate($otherMember, 'sample-b'));
        self::assertCount(6, $this->transfer->memberRecords('sample-a'));
        self::assertSame([], $this->transfer->memberRecords('sample-b'));
    }

    public function testAuthenticationConsentTamperingAndExpiry(): void
    {
        $snapshot = $this->transfer->preview('sample-a', $this->guest);
        $this->reject('authentication-required', fn() => $this->migrate($snapshot, null));
        $this->reject('authentication-required', fn() => $this->migrate($snapshot, 'sample-unknown'));
        $this->reject('consent-required', fn() => $this->migrate($snapshot, 'sample-a', false));
        $this->reject('invalid-transfer', fn() => $this->migrate($snapshot, 'sample-b'));
        $this->reject('invalid-transfer', fn() => $this->migrate(['digest' => str_repeat('0', 64)] + $snapshot));
        $this->now = 200;
        $this->reject('guest-expired', fn() => $this->migrate($snapshot));
        $this->reject('guest-expired', fn() => $this->transfer->preview('sample-a', $this->guest));
        self::assertEquals($this->records, $this->guestRecords());
        self::assertSame([], $this->transfer->memberRecords('sample-a'));
    }

    public function testRevisionAndPayloadTampering(): void
    {
        $snapshot = $this->transfer->preview('sample-a', $this->guest);
        $changed = $this->records;
        $changed[self::ANSWER]['confidence'] = 2;
        $this->transfer->replaceGuestRecords($this->guest, 0, $changed);
        $this->reject('stale-revision', fn() => $this->transfer->replaceGuestRecords($this->guest, 0, $changed));
        $this->reject('stale-snapshot', fn() => $this->migrate($snapshot));
        $current = $this->transfer->preview('sample-a', $this->guest);
        $this->db->prepare('UPDATE poc03_guests SET records = ? WHERE id = ?')
            ->execute([Learning::encode($this->records), $this->guest]);
        $this->reject('stale-snapshot', fn() => $this->migrate($current));
    }

    public function testConflictingIdRollsBackAndPreservesExistingData(): void
    {
        $existing = ['bookmark:00000000-0000-4000-8000-000000000003' => ['question' => 9]];
        $this->seedMember($existing);
        $snapshot = $this->transfer->preview('sample-a', $this->guest);
        $this->reject('record-conflict', fn() => $this->migrate($snapshot));
        self::assertEquals($existing, $this->transfer->memberRecords('sample-a'));
        self::assertEquals($this->records, $this->guestRecords());
        self::assertSame(0, (int)$this->db->query(
            'SELECT COUNT(*) FROM poc03_transfers WHERE completed_at IS NOT NULL',
        )->fetchColumn());
    }

    public function testMissingReferenceRollsBack(): void
    {
        $invalid = $this->records;
        $invalid[self::ANSWER]['session'] = '00000000-0000-4000-8000-000000000099';
        $this->db->prepare('UPDATE poc03_guests SET records = ? WHERE id = ?')
            ->execute([Learning::encode($invalid), $this->guest]);
        $this->reject('missing-session', fn() => $this->migrate($this->transfer->preview('sample-a', $this->guest)));
        self::assertSame([], $this->transfer->memberRecords('sample-a'));
    }

    public static function failures(): array
    {
        return [
            'insertion' => ['insert', false],
            'before commit' => ['before-commit', false],
            'lost reply' => ['after-commit', true],
            'cleanup failed' => ['cleanup', true],
        ];
    }

    #[DataProvider('failures')]
    public function testRecovery(string $stage, bool $committed): void
    {
        $snapshot = $this->transfer->preview('sample-a', $this->guest);
        $broken = new Transfer($this->db, fn(): int => $this->now, static function (string $point) use ($stage): void {
            if ($point === $stage) {
                throw new RuntimeException('injected-failure');
            }
        });
        try {
            $broken->migrate('sample-a', $this->guest, $snapshot['id'], $snapshot['digest'], true);
            self::fail('Expected a simulated failure');
        } catch (RuntimeException $error) {
            self::assertSame('injected-failure', $error->getMessage());
        }
        self::assertEquals($committed ? $this->records : [], $this->transfer->memberRecords('sample-a'));
        self::assertEquals($this->records, $this->guestRecords());
        self::assertSame($committed ? 1 : 0, (int)$this->db->query(
            'SELECT COUNT(*) FROM poc03_transfers WHERE completed_at IS NOT NULL',
        )->fetchColumn());
        $this->now = $committed ? 200 : 101;
        self::assertSame(6, $this->migrate($snapshot)['inserted']);
        self::assertSame([], $this->guestRecords());
    }

    public function testMissingCommittedSnapshotLeavesGuestRecordsIntact(): void
    {
        $snapshot = $this->transfer->preview('sample-a', $this->guest);
        $transfer = new Transfer($this->db, fn(): int => $this->now, function (string $point) use ($snapshot): void {
            if ($point === 'after-commit') {
                $this->db->prepare('DELETE FROM poc03_transfers WHERE id = ?')->execute([$snapshot['id']]);
            }
        });

        $this->reject('invalid-transfer', fn() => $transfer->migrate(
            'sample-a',
            $this->guest,
            $snapshot['id'],
            $snapshot['digest'],
            true,
        ));
        self::assertEquals($this->records, $this->guestRecords());
        self::assertEquals($this->records, $this->transfer->memberRecords('sample-a'));
    }

    public function testNewAndUpdatedRecordsSurviveCleanup(): void
    {
        $snapshot = $this->transfer->preview('sample-a', $this->guest);
        $newKey = 'answer:00000000-0000-4000-8000-000000000011';
        $bookmark = 'bookmark:00000000-0000-4000-8000-000000000003';
        $session = 'session:00000000-0000-4000-8000-000000000001';
        $records = $this->records;
        $records[$newKey] = ['correct' => false] + $records[self::ANSWER];
        $records[$bookmark]['question'] = 9;
        $transfer = new Transfer($this->db, fn(): int => $this->now, function (string $point) use ($records): void {
            if ($point === 'after-commit') {
                $this->transfer->replaceGuestRecords($this->guest, 0, $records);
            }
        });
        $transfer->migrate('sample-a', $this->guest, $snapshot['id'], $snapshot['digest'], true);
        $remaining = array_intersect_key($records, array_flip([$newKey, $bookmark, $session]));
        self::assertEquals($remaining, $this->guestRecords());
        $this->migrate($snapshot);
        self::assertEquals($remaining, $this->guestRecords());
    }

    public function testIdenticalRecreatedAnswerSurvivesCleanup(): void
    {
        $snapshot = $this->transfer->preview('sample-a', $this->guest);
        $transfer = new Transfer($this->db, fn(): int => $this->now, function (string $point): void {
            if ($point === 'after-commit') {
                $withoutAnswer = array_diff_key($this->records, [self::ANSWER => true]);
                $this->transfer->replaceGuestRecords($this->guest, 0, $withoutAnswer);
                $this->transfer->replaceGuestRecords($this->guest, 1, $this->records);
            }
        });
        $transfer->migrate('sample-a', $this->guest, $snapshot['id'], $snapshot['digest'], true);
        $remaining = array_intersect_key($this->records, array_flip([
            self::ANSWER,
            'session:00000000-0000-4000-8000-000000000001',
        ]));
        self::assertEquals($remaining, $this->guestRecords());
        $this->migrate($snapshot);
        self::assertEquals($remaining, $this->guestRecords());
        $new = $this->transfer->preview('sample-a', $this->guest);
        self::assertSame(0, $this->migrate($new)['inserted']);
        self::assertSame([], $this->guestRecords());
    }

    public function testDbRejectsDuplicateKey(): void
    {
        $this->seedMember($this->records);
        $this->expectException(PDOException::class);
        $this->seedMember($this->records);
    }

    public static function workers(): array
    {
        return [
            'concurrent tabs' => ['before-commit', 'sample-a', false],
            'concurrent second account' => ['before-commit', 'sample-b', false],
            'process killed before commit' => ['before-commit', 'sample-a', true],
            'connection lost after commit' => ['after-commit', 'sample-a', true],
        ];
    }

    #[DataProvider('workers')]
    public function testIndependentMysqlWorkers(string $point, string $secondMember, bool $kill): void
    {
        if (getenv('POC03_TEST_MYSQL') !== '1') {
            self::markTestSkipped('Requires two independent MySQL connections');
        }
        $first = $this->transfer->preview('sample-a', $this->guest);
        $second = $this->transfer->preview($secondMember, $this->guest);
        [$worker, $pipes] = $this->worker('sample-a', $first, $point);
        try {
            self::assertSame("paused\n", fgets($pipes[1]));
            if ($kill) {
                proc_terminate($worker, 9);
                self::assertFalse(fgets($pipes[1]));
                self::assertCount(
                    $point === 'before-commit' ? 0 : 6,
                    $this->transfer->memberRecords('sample-a'),
                );
                self::assertEquals($this->records, $this->guestRecords());
            }
            [$other, $otherPipes] = $this->worker($secondMember, $second, '');
            try {
                if (!$kill) {
                    self::assertSame([], $this->transfer->memberRecords('sample-a'));
                    $read = [$otherPipes[1]];
                    $write = $except = null;
                    self::assertSame(0, stream_select($read, $write, $except, 0, 200000));
                    fwrite($pipes[0], "continue\n");
                    self::assertSame(6, Learning::decode(fgets($pipes[1]))['inserted']);
                }
                $reply = fgets($otherPipes[1]);
                if ($secondMember === 'sample-b') {
                    self::assertSame("guest-already-bound\n", $reply);
                } else {
                    self::assertSame(6, Learning::decode($reply)['inserted']);
                }
            } finally {
                $this->closeWorker($other, $otherPipes);
            }
        } finally {
            $this->closeWorker($worker, $pipes);
        }
        self::assertCount(6, $this->transfer->memberRecords('sample-a'));
        self::assertSame([], $this->transfer->memberRecords('sample-b'));
        self::assertSame([], $this->guestRecords());
    }

    private function worker(string $member, array $snapshot, string $pause): array
    {
        $script = dirname(__DIR__, 2) . '/Support/Poc03/worker.php';
        $process = proc_open(
            [PHP_BINARY, '-c', php_ini_loaded_file(), $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        stream_set_timeout($pipes[1], 10);
        fwrite($pipes[0], Learning::encode([$member, $this->guest, $snapshot, $pause]) . "\n");
        try {
            self::assertSame("ready\n", fgets($pipes[1]));
        } catch (Throwable $error) {
            $this->closeWorker($process, $pipes);
            throw $error;
        }

        return [$process, $pipes];
    }

    private function closeWorker($process, array $pipes): void
    {
        proc_terminate($process);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);
    }

    private function migrate(array $snapshot, ?string $member = 'sample-a', bool $consent = true): array
    {
        return $this->transfer->migrate($member, $this->guest, $snapshot['id'], $snapshot['digest'], $consent);
    }

    private function guestRecords(): array
    {
        $statement = $this->db->prepare('SELECT records FROM poc03_guests WHERE id = ?');
        $statement->execute([$this->guest]);

        return Learning::decode($statement->fetchColumn());
    }

    private function seedMember(array $records): void
    {
        $statement = $this->db->prepare('INSERT INTO poc03_learning VALUES (?, ?, ?, ?)');
        foreach ($records as $key => $row) {
            [$kind, $id] = explode(':', $key, 2);
            $statement->execute(['sample-a', $kind, $id, Learning::encode($row)]);
        }
    }

    private function reject(string $reason, callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected rejection: ' . $reason);
        } catch (Rejected $error) {
            self::assertSame($reason, $error->getMessage());
        }
    }
}
