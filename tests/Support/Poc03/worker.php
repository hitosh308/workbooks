<?php
declare(strict_types=1);

use App\Poc03\Learning;
use App\Poc03\Rejected;
use App\Poc03\Sandbox;
use App\Poc03\Transfer;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[$member, $guest, $snapshot, $pauseAt] = Learning::decode(fgets(STDIN));
$transfer = new Transfer(Sandbox::mysql(), static fn(): int => 100, static function (string $point) use ($pauseAt): void {
    if ($point === $pauseAt) {
        fwrite(STDOUT, "paused\n");
        if (fgets(STDIN) !== "continue\n") {
            exit(2);
        }
    }
});
fwrite(STDOUT, "ready\n");
try {
    $result = $transfer->migrate($member, $guest, $snapshot['id'], $snapshot['digest'], true);
    fwrite(STDOUT, Learning::encode($result) . "\n");
} catch (Rejected $rejected) {
    fwrite(STDOUT, $rejected->getMessage() . "\n");
}
