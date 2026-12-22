<?php
declare(strict_types=1);

namespace App\Service\Release;

use Cake\Database\Driver\Mysql;
use Generator;
use RuntimeException;

final class GuestRestoreSql
{
    private const DDL = [16 => 'c5a49d67a3694ae8e2c289e24f55cc96a1f2c26bae9fcea4fc5f974700dedf1d',
        17 => 'e04ca3b09eb608c106da75028b33c24a27e5510c5f7de9f8cfc22349be0fe261',
        18 => 'e5d6bc7b1881ff80b5ba7bd7a9ec18acbb5e24f947602077c84f8941ba4f124a',
        19 => '4ee9ad20fe9084beac8a3eef28a6d3c1c42bdca729f27d6cfdea09b05df2e61e',
        20 => '2a0a53ec0b467c8a31fab70fb8f1aa48ea43384508a830d06362ec66683b7458',
        21 => 'a6156e914354cf018446e80e321b9bf59e9b96054f4a21c7a5e2bbe6ddd80f3e',
        22 => 'c6efa96829e46959c48729dad60df68769ce9ecf35469e320e1306453f6a2978',
        23 => 'ad0187e87e6fbcc95f0dfe500aea4e65ff68983f73922ad5dbaecdbf71902bb5',
        24 => '67c18254e2ffa92c0315adc4d26cfbf8c28eb080d28f4164708f3f6062d6e928',
        25 => 'f5ef2b6b0983decd2d9d393ffe9de052b878b04c0caa3a94bee413514f1ea3bc'];

    // mysqldump emits an explicit list of writable columns for tables with generated columns.
    private const INSERT_COLUMNS = [
        'aut_registration_results' => ' (`id`, `package_id`, `request_id`, `zip_sha256`, `status`, `actor`, '
            . '`processed_at`, `duration_ms`, `result`, `reviews`, `evidence`)',
        'exam_questions' => ' (`id`, `exam_version_id`, `question_id`, `question_version_id`, `status`, `sort_order`, '
            . '`suitability_verified_at`, `created`, `modified`)',
    ];

    /** Validate the complete mysqldump before issuing any statement to the empty restore database. */
    public static function inspect(string $file, int $generation): void
    {
        $ddl = self::fingerprint($file, $generation);
        if ($ddl !== (self::DDL[$generation] ?? null)) {
            throw new RuntimeException('Production restore SQL DDL is unapproved.');
        }
    }

    /** Hash the exact CREATE statements with only AUTO_INCREMENT counters normalized. */
    public static function fingerprint(string $file, int $generation = GuestDataInventory::LATEST_GENERATION): string
    {
        $tables = [];
        foreach (self::statements($file, $generation) as [$table, $sql, $create]) {
            if ($create) {
                if (isset($tables[$table])) {
                    throw new RuntimeException('Duplicate production restore table.');
                }
                $tables[$table] = preg_replace('/ AUTO_INCREMENT=[0-9]+(?= DEFAULT CHARSET=)/', '', $sql);
            }
        }
        ksort($tables, SORT_STRING);

        return hash('sha256', json_encode($tables, JSON_THROW_ON_ERROR));
    }

    /** Import through the validated dedicated connection, never through the live mysql client. */
    public static function import(Mysql $db, string $file, int $generation): void
    {
        self::inspect($file, $generation);
        if (
            (int)$db->execute('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')
            ->fetchColumn(0) !== 0 || (int)$db->execute('SELECT (
                (SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()) +
                (SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE()))')->fetchColumn(0) !== 0
        ) {
            throw new RuntimeException('Production restore database is not empty.');
        }
        $db->execute("SET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO,STRICT_ALL_TABLES'");
        $db->execute('SET NAMES utf8mb4');
        $db->execute('SET SESSION foreign_key_checks=0');
        try {
            foreach (self::statements($file, $generation) as [, $sql]) {
                $db->execute($sql);
            }
        } finally {
            $db->execute('SET SESSION foreign_key_checks=1');
        }
        self::verifyForeignKeys($db);
    }

    /** Re-enabling foreign keys in MySQL does not check previously inserted rows. */
    private static function verifyForeignKeys(Mysql $db): void
    {
        $keys = $db->execute('SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME,
            REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_SCHEMA=DATABASE()
            ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION')->fetchAll('num');
        $groups = [];
        foreach ($keys as [$table, $key, $column, $target, $reference]) {
            foreach ([$table, $key, $column, $target, $reference] as $name) {
                if (!preg_match('/\A[A-Za-z0-9_]+\z/', $name)) {
                    throw new RuntimeException('Production restore foreign key is unknown.');
                }
            }
            $groups[$table][$key][$target][$column] = $reference;
        }
        foreach ($groups as $table => $constraints) {
            foreach ($constraints as $targets) {
                foreach ($targets as $target => $columns) {
                    $conditions = $matches = [];
                    foreach ($columns as $column => $reference) {
                        $conditions[] = "c.`$column` IS NOT NULL";
                        $matches[] = "p.`$reference`=c.`$column`";
                    }
                    $sql = 'SELECT /*+ MAX_EXECUTION_TIME(10000) */ 1 FROM `' . $table . '` c WHERE '
                        . implode(' AND ', $conditions) . ' AND NOT EXISTS (SELECT 1 FROM `' . $target
                        . '` p WHERE ' . implode(' AND ', $matches) . ') LIMIT 1';
                    if ($db->execute($sql)->fetchColumn(0) !== false) {
                        throw new RuntimeException('Production restore foreign key mismatch.');
                    }
                }
            }
        }
    }

    /** Accept only this launcher's compact MySQL dump format. Never execute its SET comments. */
    private static function statements(string $file, int $generation): Generator
    {
        $allowed = GuestDataInventory::tables($generation);
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Production restore SQL is unavailable.');
        }
        $disallowRows = GuestDataInventory::emptyTables();
        $disallowRows[] = 'admin_sessions';
        try {
            while (($raw = fgets($handle, 67108865)) !== false) {
                $line = rtrim($raw, "\r\n");
                $comment = '~\A/\*!(?:40101 SET @saved_cs_client\s+= @@character_set_client'
                    . '|50503 SET character_set_client = utf8mb4'
                    . '|40101 SET character_set_client = @saved_cs_client) \*/;\z~';
                if ($line === '' || preg_match($comment, $line)) {
                    continue;
                }
                if (
                    preg_match('/\ACREATE TABLE `([a-z_]+)` \(\z/', $line, $match)
                    && in_array($match[1], $allowed, true)
                ) {
                    $sql = $line . "\n";
                    do {
                        $raw = fgets($handle, 65536);
                        if (
                            $raw === false || strlen($sql) > 65536
                            || !preg_match('/\A(?:  |\) ENGINE=InnoDB )/', $raw)
                        ) {
                            throw new RuntimeException('Production restore SQL schema statement is invalid.');
                        }
                        $sql .= $raw;
                    } while (!str_starts_with($raw, ')'));
                    yield [$match[1], $sql, true];

                    continue;
                }
                if (
                    !preg_match('/\AINSERT INTO `([a-z_]+)`/', $line, $match)
                    || !in_array($match[1], $allowed, true) || in_array($match[1], $disallowRows, true)
                    || !self::insertValues($line, $match[0], $match[1])
                ) {
                    throw new RuntimeException('Production restore SQL contains an unapproved statement.');
                }
                yield [$match[1], $line, false];
            }
            if (!feof($handle)) {
                throw new RuntimeException('Production restore SQL could not be read.');
            }
        } finally {
            fclose($handle);
        }
    }

    /** Accept the exact writable-column lists emitted by the approved client. */
    private static function insertValues(string $line, string $target, string $table): bool
    {
        $prefix = $target . ' VALUES (';
        if (!str_starts_with($line, $prefix) && isset(self::INSERT_COLUMNS[$table])) {
            $prefix = $target . self::INSERT_COLUMNS[$table] . ' VALUES (';
        }

        return str_starts_with($line, $prefix) && self::literalValues($line, strlen($prefix));
    }

    /** Recognize a single tuple of scalar MySQL literals without accepting expressions or comments. */
    private static function literalValues(string $line, int $offset): bool
    {
        $size = strlen($line);
        $scalar = '/\G(?:NULL|0x[0-9A-Fa-f]*|[+-]?[0-9]+(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?)/';
        do {
            if ($offset >= $size) {
                return false;
            }
            if ($line[$offset] === "'") {
                // Handle long escaped text/JSON without backtracking or nested PCRE recursion.
                $offset++;
                for (;;) {
                    $offset += strcspn($line, "'\\", $offset);
                    if ($offset >= $size) {
                        return false;
                    }
                    if ($line[$offset++] === "'") {
                        break;
                    }
                    $offset++;
                    if ($offset >= $size) {
                        return false;
                    }
                }
            } elseif (preg_match($scalar, $line, $match, 0, $offset)) {
                $offset += strlen($match[0]);
            } else {
                return false;
            }
        } while ($offset < $size && $line[$offset] === ',' && ++$offset);

        return substr($line, $offset) === ');';
    }
}
