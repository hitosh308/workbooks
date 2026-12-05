<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Deletion;

use App\Service\Deletion\IsolatedBackupCatalog;
use App\Service\Deletion\IsolatedRestoreFence;
use App\Service\Deletion\WithdrawalTransitionRejected;
use PHPUnit\Framework\TestCase;

final class IsolatedRestoreFenceTest extends TestCase
{
    private string $directory;
    private string|false $environment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->environment = getenv('APP_ENV');
        putenv('APP_ENV=gap011-isolated');
        $this->directory = sys_get_temp_dir() . '/restore-fence-' . bin2hex(random_bytes(12));
        mkdir($this->directory, 0700);
        touch($this->directory . '/lock');
        file_put_contents($this->directory . '/generation', '0');
        file_put_contents($this->directory . '/catalog', '{}');
        file_put_contents($this->directory . '/witness', hash('sha256', '{}'));
    }

    protected function tearDown(): void
    {
        if (is_file($this->directory . '/generation')) {
            unlink($this->directory . '/generation');
        }
        unlink($this->directory . '/catalog');
        unlink($this->directory . '/witness');
        unlink($this->directory . '/lock');
        rmdir($this->directory);
        putenv($this->environment === false ? 'APP_ENV' : 'APP_ENV=' . $this->environment);
        parent::tearDown();
    }

    public function testReopenedFenceRejectsAnEarlierGeneration(): void
    {
        $first = new IsolatedRestoreFence($this->directory);
        $old = $first->run(static fn(int $generation): int => $generation);
        $second = new IsolatedRestoreFence($this->directory);

        $second->run(function (int $generation) use ($old, $second): void {
            $this->assertSame($old + 1, $generation);
            $second->requireCurrent($generation);
            $this->expectException(WithdrawalTransitionRejected::class);
            $second->requireCurrent($old);
        });
    }

    public function testBusyFenceRefusesAnotherOperation(): void
    {
        $first = new IsolatedRestoreFence($this->directory);
        $second = new IsolatedRestoreFence($this->directory);
        $first->run(function (int $generation) use ($first, $second): void {
            $first->requireCurrent($generation);
            $this->expectException(WithdrawalTransitionRejected::class);
            $second->run(static fn(int $next): int => $next);
        });
    }

    public function testKilledWorkerLeavesItsGenerationConsumed(): void
    {
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $fence = new App\Service\Deletion\IsolatedRestoreFence($argv[1]);
            $fence->run(static function (int $generation): void {
                fwrite(STDOUT, $generation . PHP_EOL);
                fgets(STDIN);
            });
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-r', $worker, $this->directory],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
            $pipes,
            dirname(__DIR__, 4),
        );
        $this->assertIsResource($process);
        try {
            stream_set_timeout($pipes[1], 5);
            $this->assertSame("1\n", fgets($pipes[1]));
            $this->assertTrue(proc_terminate($process, 9));
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($process);
        }
        $fence = new IsolatedRestoreFence($this->directory);
        $this->assertSame(2, $fence->run(static fn(int $generation): int => $generation));
    }

    public function testMissingGenerationIsNeverReinitialized(): void
    {
        unlink($this->directory . '/generation');
        $fence = new IsolatedRestoreFence($this->directory);

        try {
            $fence->run(static fn(int $generation): int => $generation);
            $this->fail('Missing generation was accepted');
        } catch (WithdrawalTransitionRejected) {
            $this->assertFileDoesNotExist($this->directory . '/generation');
        }
    }

    public function testAcquisitionTracksUnknownMediaAndThirtyDayRetention(): void
    {
        $fence = new IsolatedRestoreFence($this->directory);
        $catalog = new IsolatedBackupCatalog($fence, $this->directory . '/catalog', $this->directory . '/witness');
        $fence->run(function (int $generation) use ($catalog): void {
            $now = time();
            $catalog->begin($generation, 'base', 'dump', 'sandbox/base', [], $now);
            $catalog->begin($generation, 'delta', 'incremental', 'sandbox/delta', ['base'], $now);
            $catalog->finish($generation, 'base', $now, null, null);
            $entries = $catalog->read($generation);

            $this->assertSame($now + 30 * 86400, $entries['base']['retainUntil']);
            $this->assertSame('unknown', $entries['base']['recoverability']);
            $this->assertNull($entries['base']['keyGenerations']);
            $this->assertSame(['base'], $entries['delta']['parents']);
            $this->assertNull($entries['delta']['endedAt']);
        });
    }

    public function testCatalogRejectsBytesThatDisagreeWithIndependentWitness(): void
    {
        $fence = new IsolatedRestoreFence($this->directory);
        $catalog = new IsolatedBackupCatalog($fence, $this->directory . '/catalog', $this->directory . '/witness');
        file_put_contents($this->directory . '/catalog', '{"other":{}}');

        $this->expectException(WithdrawalTransitionRejected::class);
        $fence->run($catalog->read(...));
    }
}
