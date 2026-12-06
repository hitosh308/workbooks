<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreateImportBatches extends BaseMigration
{
    /** Preserve a unique package identity across validation, commit and retries. */
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE import_batches (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                package_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
                schema_version VARCHAR(64) NOT NULL,
                package_hash BINARY(32) NOT NULL,
                admin_id BIGINT UNSIGNED NOT NULL,
                status VARCHAR(32) NOT NULL,
                imported_counts JSON NULL,
                validation_result JSON NULL,
                completed_at DATETIME(6) NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                INDEX (admin_id, id),
                FOREIGN KEY (admin_id) REFERENCES admins (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
    }

    /** Retain completed and pending operations during recovery. */
    public function down(): void
    {
        if ($this->fetchRow('SELECT 1 FROM import_batches LIMIT 1')) {
            throw new RuntimeException('Import history requires forward recovery.');
        }
        $this->table('import_batches')->drop()->save();
    }
}
