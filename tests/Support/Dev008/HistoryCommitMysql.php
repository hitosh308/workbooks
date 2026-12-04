<?php
declare(strict_types=1);

namespace App\Test\Support\Dev008;

use Cake\Database\Driver\Mysql;
use RuntimeException;

final class HistoryCommitMysql extends Mysql
{
    /** Simulate a lost commit acknowledgement or pause a writer before its actual commit. */
    public function commitTransaction(): bool
    {
        $config = $this->config();
        if (
            getenv('APP_ENV') !== 'dev004-isolated' || $config['database'] !== 'dev004_sandbox'
            || $config['unix_socket'] !== getenv('DEV004_MYSQL_SOCKET')
        ) {
            throw new RuntimeException('History commit fixtures require the isolated MySQL socket.');
        }
        $fault = $_SERVER['HTTP_X_HISTORY_TEST_FAULT'] ?? '';
        if ($fault === 'hold-commit') {
            $base = dirname($config['unix_socket'], 2);
            touch($base . '/history-commit-ready');
            for ($attempt = 0; $attempt < 500; $attempt++) {
                clearstatcache(true, $base . '/history-commit-release');
                if (is_file($base . '/history-commit-release')) {
                    return parent::commitTransaction();
                }
                usleep(20000);
            }
            throw new RuntimeException('The history commit fixture was not released.');
        }
        $committed = parent::commitTransaction();
        if ($fault === 'exit-after-commit' && $committed && getenv('GAP001_EXIT_WORKER_FIXTURE') === '1') {
            posix_kill(posix_getpid(), SIGKILL);
            throw new RuntimeException('Failed to stop the isolated migration worker.');
        }
        if ($fault === 'lost-commit' && $committed) {
            $this->disconnect();
            throw new RuntimeException('The history commit acknowledgement was lost.');
        }

        return $committed;
    }
}
