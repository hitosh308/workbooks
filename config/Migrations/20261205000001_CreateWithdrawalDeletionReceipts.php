<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreateWithdrawalDeletionReceipts extends BaseMigration
{
    /** Apply the approved InnoDB definition in a single atomic MySQL DDL statement. */
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS withdrawal_deletion_receipts (
                operation_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                incarnation_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                verified_at DATETIME(6) NOT NULL,
                verification_version SMALLINT UNSIGNED NOT NULL,
                verification_mac BINARY(32) NOT NULL,
                PRIMARY KEY (operation_uuid),
                CONSTRAINT uq_withdrawal_deletion_receipts_incarnation UNIQUE (incarnation_uuid),
                CONSTRAINT chk_wdr_operation_uuid CHECK (
                    REGEXP_LIKE(operation_uuid, '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$', 'c')
                ),
                CONSTRAINT chk_wdr_incarnation_uuid CHECK (
                    REGEXP_LIKE(incarnation_uuid, '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$', 'c')
                ),
                CONSTRAINT chk_wdr_verification_version CHECK (verification_version = 1),
                CONSTRAINT chk_wdr_verified_at CHECK (verified_at >= '1000-01-01 00:00:00.000000')
            ) ENGINE=InnoDB DEFAULT CHARACTER SET ascii COLLATE ascii_bin
            SQL);
        $this->verifyDefinition();
    }

    /** Accept a forward retry only if the already-created object has the approved shape. */
    private function verifyDefinition(): void
    {
        $columns = array_map('array_values', $this->fetchAll(<<<'SQL'
            SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME, EXTRA
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'withdrawal_deletion_receipts' ORDER BY ORDINAL_POSITION
            SQL));
        $keys = array_map('array_values', $this->fetchAll(<<<'SQL'
            SELECT INDEX_NAME, COLUMN_NAME, NON_UNIQUE FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'withdrawal_deletion_receipts'
            ORDER BY INDEX_NAME, SEQ_IN_INDEX
            SQL));
        $checks = array_map('array_values', $this->fetchAll(<<<'SQL'
            SELECT t.CONSTRAINT_NAME, c.CHECK_CLAUSE, t.ENFORCED
            FROM information_schema.TABLE_CONSTRAINTS t JOIN information_schema.CHECK_CONSTRAINTS c
                USING (CONSTRAINT_SCHEMA, CONSTRAINT_NAME)
            WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME = 'withdrawal_deletion_receipts'
            ORDER BY t.CONSTRAINT_NAME
            SQL));
        $table = $this->fetchAll(<<<'SQL'
            SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'withdrawal_deletion_receipts'
            SQL);
        $foreign = $this->fetchAll(<<<'SQL'
            SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'withdrawal_deletion_receipts'
            SQL);
        if (
            $columns !== [
            ['operation_uuid', 'char(36)', 'NO', null, 'ascii_bin', ''],
            ['incarnation_uuid', 'char(36)', 'NO', null, 'ascii_bin', ''],
            ['verified_at', 'datetime(6)', 'NO', null, null, ''],
            ['verification_version', 'smallint unsigned', 'NO', null, null, ''],
            ['verification_mac', 'binary(32)', 'NO', null, null, ''],
            ] || array_map(static fn(array $key): array => [$key[0], $key[1], (int)$key[2]], $keys) !== [
            ['PRIMARY', 'operation_uuid', 0],
            ['uq_withdrawal_deletion_receipts_incarnation', 'incarnation_uuid', 0],
            ] || array_map('array_values', $table) !== [['InnoDB', 'ascii_bin']] || $foreign !== []
            || array_column($checks, 0) !== [
                'chk_wdr_incarnation_uuid', 'chk_wdr_operation_uuid', 'chk_wdr_verification_version',
                'chk_wdr_verified_at',
            ] || array_column($checks, 2) !== array_fill(0, 4, 'YES')
        ) {
            throw new RuntimeException('Existing withdrawal receipt definition requires review');
        }

        $uuid = "'^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$','c'";
        $expected = [
            "regexp_like(incarnation_uuid,$uuid)", "regexp_like(operation_uuid,$uuid)",
            'verification_version=1', "verified_at>='1000-01-0100:00:00.000000'",
        ];
        foreach ($checks as $index => $check) {
            $clause = str_replace("\\'", "'", (string)$check[1]);
            $expression = str_replace(['`', ' ', '_ascii', '_utf8mb4'], '', $clause);
            if ($expression !== $expected[$index] && $expression !== '(' . $expected[$index] . ')') {
                throw new RuntimeException('Existing withdrawal receipt CHECK requires review');
            }
        }
    }

    /** Recovery evidence is not removed through migration rollback. */
    public function down(): void
    {
        throw new RuntimeException('Withdrawal evidence requires forward recovery');
    }
}
