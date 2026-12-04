<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Account;

use App\Service\Account\WithdrawalRecordStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class WithdrawalRecordStoreTest extends TestCase
{
    private string $directory;
    private WithdrawalRecordStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/withdrawal-' . bin2hex(random_bytes(12));
        mkdir($this->directory, 0700);
        mkdir($this->directory . '/witness', 0700);
        $initial = '{"version":0,"records":[]}';
        file_put_contents($this->directory . '/records', $initial);
        file_put_contents($this->directory . '/witness/latest', hash('sha256', $initial));
        touch($this->directory . '/witness/lock');
        $this->store = new WithdrawalRecordStore($this->directory, $this->directory . '/witness');
    }

    protected function tearDown(): void
    {
        unlink($this->directory . '/records');
        unlink($this->directory . '/witness/latest');
        unlink($this->directory . '/witness/lock');
        rmdir($this->directory . '/witness');
        rmdir($this->directory);
        parent::tearDown();
    }

    public function testStaleVersionCannotReplaceConsumedState(): void
    {
        self::assertTrue($this->store->compareAndSwap(0, ['attempt' => ['status' => 'unused']]));
        self::assertTrue($this->store->compareAndSwap(1, ['attempt' => ['status' => 'consumed']]));
        $secondWorker = new WithdrawalRecordStore($this->directory, $this->directory . '/witness');
        self::assertFalse($secondWorker->compareAndSwap(1, ['attempt' => ['status' => 'unused']]));
        self::assertSame(['attempt' => ['status' => 'consumed']], $secondWorker->read()['records']);
    }

    public function testIndependentProcessesRaceOnTheSameVersion(): void
    {
        $script = <<<'PHP'
            require $argv[1];
            $store = new App\Service\Account\WithdrawalRecordStore($argv[2], $argv[2] . '/witness');
            fwrite(STDOUT, "ready\n");
            fgets(STDIN);
            echo $store->compareAndSwap(0, ['attempt' => ['status' => 'consumed']]) ? 'won' : 'lost';
            PHP;
        $workers = [];
        try {
            for ($index = 0; $index < 2; $index++) {
                $process = proc_open(
                    [PHP_BINARY, '-r', $script, ROOT . '/vendor/autoload.php', $this->directory],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                );
                self::assertIsResource($process);
                $workers[] = [$process, $pipes];
                stream_set_timeout($pipes[1], 5);
                self::assertSame("ready\n", fgets($pipes[1]));
            }
            foreach ($workers as [, $pipes]) {
                fwrite($pipes[0], "start\n");
            }
            $results = [];
            foreach ($workers as [, $pipes]) {
                $results[] = stream_get_contents($pipes[1]);
            }
            sort($results);
            self::assertSame(['lost', 'won'], $results);
            self::assertSame(1, $this->store->read()['version']);
        } finally {
            foreach ($workers as [$process, $pipes]) {
                proc_terminate($process);
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                proc_close($process);
            }
        }
    }

    public function testRestoringOldRecordsFailsClosed(): void
    {
        self::assertTrue($this->store->compareAndSwap(0, ['attempt' => ['status' => 'unused']]));
        $backup = file_get_contents($this->directory . '/records');
        self::assertTrue($this->store->compareAndSwap(1, ['attempt' => ['status' => 'consumed']]));
        file_put_contents($this->directory . '/records', $backup);
        $this->expectException(RuntimeException::class);
        $this->store->read();
    }

    public function testInterruptedPublicationRejectsBothReadsAndWrites(): void
    {
        file_put_contents($this->directory . '/witness/latest', hash('sha256', '{"version":1,"records":[]}'));
        try {
            $this->store->read();
            self::fail('Mismatched snapshot was accepted');
        } catch (RuntimeException $error) {
            self::assertSame('Withdrawal state unavailable', $error->getMessage());
        }
        $this->expectException(RuntimeException::class);
        $this->store->compareAndSwap(0, []);
    }
}
