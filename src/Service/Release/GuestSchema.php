<?php
declare(strict_types=1);

namespace App\Service\Release;

use Cake\Database\Driver\Mysql;
use RuntimeException;

final class GuestSchema
{
    private const SEED_LEDGER = '28d0244be14eca452e59bd38cf4a6147a1f2fb39139cd0bf34d439f47ce91b9e';

    // Captured from fresh, migrated MySQL 8.0.46 and 8.4.13 databases.
    private const INVENTORIES = [
        '8.0.46' => [16 => 'd2be97ea74f0c9efbccda7cb4e84cbc86d78e079ab5b3de6bec94193de0c0afd',
            17 => 'ed12a9d34cd85f69cc38053de132d1b9ff4e65b5d311a7717068c3915a271808',
            18 => '3d3818f78dd1b2dec3046ffae22c124c1bd3389625a75a8f2d18939b5f3de807',
            19 => '0656b85507eec37ed518d7777aeda7740bb3c371bbf97bd7d54c8f1654285809',
            20 => '163a29086381a47cd84fb0cd57fa72f854dad793528cca9c18b77c4a3dd94955',
            21 => '48ae09472f5832be085d0894889da2fcba798f280d3d36336ae8857da79aa8ef',
            22 => 'b58c3246f11d70a7d207632bb3565b6dca26eed2956d5e2cfb26eb7722454fa9',
            23 => 'db22bce07414c073e6d4db4ed791c2b04d02c5fb861583be666ef9092f436c16',
            24 => 'df9514b43a6d609036b05e34875af72bf78c78985c15341f157ce9c3c0aae754',
            25 => '2735b0deebc93b67e436b8b222d8aa99fbfbd39b409ca4d4af0386b3bda8b26c'],
        '8.4.13' => [16 => 'd2be97ea74f0c9efbccda7cb4e84cbc86d78e079ab5b3de6bec94193de0c0afd',
            17 => 'ed12a9d34cd85f69cc38053de132d1b9ff4e65b5d311a7717068c3915a271808',
            18 => '3d3818f78dd1b2dec3046ffae22c124c1bd3389625a75a8f2d18939b5f3de807',
            19 => '0656b85507eec37ed518d7777aeda7740bb3c371bbf97bd7d54c8f1654285809',
            20 => '163a29086381a47cd84fb0cd57fa72f854dad793528cca9c18b77c4a3dd94955',
            21 => '48ae09472f5832be085d0894889da2fcba798f280d3d36336ae8857da79aa8ef',
            22 => 'b58c3246f11d70a7d207632bb3565b6dca26eed2956d5e2cfb26eb7722454fa9',
            23 => 'db22bce07414c073e6d4db4ed791c2b04d02c5fb861583be666ef9092f436c16',
            24 => 'df9514b43a6d609036b05e34875af72bf78c78985c15341f157ce9c3c0aae754',
            25 => '2735b0deebc93b67e436b8b222d8aa99fbfbd39b409ca4d4af0386b3bda8b26c'],
    ];

    /** Resolve the supported server release from its vendor version string. */
    public static function mysqlVersion(Mysql $driver): string
    {
        $version = (string)$driver->execute('SELECT VERSION()')->fetchColumn(0);
        if (!preg_match('/\A(8\.0\.46|8\.4\.13)(?:[-+][A-Za-z0-9.+-]+)?\z/', $version, $match)) {
            throw new RuntimeException('Guest MySQL version is unapproved.');
        }

        return $match[1];
    }

    /** Compare metadata including column defaults, indexes, checks and FK actions.
     *
     * @return list<string>
     */
    public static function verify(
        Mysql $driver,
        string $version,
        bool $baseline = false,
        ?int $expectedGeneration = null,
        bool $allowSeedLedger = false,
    ): array {
        $history = GuestDataInventory::history($driver, $baseline, $expectedGeneration);
        $actual = self::inventory($driver, count($history), $allowSeedLedger);
        if ($actual !== (self::INVENTORIES[$version][count($history)] ?? null)) {
            throw new RuntimeException('Guest schema is unapproved.');
        }

        return $history;
    }

    /** Capture a candidate inventory using a clean isolated migration run. */
    public static function inventory(Mysql $driver, int $generation, bool $allowSeedLedger = false): string
    {
        $tables = $driver->execute('SELECT /*+ MAX_EXECUTION_TIME(2000) */
            TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_COLLATION
            FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY BINARY TABLE_NAME')->fetchAll('num');
        $seedLedger = $allowSeedLedger && in_array('cake_seeds', array_column($tables, 0), true);
        if ($seedLedger) {
            $ddl = $driver->execute('SHOW CREATE TABLE cake_seeds')->fetch('num');
            $normalized = preg_replace('/ AUTO_INCREMENT=[0-9]+(?= DEFAULT CHARSET=)/', '', $ddl[1] ?? '');
            if (hash('sha256', $normalized ?? '') !== self::SEED_LEDGER) {
                throw new RuntimeException('Migration seed ledger is unapproved.');
            }
            $tables = self::withoutSeedLedger($tables);
        }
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
        if ($seedLedger) {
            $columns = self::withoutSeedLedger($columns);
        }
        $expectedColumns = [
            16 => 411, 17 => 412, 18 => 432, 19 => 523, 20 => 523,
            21 => 524, 22 => 562, 23 => 571, 24 => 588, 25 => 591,
        ];
        if (!isset($expectedColumns[$generation]) || count($columns) !== $expectedColumns[$generation] + 7) {
            throw new RuntimeException('Guest column inventory mismatch.');
        }
        $indexes = $driver->execute('SELECT /*+ MAX_EXECUTION_TIME(2000) */
            TABLE_NAME, INDEX_NAME, NON_UNIQUE,
            INDEX_TYPE, COLLATION, COLUMN_NAME, SUB_PART, IS_VISIBLE, EXPRESSION FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE()
            ORDER BY BINARY TABLE_NAME, BINARY INDEX_NAME, SEQ_IN_INDEX')->fetchAll('num');
        if ($seedLedger) {
            $indexes = self::withoutSeedLedger($indexes);
        }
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

    /**
     * Keep the verified framework bookkeeping out of the business metadata digest.
     *
     * @param array<array<mixed>> $rows Rows headed by table name.
     * @return list<array>
     */
    private static function withoutSeedLedger(array $rows): array
    {
        return array_values(array_filter($rows, static fn(array $row): bool => $row[0] !== 'cake_seeds'));
    }
}
