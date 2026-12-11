<?php
declare(strict_types=1);

namespace App\Service\Release;

use Cake\Database\Driver\Mysql;
use RuntimeException;

final class GuestSchema
{
    // Captured from fresh, migrated MySQL 8.0.46 and 8.4.13 databases.
    private const INVENTORIES = [
        '8.0.46' => [16 => 'd2be97ea74f0c9efbccda7cb4e84cbc86d78e079ab5b3de6bec94193de0c0afd',
            17 => 'ed12a9d34cd85f69cc38053de132d1b9ff4e65b5d311a7717068c3915a271808',
            18 => '3d3818f78dd1b2dec3046ffae22c124c1bd3389625a75a8f2d18939b5f3de807'],
        '8.4.13' => [16 => 'd2be97ea74f0c9efbccda7cb4e84cbc86d78e079ab5b3de6bec94193de0c0afd',
            17 => 'ed12a9d34cd85f69cc38053de132d1b9ff4e65b5d311a7717068c3915a271808',
            18 => '3d3818f78dd1b2dec3046ffae22c124c1bd3389625a75a8f2d18939b5f3de807'],
    ];

    /** Compare metadata including column defaults, indexes, checks and FK actions.
     *
     * @return list<string>
     */
    public static function verify(Mysql $driver, string $version, bool $baseline = false): array
    {
        $history = GuestDataInventory::history($driver, $baseline);
        $actual = self::inventory($driver, count($history));
        if ($actual !== (self::INVENTORIES[$version][count($history)] ?? null)) {
            throw new RuntimeException('Guest schema is unapproved.');
        }

        return $history;
    }

    /** Capture a candidate inventory using a clean isolated migration run. */
    public static function inventory(Mysql $driver, int $generation): string
    {
        $tables = $driver->execute('SELECT /*+ MAX_EXECUTION_TIME(2000) */
            TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_COLLATION
            FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY BINARY TABLE_NAME')->fetchAll('num');
        $expected = GuestDataInventory::tables($generation);
        sort($expected, SORT_STRING);
        if (
            array_column($tables, 0) !== $expected || array_unique(array_column($tables, 1)) !== ['BASE TABLE']
            || array_unique(array_column($tables, 2)) !== ['InnoDB']
        ) {
            throw new RuntimeException('Guest table inventory mismatch.');
        }
        $columns = $driver->execute('SELECT /*+ MAX_EXECUTION_TIME(2000) */ TABLE_NAME, COLUMN_NAME, COLUMN_TYPE,
            COLUMN_DEFAULT, IS_NULLABLE, COLUMN_KEY, EXTRA, COLLATION_NAME, GENERATION_EXPRESSION
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            ORDER BY BINARY TABLE_NAME, ORDINAL_POSITION')->fetchAll('num');
        $expectedColumns = [16 => 411, 17 => 412, 18 => 432];
        if (!isset($expectedColumns[$generation]) || count($columns) !== $expectedColumns[$generation] + 7) {
            throw new RuntimeException('Guest column inventory mismatch.');
        }
        $indexes = $driver->execute('SELECT /*+ MAX_EXECUTION_TIME(2000) */
            TABLE_NAME, INDEX_NAME, NON_UNIQUE,
            INDEX_TYPE, COLLATION, COLUMN_NAME, SUB_PART, IS_VISIBLE, EXPRESSION FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE()
            ORDER BY BINARY TABLE_NAME, BINARY INDEX_NAME, SEQ_IN_INDEX')->fetchAll('num');
        $keys = $driver->execute('SELECT /*+ MAX_EXECUTION_TIME(2000) */
            k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME,
            k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, k.REFERENCED_TABLE_SCHEMA = DATABASE(),
            r.UPDATE_RULE, r.DELETE_RULE
            FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME
                AND r.TABLE_NAME=k.TABLE_NAME
            WHERE k.CONSTRAINT_SCHEMA=DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL
            ORDER BY BINARY k.TABLE_NAME, BINARY k.CONSTRAINT_NAME, k.ORDINAL_POSITION')->fetchAll('num');
        $checks = $driver->execute("SELECT /*+ MAX_EXECUTION_TIME(2000) */ t.TABLE_NAME, t.CONSTRAINT_NAME,
            t.ENFORCED, c.CHECK_CLAUSE FROM information_schema.TABLE_CONSTRAINTS t
            JOIN information_schema.CHECK_CONSTRAINTS c
              ON c.CONSTRAINT_SCHEMA=t.CONSTRAINT_SCHEMA AND c.CONSTRAINT_NAME=t.CONSTRAINT_NAME
            WHERE t.TABLE_SCHEMA=DATABASE() AND t.CONSTRAINT_TYPE='CHECK'
            ORDER BY BINARY t.TABLE_NAME, BINARY t.CONSTRAINT_NAME")->fetchAll('num');

        return hash('sha256', json_encode([$tables, $columns, $indexes, $keys, $checks], JSON_THROW_ON_ERROR));
    }
}
