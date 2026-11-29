<?php
declare(strict_types=1);

namespace App\Test\Support\Poc04;

use PDO;
use RuntimeException;

final class Connection
{
    public static function open(?string $database = null): PDO
    {
        $port = getenv('POC04_MYSQL_PORT');
        $password = getenv('POC04_MYSQL_PASSWORD');
        if ($port === false || !ctype_digit($port) || (int)$port < 1024 || (int)$port > 65535 || !$password) {
            throw new RuntimeException('Set the disposable MySQL container port and password.');
        }
        if ($database !== null && !preg_match('/\Apoc04_[0-9a-f]{16}\z/', $database)) {
            throw new RuntimeException('Unexpected database name.');
        }
        $db = new PDO(
            "mysql:host=127.0.0.1;port=$port;charset=utf8mb4",
            'root',
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3],
        );
        if ($database !== null) {
            $db->exec("USE `$database`");
        }

        return $db;
    }
}
