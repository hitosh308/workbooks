<?php
declare(strict_types=1);

use App\Poc04\Learning;
use App\Poc04\Rejected;
use App\Poc04\Store;
use App\Test\Support\Poc04\Connection;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[$database, $method, $arguments, $pauseAt] = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$send = static function (array $message): void {
    fwrite(STDOUT, json_encode($message, JSON_THROW_ON_ERROR) . PHP_EOL);
    fflush(STDOUT);
};
$retries = [];
$store = new Store(Connection::open($database), static function (int $errno) use (&$retries): void {
    $retries[] = $errno;
});
$pause = static function (string $event) use ($send): void {
    $send(['event' => $event]);
    if (trim((string)fgets(STDIN)) !== 'continue') {
        throw new RuntimeException('Worker did not receive the continue signal.');
    }
};
$learning = new Learning($store, static function (string $event) use ($pauseAt, $pause): void {
    if ($event === $pauseAt) {
        $pause($event);
    }
});
$send(['connection' => $store->row('SELECT CONNECTION_ID() AS id')['id']]);
try {
    if ($method === 'deadlock') {
        $result = $store->transaction(static function () use ($store, $pause, &$retries): int {
            $store->query('UPDATE preferences SET question_count=question_count+1 WHERE member_id=2');
            if ($retries === []) {
                $pause('second_locked');
            }
            $store->query('SELECT member_id FROM preferences WHERE member_id=1 FOR UPDATE');

            return 1;
        });
    } elseif ($method === 'timeout') {
        $result = $store->transaction(static function () use ($store): int {
            $store->query('UPDATE preferences SET question_count=question_count+1 WHERE member_id=2');
            $store->query('SELECT member_id FROM preferences WHERE member_id=1 FOR UPDATE');

            return 1;
        });
    } elseif ($method === 'answer_without_response') {
        $learning->answer(...$arguments);
        exit(0);
    } else {
        $result = $learning->$method(...$arguments);
    }
    $send(['result' => $result, 'retries' => $retries]);
} catch (Rejected $failure) {
    $send(['rejected' => $failure->getMessage()]);
} catch (PDOException $failure) {
    $send(['errno' => $failure->errorInfo[1] ?? null, 'retries' => $retries, 'detail' => $failure->getMessage()]);
}
