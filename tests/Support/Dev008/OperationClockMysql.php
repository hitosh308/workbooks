<?php
declare(strict_types=1);

namespace App\Test\Support\Dev008;

use Cake\Database\Driver\Mysql;
use Cake\Database\StatementInterface;
use RuntimeException;

final class OperationClockMysql extends Mysql
{
    /** Advance the isolated database clock after writing the receipt but before the commit check. */
    public function execute(string $sql, array $params = [], array $types = []): StatementInterface
    {
        $statement = parent::execute($sql, $params, $types);
        if (str_contains($sql, 'INSERT INTO operation_receipts')) {
            $config = $this->config();
            $end = filter_var($_SERVER['HTTP_X_GAP007_TEST_END'] ?? null, FILTER_VALIDATE_INT);
            if (
                $end === false || getenv('APP_ENV') !== 'dev004-isolated' || $config['database'] !== 'dev004_sandbox'
                || $config['unix_socket'] !== getenv('DEV004_MYSQL_SOCKET')
            ) {
                throw new RuntimeException('Operation clock adjustment requires the isolated MySQL socket.');
            }
            $this->exec('SET timestamp = ' . $end);
        }

        return $statement;
    }
}
