<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreateMaterials extends BaseMigration
{
    /** Install the shared book catalog and its edition and seller associations. */
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS materials (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                material_type VARCHAR(32) NOT NULL,
                title VARCHAR(255) NOT NULL,
                publisher VARCHAR(255) NULL,
                edition VARCHAR(255) NULL,
                isbn VARCHAR(64) NULL,
                description TEXT NULL,
                image_asset_id BIGINT UNSIGNED NULL,
                status VARCHAR(32) NOT NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                UNIQUE (code),
                FOREIGN KEY (image_asset_id) REFERENCES media_assets(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS material_exam_versions (
                material_id BIGINT UNSIGNED NOT NULL,
                exam_version_id BIGINT UNSIGNED NOT NULL,
                learning_purpose VARCHAR(255) NULL,
                sort_order INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (material_id,exam_version_id),
                FOREIGN KEY (material_id) REFERENCES materials(id),
                FOREIGN KEY (exam_version_id) REFERENCES exam_versions(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS material_links (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                material_id BIGINT UNSIGNED NOT NULL,
                provider VARCHAR(32) NOT NULL,
                affiliate_url VARCHAR(2048) NOT NULL,
                sort_order INT UNSIGNED NOT NULL DEFAULT 0,
                checked_at DATETIME(6) NULL,
                status VARCHAR(32) NOT NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                INDEX (material_id,status,sort_order),
                FOREIGN KEY (material_id) REFERENCES materials(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
    }

    /** Refuse to discard catalog data on rollback. */
    public function down(): void
    {
        if ($this->fetchRow('SELECT 1 FROM materials LIMIT 1')) {
            throw new RuntimeException('Material catalog requires forward recovery.');
        }
        foreach (['material_links', 'material_exam_versions', 'materials'] as $table) {
            $this->table($table)->drop()->save();
        }
    }
}
