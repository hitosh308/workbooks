<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreateQuestionVersionMetadata extends BaseMigration
{
    /** Create the version-scoped content dependencies and the selected review reference. */
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS question_version_sources (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                question_version_id BIGINT UNSIGNED NOT NULL,
                source_id BIGINT UNSIGNED NOT NULL,
                reference_location VARCHAR(255) NOT NULL,
                purpose VARCHAR(32) COLLATE utf8mb4_0900_bin NOT NULL,
                verification_notes TEXT NULL,
                verified_at DATETIME(6) NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                INDEX (question_version_id),
                INDEX (source_id),
                FOREIGN KEY (question_version_id) REFERENCES question_versions (id),
                FOREIGN KEY (source_id) REFERENCES sources (id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS quality_reviews (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                question_version_id BIGINT UNSIGNED NOT NULL,
                review_type VARCHAR(32) COLLATE utf8mb4_0900_bin NOT NULL,
                model_name VARCHAR(255) NULL,
                rule_version VARCHAR(64) COLLATE utf8mb4_0900_bin NOT NULL,
                content_hash BINARY(32) NOT NULL,
                reviewed_at DATETIME(6) NOT NULL,
                result VARCHAR(32) COLLATE utf8mb4_0900_bin NOT NULL,
                import_batch_id BIGINT UNSIGNED NULL,
                created DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                INDEX (question_version_id, reviewed_at),
                FOREIGN KEY (question_version_id) REFERENCES question_versions (id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS quality_review_items (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                quality_review_id BIGINT UNSIGNED NOT NULL,
                check_code VARCHAR(64) COLLATE utf8mb4_0900_bin NOT NULL,
                result VARCHAR(32) COLLATE utf8mb4_0900_bin NOT NULL,
                findings TEXT NULL,
                evidence TEXT NULL,
                resolution TEXT NULL,
                resolved_by BIGINT UNSIGNED NULL,
                resolved_at DATETIME(6) NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE (quality_review_id, check_code),
                FOREIGN KEY (quality_review_id) REFERENCES quality_reviews (id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS media_assets (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                code VARCHAR(64) COLLATE utf8mb4_0900_bin NOT NULL,
                media_type VARCHAR(32) COLLATE utf8mb4_0900_bin NOT NULL,
                storage_path VARCHAR(2048) NULL,
                external_provider VARCHAR(32) NULL,
                external_media_id VARCHAR(255) NULL,
                content_hash BINARY(32) NULL,
                mime_type VARCHAR(32) NULL,
                file_size INT UNSIGNED NULL,
                alt_text VARCHAR(255) NULL,
                rights_notes TEXT NOT NULL,
                status VARCHAR(32) COLLATE utf8mb4_0900_bin NOT NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE (code),
                INDEX (content_hash)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS question_version_media (
                question_version_id BIGINT UNSIGNED NOT NULL,
                media_asset_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (question_version_id, media_asset_id),
                FOREIGN KEY (question_version_id) REFERENCES question_versions (id),
                FOREIGN KEY (media_asset_id) REFERENCES media_assets (id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        if (!$this->table('question_versions')->hasColumn('approved_quality_review_id')) {
            $this->execute(<<<'SQL'
                ALTER TABLE question_versions
                    ADD COLUMN approved_quality_review_id BIGINT UNSIGNED NULL,
                    ADD INDEX idx_qv_approved_quality_review (approved_quality_review_id),
                    ADD CONSTRAINT fk_qv_approved_quality_review
                        FOREIGN KEY (approved_quality_review_id) REFERENCES quality_reviews (id)
                        ON DELETE RESTRICT ON UPDATE RESTRICT
                SQL);
        }
    }

    /** Remove the dependencies in reverse order. */
    public function down(): void
    {
        $this->execute(<<<'SQL'
            ALTER TABLE question_versions
                DROP FOREIGN KEY fk_qv_approved_quality_review,
                DROP INDEX idx_qv_approved_quality_review,
                DROP COLUMN approved_quality_review_id
            SQL);
        foreach (
            ['question_version_media', 'media_assets', 'quality_review_items', 'quality_reviews',
            'question_version_sources'] as $name
        ) {
            $this->table($name)->drop()->save();
        }
    }
}
