<?php
declare(strict_types=1);

namespace App\Test\Support\Poc04;

use RuntimeException;

final class Worker
{
    /**
     * @var resource
     */
    private $process;

    /**
     * @var array<resource>
     */
    private array $pipes = [];

    public readonly int $connection;

    public function __construct(string $database, string $method, array $args, ?string $pauseAt)
    {
        $command = [
            PHP_BINARY, '-c', php_ini_loaded_file(), __DIR__ . '/process.php',
            json_encode([$database, $method, $args, $pauseAt], JSON_THROW_ON_ERROR),
        ];
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR];
        $this->process = proc_open($command, $descriptors, $this->pipes);
        if (!is_resource($this->process)) {
            throw new RuntimeException('Could not start the MySQL test worker.');
        }
        stream_set_timeout($this->pipes[1], 12);
        $this->connection = $this->receive()['connection'];
    }

    public function receive(): array
    {
        $line = fgets($this->pipes[1]);
        if ($line === false) {
            throw new RuntimeException('MySQL test worker stopped or timed out.');
        }

        return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    }

    public function reachedEof(): bool
    {
        return fgets($this->pipes[1]) === false && feof($this->pipes[1]);
    }

    public function resume(): void
    {
        fwrite($this->pipes[0], "continue\n");
        fflush($this->pipes[0]);
    }

    public function close(): void
    {
        fclose($this->pipes[0]);
        fclose($this->pipes[1]);
        proc_terminate($this->process);
        proc_close($this->process);
    }
}
