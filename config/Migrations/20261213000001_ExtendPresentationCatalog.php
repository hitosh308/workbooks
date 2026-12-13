<?php
declare(strict_types=1);

use App\Service\Release\GuestSchema;
use Cake\Database\Driver\Mysql;
use Migrations\BaseMigration;

final class ExtendPresentationCatalog extends BaseMigration
{
    /** Apply only to the recognized old generation. DDL interrupted partway requires forward recovery. */
    public function up(): void
    {
        $db = $this->getAdapter()->getConnection()->getWriteDriver();
        if (!$db instanceof Mysql) {
            throw new RuntimeException('Presentation catalog requires MySQL.');
        }
        GuestSchema::verify($db, GuestSchema::mysqlVersion($db), expectedGeneration: 18, allowSeedLedger: true);
        if (
            (int)$db->execute('SELECT @@foreign_key_checks')->fetchColumn(0) !== 1
            || $this->fetchRow("SELECT 1 FROM materials
                WHERE CAST(material_type AS BINARY) NOT IN ('REFERENCE','WORKBOOK','UDEMY','YOUTUBE') LIMIT 1")
        ) {
            throw new RuntimeException('Presentation catalog migration preflight failed.');
        }

        $this->execute(<<<'SQL'
            CREATE TABLE certification_profiles (
                certification_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                category VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                category_source_url VARCHAR(2048) NULL,
                category_checked_on DATE NULL,
                category_conditions VARCHAR(500) NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                CONSTRAINT fk_certification_profiles_cert FOREIGN KEY (certification_id) REFERENCES certifications(id),
                CONSTRAINT ck_certification_profiles_status CHECK (
                    CAST(status AS BINARY) IN ('PUBLISHED','SUSPENDED')
                ),
                CONSTRAINT ck_certification_profiles_category CHECK (
                    (category IS NULL AND category_source_url IS NULL AND category_checked_on IS NULL
                        AND category_conditions IS NULL)
                    OR (category IS NOT NULL AND CAST(category AS BINARY) IN ('NATIONAL','PUBLIC','PRIVATE','OTHER')
                        AND category_source_url IS NOT NULL AND TRIM(category_source_url) <> ''
                        AND category_checked_on IS NOT NULL)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE exam_version_profiles (
                exam_version_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                difficulty_level TINYINT UNSIGNED NULL,
                difficulty_basis VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                difficulty_source_url VARCHAR(2048) NULL,
                difficulty_checked_on DATE NULL,
                difficulty_conditions VARCHAR(500) NULL,
                study_hours_min SMALLINT UNSIGNED NULL,
                study_hours_max SMALLINT UNSIGNED NULL,
                study_basis VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                study_source_url VARCHAR(2048) NULL,
                study_checked_on DATE NULL,
                study_conditions VARCHAR(500) NULL,
                pass_rate_pct DECIMAL(5,2) NULL,
                pass_exam_year SMALLINT UNSIGNED NULL,
                pass_exam_session VARCHAR(120) NULL,
                pass_source_url VARCHAR(2048) NULL,
                pass_checked_on DATE NULL,
                pass_conditions VARCHAR(500) NULL,
                fee_jpy INT UNSIGNED NULL,
                fee_source_url VARCHAR(2048) NULL,
                fee_checked_on DATE NULL,
                fee_conditions VARCHAR(500) NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                CONSTRAINT fk_exam_version_profiles_version FOREIGN KEY (exam_version_id) REFERENCES exam_versions(id),
                CONSTRAINT ck_exam_version_profiles_status CHECK (
                    CAST(status AS BINARY) IN ('PUBLISHED','SUSPENDED')
                ),
                CONSTRAINT ck_exam_version_profiles_difficulty CHECK (
                    (difficulty_level IS NULL AND difficulty_basis IS NULL AND difficulty_source_url IS NULL
                        AND difficulty_checked_on IS NULL AND difficulty_conditions IS NULL)
                    OR (difficulty_level IS NOT NULL AND difficulty_level BETWEEN 1 AND 5
                        AND difficulty_checked_on IS NOT NULL AND difficulty_basis IS NOT NULL
                        AND ((CAST(difficulty_basis AS BINARY) = 'OFFICIAL' AND difficulty_source_url IS NOT NULL
                                AND TRIM(difficulty_source_url) <> '')
                            OR (CAST(difficulty_basis AS BINARY) = 'ESTIMATE' AND difficulty_conditions IS NOT NULL
                                AND TRIM(difficulty_conditions) <> '')))
                ),
                CONSTRAINT ck_exam_version_profiles_study CHECK (
                    (study_hours_min IS NULL AND study_hours_max IS NULL AND study_basis IS NULL
                        AND study_source_url IS NULL AND study_checked_on IS NULL AND study_conditions IS NULL)
                    OR (study_hours_min IS NOT NULL AND study_hours_max IS NOT NULL
                        AND study_hours_min >= 1 AND study_hours_min <= study_hours_max
                        AND study_checked_on IS NOT NULL AND study_basis IS NOT NULL
                        AND ((CAST(study_basis AS BINARY) = 'OFFICIAL' AND study_source_url IS NOT NULL
                                AND TRIM(study_source_url) <> '')
                            OR (CAST(study_basis AS BINARY) = 'ESTIMATE' AND study_conditions IS NOT NULL
                                AND TRIM(study_conditions) <> '')))
                ),
                CONSTRAINT ck_exam_version_profiles_pass CHECK (
                    (pass_rate_pct IS NULL AND pass_exam_year IS NULL AND pass_exam_session IS NULL
                        AND pass_source_url IS NULL AND pass_checked_on IS NULL AND pass_conditions IS NULL)
                    OR (pass_rate_pct IS NOT NULL AND pass_rate_pct BETWEEN 0 AND 100
                        AND pass_exam_year IS NOT NULL AND pass_exam_year BETWEEN 1 AND 9999
                        AND pass_source_url IS NOT NULL AND TRIM(pass_source_url) <> ''
                        AND pass_checked_on IS NOT NULL
                        AND ((pass_exam_session IS NOT NULL AND TRIM(pass_exam_session) <> '')
                            OR (pass_exam_session IS NULL AND pass_conditions IS NOT NULL
                                AND TRIM(pass_conditions) <> '')))
                ),
                CONSTRAINT ck_exam_version_profiles_fee CHECK (
                    (fee_jpy IS NULL AND fee_source_url IS NULL AND fee_checked_on IS NULL AND fee_conditions IS NULL)
                    OR (fee_jpy IS NOT NULL AND fee_source_url IS NOT NULL AND TRIM(fee_source_url) <> ''
                        AND fee_checked_on IS NOT NULL)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE exam_occurrences (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                exam_version_id BIGINT UNSIGNED NOT NULL,
                code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                title VARCHAR(255) NULL,
                kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                rolling TINYINT UNSIGNED NOT NULL DEFAULT 0,
                exam_starts_at DATETIME(6) NULL,
                exam_ends_exclusive_at DATETIME(6) NULL,
                apply_starts_at DATETIME(6) NULL,
                apply_deadline_exclusive_at DATETIME(6) NULL,
                exam_starts_precision VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL,
                exam_ends_precision VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL,
                apply_starts_precision VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL,
                apply_deadline_precision VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL,
                official_url VARCHAR(2048) NOT NULL,
                checked_on DATE NOT NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                UNIQUE KEY uq_exam_occurrences_version_code (exam_version_id, code),
                KEY ix_exam_occurrences_schedule (exam_version_id, status, exam_starts_at, id),
                CONSTRAINT fk_exam_occurrences_version FOREIGN KEY (exam_version_id) REFERENCES exam_versions(id),
                CONSTRAINT ck_exam_occurrences_status CHECK (CAST(status AS BINARY) IN ('PUBLISHED','SUSPENDED')),
                CONSTRAINT ck_exam_occurrences_kind CHECK (
                    CAST(kind AS BINARY) IN ('FIXED','CBT','UNANNOUNCED')
                    AND (kind <> 'FIXED' OR exam_starts_at IS NOT NULL)
                    AND (kind <> 'UNANNOUNCED' OR (exam_starts_at IS NULL AND exam_ends_exclusive_at IS NULL
                        AND apply_starts_at IS NULL AND apply_deadline_exclusive_at IS NULL))
                    AND (rolling = 0 OR (rolling = 1 AND kind = 'CBT'
                        AND apply_starts_at IS NULL AND apply_deadline_exclusive_at IS NULL))
                ),
                CONSTRAINT ck_exam_occurrences_exam_precision CHECK (
                    ((exam_starts_at IS NULL AND exam_starts_precision IS NULL)
                        OR (exam_starts_at IS NOT NULL AND exam_starts_precision IS NOT NULL
                            AND CAST(exam_starts_precision AS BINARY) IN ('DATE','TIME')))
                    AND ((exam_ends_exclusive_at IS NULL AND exam_ends_precision IS NULL)
                        OR (exam_ends_exclusive_at IS NOT NULL AND exam_ends_precision IS NOT NULL
                            AND CAST(exam_ends_precision AS BINARY) IN ('DATE','TIME')))
                    AND (exam_starts_at IS NULL OR exam_ends_exclusive_at IS NULL
                        OR exam_starts_at < exam_ends_exclusive_at)
                ),
                CONSTRAINT ck_exam_occurrences_apply_precision CHECK (
                    ((apply_starts_at IS NULL AND apply_starts_precision IS NULL)
                        OR (apply_starts_at IS NOT NULL AND apply_starts_precision IS NOT NULL
                            AND CAST(apply_starts_precision AS BINARY) IN ('DATE','TIME')))
                    AND ((apply_deadline_exclusive_at IS NULL AND apply_deadline_precision IS NULL)
                        OR (apply_deadline_exclusive_at IS NOT NULL AND apply_deadline_precision IS NOT NULL
                            AND CAST(apply_deadline_precision AS BINARY) IN ('DATE','TIME')))
                    AND (apply_starts_at IS NULL OR apply_deadline_exclusive_at IS NULL
                        OR apply_starts_at < apply_deadline_exclusive_at)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE material_images (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                storage_path VARCHAR(255) NOT NULL,
                mime_type VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                content_hash BINARY(32) NOT NULL,
                file_size INT UNSIGNED NOT NULL,
                alt_text VARCHAR(255) NOT NULL,
                rights_notes TEXT NOT NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                UNIQUE KEY uq_material_images_code (code),
                UNIQUE KEY uq_material_images_path (storage_path),
                CONSTRAINT ck_material_images_status CHECK (
                    CAST(status AS BINARY) IN ('DRAFT','PUBLISHED','SUSPENDED')
                ),
                CONSTRAINT ck_material_images_mime CHECK (
                    CAST(mime_type AS BINARY) IN ('image/png','image/jpeg','image/webp')
                ),
                CONSTRAINT ck_material_images_size CHECK (file_size > 0)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE catalog_import_batches (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                request_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                certification_id BIGINT UNSIGNED NOT NULL,
                format VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                payload_hash BINARY(32) NOT NULL,
                plan_hash BINARY(32) NOT NULL,
                created_by BIGINT UNSIGNED NOT NULL,
                created DATETIME(6) NOT NULL,
                UNIQUE KEY uq_catalog_import_batches_request (request_uuid),
                KEY ix_catalog_import_batches_cert (certification_id, created, id),
                CONSTRAINT fk_catalog_import_batches_cert FOREIGN KEY (certification_id) REFERENCES certifications(id),
                CONSTRAINT fk_catalog_import_batches_admin FOREIGN KEY (created_by) REFERENCES admins(id),
                CONSTRAINT ck_catalog_import_batches_format CHECK (
                    CAST(format AS BINARY) IN ('certification-presentation-1','certification-materials-1')
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE catalog_import_items (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                batch_id BIGINT UNSIGNED NOT NULL,
                item_key VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                draft_payload JSON NOT NULL,
                base_hash BINARY(32) NOT NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                revision INT UNSIGNED NOT NULL DEFAULT 1,
                decision_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
                decided_by BIGINT UNSIGNED NULL,
                modified DATETIME(6) NOT NULL,
                decided_at DATETIME(6) NULL,
                result JSON NULL,
                UNIQUE KEY uq_catalog_import_items_key (batch_id, item_key),
                UNIQUE KEY uq_catalog_import_items_decision (decision_uuid),
                KEY ix_catalog_import_items_status (batch_id, status, id),
                CONSTRAINT fk_catalog_import_items_batch FOREIGN KEY (batch_id) REFERENCES catalog_import_batches(id),
                CONSTRAINT fk_catalog_import_items_admin FOREIGN KEY (decided_by) REFERENCES admins(id),
                CONSTRAINT ck_catalog_import_items_kind CHECK (
                    CAST(kind AS BINARY) IN ('PROFILE','EXAM_PROFILE','OCCURRENCE','MATERIAL')
                ),
                CONSTRAINT ck_catalog_import_items_revision CHECK (revision >= 1),
                CONSTRAINT ck_catalog_import_items_decision CHECK (
                    (CAST(status AS BINARY) = 'DRAFT' AND decision_uuid IS NULL AND decided_by IS NULL
                        AND decided_at IS NULL AND result IS NULL)
                    OR (CAST(status AS BINARY) IN ('APPLIED','CANCELLED')
                        AND decision_uuid IS NOT NULL AND decided_by IS NOT NULL
                        AND decided_at IS NOT NULL AND result IS NOT NULL)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            ALTER TABLE materials
                ADD checked_on DATE NULL,
                ADD presenter_name VARCHAR(255) NULL,
                ADD duration_seconds INT UNSIGNED NULL,
                ADD provider_item_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
                ADD material_image_id BIGINT UNSIGNED NULL,
                ADD canonical_url VARCHAR(2048) NULL,
                ADD source_url VARCHAR(2048) NULL,
                ADD UNIQUE KEY uq_materials_provider_item (material_type, provider_item_key),
                ADD KEY ix_materials_material_image (material_image_id),
                ADD CONSTRAINT fk_materials_material_image
                    FOREIGN KEY (material_image_id) REFERENCES material_images(id),
                ADD CONSTRAINT ck_materials_image_reference CHECK (image_asset_id IS NULL OR material_image_id IS NULL),
                ADD CONSTRAINT ck_materials_duration CHECK (duration_seconds IS NULL OR duration_seconds > 0),
                ADD CONSTRAINT ck_materials_type CHECK (
                    CAST(material_type AS BINARY) IN ('REFERENCE','WORKBOOK','UDEMY','YOUTUBE')
                )
            SQL);
    }

    /** Preserve all imported or published catalog data. */
    public function down(): void
    {
        throw new RuntimeException('Presentation catalog requires forward recovery.');
    }
}
