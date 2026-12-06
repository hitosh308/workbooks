<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreateContentReferences extends BaseMigration
{
    /** Create TB08 and TB16 with a same-exam domain reference. */
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS exam_domain_knowledge_items (
                exam_domain_id BIGINT UNSIGNED NOT NULL,
                knowledge_item_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (exam_domain_id, knowledge_item_id),
                FOREIGN KEY (exam_domain_id) REFERENCES exam_domains (id),
                FOREIGN KEY (knowledge_item_id) REFERENCES knowledge_items (id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS exam_version_sources (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                exam_version_id BIGINT UNSIGNED NOT NULL,
                exam_domain_id BIGINT UNSIGNED NULL,
                source_id BIGINT UNSIGNED NOT NULL,
                reference_location VARCHAR(255) NOT NULL,
                purpose VARCHAR(32) COLLATE utf8mb4_0900_bin NOT NULL,
                verification_notes TEXT NULL,
                verified_at DATETIME(6) NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                INDEX (exam_version_id, exam_domain_id),
                INDEX (source_id),
                FOREIGN KEY (exam_version_id) REFERENCES exam_versions (id),
                FOREIGN KEY (exam_version_id, exam_domain_id) REFERENCES exam_domains (exam_version_id, id),
                FOREIGN KEY (source_id) REFERENCES sources (id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
    }

    /** Refuse to discard authored references. */
    public function down(): void
    {
        foreach (['exam_version_sources', 'exam_domain_knowledge_items'] as $table) {
            if ($this->fetchRow("SELECT 1 FROM $table LIMIT 1")) {
                throw new RuntimeException('Content references require forward recovery.');
            }
        }
        $this->table('exam_version_sources')->drop()->save();
        $this->table('exam_domain_knowledge_items')->drop()->save();
    }
}
