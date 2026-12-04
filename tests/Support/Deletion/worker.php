<?php
declare(strict_types=1);

use App\Service\Deletion\DeletionLedger;
use App\Service\Deletion\DeletionRecord;
use App\Service\Deletion\IsolatedLedgerStorage;
use App\Service\Deletion\LedgerCommit;
use App\Service\Deletion\LedgerStorage;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$storage = new class ($argv[1], $argv[2], $argv[3]) implements LedgerStorage {
    private IsolatedLedgerStorage $inner;

    public function __construct(string $objects, string $witness, private readonly string $mode)
    {
        $this->inner = new IsolatedLedgerStorage($objects, $witness);
    }

    public function latest(): LedgerCommit
    {
        return $this->inner->latest();
    }

    public function object(string $digest): string
    {
        return $this->inner->object($digest);
    }

    public function put(string $digest, string $bytes): void
    {
        $this->inner->put($digest, $bytes);
    }

    public function compareAndSwap(LedgerCommit $expected, LedgerCommit $replacement, ?Closure $beforeCommit = null): bool
    {
        if ($this->mode === 'after') {
            if (!$this->inner->compareAndSwap($expected, $replacement, $beforeCommit)) {
                throw new RuntimeException('Expected isolated CAS to succeed');
            }
            self::pause($replacement);

            return true;
        }
        self::pause($replacement);

        return $this->inner->compareAndSwap($expected, $replacement, $beforeCommit);
    }

    private static function pause(LedgerCommit $candidate): void
    {
        echo json_encode($candidate->fields(), JSON_THROW_ON_ERROR) . "\n";
        fgets(STDIN);
    }
};

$ledger = new DeletionLedger($storage, 'fixture', 'withdrawals', 1, [1 => str_repeat('a', 32)]);
$record = new DeletionRecord($argv[4], $argv[5], 'PREPARED', null, 1000);
echo $ledger->publish($ledger->latest(), $record) ? "committed\n" : "conflict\n";
