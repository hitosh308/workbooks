<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Deletion;

use App\Service\Deletion\DeletionLedger;
use App\Service\Deletion\DeletionRecord;
use App\Service\Deletion\IsolatedLedgerStorage;
use App\Service\Deletion\LedgerCommit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class DeletionLedgerTest extends TestCase
{
    private const GENERATION = 'a0000000-0000-4000-8000-000000000001';
    private const OPERATION = 'b0000000-0000-4000-8000-000000000001';
    private const OTHER_GENERATION = 'a0000000-0000-4000-8000-000000000002';
    private const OTHER_OPERATION = 'b0000000-0000-4000-8000-000000000002';

    private string $objects;
    private string $witness;
    private string|false $oldEnvironment;
    private DeletionLedger $ledger;
    private LedgerCommit $genesis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->oldEnvironment = getenv('APP_ENV');
        putenv('APP_ENV=gap011-isolated');
        $name = '/gap011-' . bin2hex(random_bytes(12));
        $this->objects = sys_get_temp_dir() . $name;
        $this->witness = '/dev/shm' . $name;
        mkdir($this->objects, 0700);
        mkdir($this->witness, 0700);
        $this->ledger = $this->ledger();
        $this->genesis = $this->ledger->genesis();
        touch($this->witness . '/lock');
        $this->setWitness($this->genesis);
    }

    protected function tearDown(): void
    {
        foreach ([$this->objects, $this->witness] as $directory) {
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
        putenv($this->oldEnvironment === false ? 'APP_ENV' : 'APP_ENV=' . $this->oldEnvironment);
        parent::tearDown();
    }

    public function testVerifiedLookupResolutionAndFixedScanAcrossKeyRotation(): void
    {
        self::assertNull($this->ledger->lookup(self::GENERATION));
        self::assertNull($this->ledger->resolve(self::OPERATION));
        self::assertTrue($this->ledger->publish($this->genesis, self::record()));
        $first = $this->ledger->latest();
        self::assertSame(self::record()->fields(), $this->ledger->lookup(self::GENERATION)?->fields());
        self::assertSame(self::record()->fields(), $this->ledger->resolve(self::OPERATION)?->fields());
        self::assertNull($this->ledger->lookup(self::OTHER_GENERATION));

        $rotated = $this->ledger(active: 2, keys: [1 => str_repeat('a', 32), 2 => str_repeat('b', 32)]);
        self::assertTrue($rotated->publish($first, self::record(other: true)));
        self::assertSame(2, $rotated->latest()->keyGeneration);
        self::assertCount(2, $rotated->scan());
        self::assertSame([self::GENERATION], array_keys($rotated->scan($first)));
        self::assertSame([], $rotated->scan($this->genesis));
        $this->reject(fn() => $this->ledger(active: 2, keys: [2 => str_repeat('b', 32)])->lookup(self::GENERATION));
    }

    public function testPriorOperationRemainsResolvableAndAncestorsMustExist(): void
    {
        self::assertTrue($this->ledger->publish($this->genesis, self::record()));
        $first = $this->ledger->latest();
        $replacement = new DeletionRecord(self::OTHER_OPERATION, self::GENERATION, 'AUTHORIZED', 1000, 1001);
        self::assertTrue($this->ledger->publish($first, $replacement));
        self::assertSame($replacement->fields(), $this->ledger->lookup(self::GENERATION)?->fields());
        self::assertSame(self::record()->fields(), $this->ledger->resolve(self::OPERATION)?->fields());
        $reused = new DeletionRecord(self::OPERATION, self::OTHER_GENERATION, 'PREPARED', null, 1002);
        $this->reject(fn() => $this->ledger->publish($this->ledger->latest(), $reused));

        unlink($this->objects . '/' . $first->root);
        $this->reject(fn() => $this->ledger->lookup(self::OTHER_GENERATION));
    }

    public function testConcurrentSeparateGenerationCandidatesOnlyOneCommits(): void
    {
        $first = $this->worker('before');
        $second = $this->worker('before', other: true);
        try {
            foreach ([$first, $second] as [, $pipes]) {
                fwrite($pipes[0], "continue\n");
            }
            $results = [trim(stream_get_contents($first[1][1])), trim(stream_get_contents($second[1][1]))];
            sort($results);
            self::assertSame(['committed', 'conflict'], $results);
            self::assertCount(1, $this->ledger->scan());
            self::assertFalse($this->ledger->publish($this->genesis, self::record()));
            $loser = $this->ledger->lookup(self::GENERATION) === null ? self::record() : self::record(other: true);
            self::assertTrue($this->ledger->publish($this->ledger->latest(), $loser));
            self::assertCount(2, $this->ledger->scan());
        } finally {
            $this->closeWorker($first);
            $this->closeWorker($second);
        }
    }

    public function testCrashBeforeCasAndLostResponseAfterCas(): void
    {
        $before = $this->worker('before');
        $this->closeWorker($before, kill: true);
        self::assertSame($this->genesis->fields(), $this->ledger->latest()->fields());
        self::assertNull($this->ledger->resolve(self::OPERATION));
        $this->reject(fn() => $this->ledger->scan($before[2]));

        $after = $this->worker('after');
        $this->closeWorker($after, kill: true);
        self::assertSame($after[2]->fields(), $this->ledger()->latest()->fields());
        self::assertSame(self::record()->fields(), $this->ledger()->resolve(self::OPERATION)?->fields());
        self::assertFalse($this->ledger()->publish($this->genesis, self::record()));
    }

    public static function faults(): array
    {
        return array_map(static fn(string $fault): array => [$fault], [
            'record missing', 'record changed', 'root missing', 'witness missing', 'all objects gone',
            'old root', 'wrong environment', 'wrong ledger', 'wrong key generation',
            'invalid format', 'unknown key', 'wrong signature', 'invalid genesis',
        ]);
    }

    #[DataProvider('faults')]
    public function testRejectsDamageWithoutReinitialization(string $fault): void
    {
        self::assertTrue($this->ledger->publish($this->genesis, self::record()));
        $latest = $this->ledger->latest();
        $rootPath = $this->objects . '/' . $latest->root;
        $root = json_decode(file_get_contents($rootPath), true, 12, JSON_THROW_ON_ERROR);
        $body = json_decode($root[0], true, 12, JSON_THROW_ON_ERROR);
        $record = $this->objects . '/' . $body[5][2][self::GENERATION];
        switch ($fault) {
            case 'record missing':
                unlink($record);
                break;
            case 'record changed':
                file_put_contents($record, '{}');
                break;
            case 'root missing':
                unlink($rootPath);
                break;
            case 'witness missing':
                unlink($this->witness . '/latest');
                break;
            case 'all objects gone':
                foreach (glob($this->objects . '/*') ?: [] as $file) {
                    unlink($file);
                }
                break;
            case 'old root':
                copy($this->objects . '/' . $this->genesis->root, $rootPath);
                break;
            case 'wrong environment':
                $this->setWitness(new LedgerCommit('different', 'withdrawals', 1, $latest->root, 1));
                break;
            case 'wrong ledger':
                $this->setWitness(new LedgerCommit('fixture', 'different', 1, $latest->root, 1));
                break;
            case 'wrong key generation':
                $this->setWitness(new LedgerCommit('fixture', 'withdrawals', 1, $latest->root, 2));
                break;
            case 'invalid genesis':
                $this->setWitness(new LedgerCommit('fixture', 'withdrawals', 0, $latest->root, 1));
                break;
            default:
                // Readdress the altered root to exercise validation beyond its SHA-256 digest.
                if ($fault === 'invalid format') {
                    $body[0] = 2;
                } elseif ($fault === 'unknown key') {
                    $body[4] = 99;
                }
                $bytes = json_encode($body, JSON_THROW_ON_ERROR);
                $mac = $fault === 'wrong signature' ? str_repeat('0', 64) : hash_hmac('sha256', $bytes, str_repeat('a', 32));
                $envelope = json_encode([$bytes, $mac], JSON_THROW_ON_ERROR);
                $digest = hash('sha256', $envelope);
                file_put_contents($this->objects . '/' . $digest, $envelope);
                $this->setWitness(new LedgerCommit('fixture', 'withdrawals', 1, $digest, $body[4]));
        }
        $this->reject(fn() => $this->ledger()->lookup(self::OTHER_GENERATION));
        $this->reject(fn() => $this->ledger()->publish($latest, self::record(other: true)));
        if ($fault === 'witness missing') {
            self::assertFileDoesNotExist($this->witness . '/latest');
        }
        if ($fault === 'all objects gone') {
            self::assertSame([], glob($this->objects . '/*'));
        }
    }

    public function testIsolationGuardRejectsProductionAndSharedMount(): void
    {
        $this->reject(fn() => new IsolatedLedgerStorage($this->objects, $this->objects));
        putenv('APP_ENV=production');
        $this->reject(fn() => new IsolatedLedgerStorage($this->objects, $this->witness));
    }

    private function ledger(int $active = 1, array $keys = [1 => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa']): DeletionLedger
    {
        return new DeletionLedger(
            new IsolatedLedgerStorage($this->objects, $this->witness),
            'fixture',
            'withdrawals',
            $active,
            $keys,
        );
    }

    private static function record(bool $other = false): DeletionRecord
    {
        return new DeletionRecord(
            $other ? self::OTHER_OPERATION : self::OPERATION,
            $other ? self::OTHER_GENERATION : self::GENERATION,
            'PREPARED',
            null,
            1000,
        );
    }

    private function setWitness(LedgerCommit $commit): void
    {
        file_put_contents($this->witness . '/latest', json_encode($commit->fields(), JSON_THROW_ON_ERROR));
    }

    private function reject(callable $operation): void
    {
        try {
            $operation();
        } catch (RuntimeException) {
            self::assertTrue(true);

            return;
        }
        self::fail('Unverified state was accepted');
    }

    private function worker(string $mode, bool $other = false): array
    {
        $record = self::record($other);
        $process = proc_open(
            [PHP_BINARY, ROOT . '/tests/Support/Deletion/worker.php', $this->objects, $this->witness,
                $mode, $record->operation, $record->incarnation],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        try {
            stream_set_timeout($pipes[1], 10);
            $fields = json_decode((string)fgets($pipes[1]), true, 8, JSON_THROW_ON_ERROR);

            return [$process, $pipes, DeletionLedger::commit($fields)];
        } catch (Throwable $error) {
            $this->closeWorker([$process, $pipes], kill: true);
            throw $error;
        }
    }

    private function closeWorker(array $worker, bool $kill = false): void
    {
        [$process, $pipes] = $worker;
        if ($kill) {
            self::assertTrue(proc_terminate($process, 9));
            $deadline = hrtime(true) + 5_000_000_000;
            do {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    break;
                }
                usleep(1000);
            } while (hrtime(true) < $deadline);
            self::assertTrue($status['signaled']);
            self::assertSame(9, $status['termsig']);
        }
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);
    }
}
