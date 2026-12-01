<?php
declare(strict_types=1);

namespace App\Poc04;

use Closure;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

final class Store
{
    /**
     * Configure the dedicated MySQL session before running PoC operations.
     */
    public function __construct(private PDO $db, private ?Closure $onRetry = null)
    {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            throw new LogicException('POC-04 requires MySQL');
        }
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $db->exec("SET SESSION time_zone = '+00:00'");
        $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $db->exec('SET SESSION innodb_lock_wait_timeout = 2');
    }

    /**
     * Roll back the entire unit of work before retrying InnoDB wait errors.
     */
    public function transaction(Closure $work): mixed
    {
        for ($attempt = 1;; $attempt++) {
            $this->db->beginTransaction();
            try {
                $result = $work();
                $this->db->commit();

                return $result;
            } catch (Throwable $failure) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                $errno = $failure instanceof PDOException ? ($failure->errorInfo[1] ?? null) : null;
                if ($attempt >= 3 || !in_array($errno, [1205, 1213], true)) {
                    throw $failure;
                }
                if ($this->onRetry !== null) {
                    ($this->onRetry)($errno, $attempt);
                }
                usleep(20_000 * $attempt);
            }
        }
    }

    /**
     * Run a native prepared statement.
     *
     * @param list<int|string|null> $params
     */
    public function query(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    /**
     * Read the first row or return null.
     *
     * @param list<int|string|null> $params
     * @return array<string, mixed>|null
     */
    public function row(string $sql, array $params = []): ?array
    {
        return $this->query($sql, $params)->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Read the result set as associative rows.
     *
     * @param list<int|string|null> $params
     * @return list<array<string, mixed>>
     */
    public function rows(string $sql, array $params = []): array
    {
        return array_values($this->query($sql, $params)->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Read the auto-increment value on this connection.
     */
    public function insertedId(): int
    {
        return (int)$this->db->lastInsertId();
    }
}
