<?php
declare(strict_types=1);

namespace App\Test\Support\Deletion;

use Cake\Database\Driver\Mysql;
use Cake\Database\StatementInterface;
use RuntimeException;

final class DeletionMysqlFault extends Mysql
{
    private bool $deleting = false;

    /** Stop the actual isolated MySQL connection after an early child delete. */
    public function execute(string $sql, array $params = [], array $types = []): StatementInterface
    {
        $statement = parent::execute($sql, $params, $types);
        $fault = $_SERVER['HTTP_X_WITHDRAWAL_TEST_FAULT'] ?? getenv('GAP011_DELETE_FAULT');
        if (
            PHP_SAPI === 'cli' && $fault === 'pause-maintenance'
            && (str_starts_with($sql, 'DELETE FROM operation_receipts WHERE id =')
                || str_starts_with($sql, 'DELETE FROM history_migrations WHERE id ='))
        ) {
            echo "ready\n";
            fgets(STDIN);
        }
        if (
            PHP_SAPI === 'cli' && $fault === 'observe-maintenance'
            && str_starts_with($sql, 'SELECT r.id, r.member_id, m.incarnation_uuid')
        ) {
            echo "entered\n";
        }
        if (!str_starts_with($sql, 'DELETE FROM answers')) {
            return $statement;
        }
        $this->deleting = true;
        if (PHP_SAPI === 'cli' && $fault === 'pause-delete') {
            echo "ready\n";
            fgets(STDIN);
        }
        if ($fault === 'disconnect') {
            $config = $this->config();
            if (
                getenv('APP_ENV') !== 'dev004-isolated' || $config['database'] !== 'dev004_sandbox'
                || $config['unix_socket'] !== getenv('DEV004_MYSQL_SOCKET')
            ) {
                throw new RuntimeException('Deletion fault requires the isolated socket');
            }
            $id = (int)parent::execute('SELECT CONNECTION_ID()')->fetchColumn(0);
            $other = new Mysql($config);
            $other->exec('KILL CONNECTION ' . $id);
            $other->disconnect();
        }

        return $statement;
    }

    /** Lose the response after MySQL has acknowledged the isolated commit. */
    public function commitTransaction(): bool
    {
        $committed = parent::commitTransaction();
        $fault = $_SERVER['HTTP_X_WITHDRAWAL_TEST_FAULT'] ?? getenv('GAP011_DELETE_FAULT');
        $deleting = $this->deleting;
        $this->deleting = false;
        if (PHP_SAPI === 'cli' && $committed && $deleting && $fault === 'pause-commit') {
            echo "ready\n";
            fgets(STDIN);
        }
        if ($committed && $deleting && $fault === 'lost-commit') {
            $this->disconnect();
            throw new RuntimeException('Injected lost deletion commit response');
        }

        return $committed;
    }
}
