<?php
declare(strict_types=1);

namespace App\Test\Support\Dev008;

use Cake\Database\Driver\Mysql;
use RuntimeException;

final class WithdrawalLogoutMysql extends Mysql
{
    /** Pause logout immediately before committing its real Session revocation. */
    public function commitTransaction(): bool
    {
        $config = $this->config();
        if (
            getenv('APP_ENV') !== 'dev004-isolated' || $config['database'] !== 'dev004_sandbox'
            || $config['unix_socket'] !== getenv('DEV004_MYSQL_SOCKET')
        ) {
            throw new RuntimeException('The logout test requires the isolated MySQL socket.');
        }
        withdrawalCrashPoint('R');

        return parent::commitTransaction();
    }
}
