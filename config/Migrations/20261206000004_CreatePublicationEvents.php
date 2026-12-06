<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreatePublicationEvents extends BaseMigration
{
    /** Refuse ambiguous legacy references before any MySQL DDL commits. */
    public function up(): void
    {
        $references = [
            ['quality_reviews', 'import_batch_id', 'import_batches', 'fk_review_batch'],
            ['quality_review_items', 'resolved_by', 'admins', 'fk_resolution_admin'],
        ];
        foreach ($references as [$table, $column, $parent]) {
            if (
                $this->fetchRow("SELECT 1 FROM $table t LEFT JOIN $parent p ON p.id=t.$column
                WHERE t.$column IS NOT NULL AND p.id IS NULL LIMIT 1")
            ) {
                throw new RuntimeException("Review orphaned $table.$column references before migrating.");
            }
        }
        foreach ($references as [$table, $column, $parent, $key]) {
            if (!$this->table($table)->hasForeignKey($column, $key)) {
                $this->execute("ALTER TABLE $table ADD CONSTRAINT $key FOREIGN KEY ($column) REFERENCES $parent(id)");
            }
        }
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS publication_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                target_type VARCHAR(32) NOT NULL,
                target_id BIGINT UNSIGNED NOT NULL,
                action VARCHAR(32) NOT NULL,
                previous_status VARCHAR(32) NULL,
                new_status VARCHAR(32) NOT NULL,
                admin_id BIGINT UNSIGNED NOT NULL,
                approval_group_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
                content_hash BINARY(32) NULL,
                reason TEXT NULL,
                created DATETIME(6) NOT NULL,
                INDEX (target_type,target_id,created),
                INDEX (approval_group_uuid),
                FOREIGN KEY (admin_id) REFERENCES admins(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
    }

    /** Preserve publication history. */
    public function down(): void
    {
        if ($this->fetchRow('SELECT 1 FROM publication_events LIMIT 1')) {
            throw new RuntimeException('Publication history requires forward recovery.');
        }
        $this->table('publication_events')->drop()->save();
        $this->execute('ALTER TABLE quality_review_items DROP FOREIGN KEY fk_resolution_admin');
        $this->execute('ALTER TABLE quality_reviews DROP FOREIGN KEY fk_review_batch');
    }
}
