<?php
declare(strict_types=1);

namespace App\Test\Support\Dev008;

use Cake\Database\Driver\Mysql;
use RuntimeException;

final class CommitFailureMysql extends Mysql
{
    /** Disconnect the isolated MySQL connection after the writes, immediately before PDO commits. */
    public function commitTransaction(): bool
    {
        $config = $this->config();
        if (
            getenv('APP_ENV') !== 'dev004-isolated' || $config['database'] !== 'dev004_sandbox'
            || $config['unix_socket'] !== getenv('DEV004_MYSQL_SOCKET')
        ) {
            throw new RuntimeException('The commit test requires the isolated MySQL socket.');
        }
        $thread = (int)$this->execute('SELECT CONNECTION_ID()')->fetchColumn(0);
        $other = new Mysql($config);
        $other->exec('KILL CONNECTION ' . $thread);
        $other->disconnect();
        file_put_contents(dirname($config['unix_socket'], 2) . '/rev02-commit-disconnected', '1');

        return parent::commitTransaction();
    }
}
