<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreateAutRegistration extends BaseMigration
{
    /** Keep automated outcomes and preregistration evidence outside the authenticated admin contracts. */
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS aut_registration_results (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                package_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
                request_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                zip_sha256 BINARY(32) NOT NULL,
                status ENUM('REGISTERED','HELD','REJECTED') NOT NULL,
                actor VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                processed_at DATETIME(6) NOT NULL,
                duration_ms INT UNSIGNED NOT NULL,
                result JSON NOT NULL,
                reviews MEDIUMBLOB NULL,
                evidence MEDIUMBLOB NULL,
                registered_package_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin
                    GENERATED ALWAYS AS (IF(status='REGISTERED',package_id,NULL)) STORED,
                registered_request_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin
                    GENERATED ALWAYS AS (IF(status='REGISTERED',request_id,NULL)) STORED,
                UNIQUE (registered_package_id),
                UNIQUE (registered_request_id),
                INDEX (zip_sha256, id),
                INDEX (package_id, id),
                CONSTRAINT ck_aut_registration_actor CHECK (actor='content-drive'),
                CONSTRAINT ck_aut_registration_documents CHECK (
                    (status='REGISTERED' AND package_id IS NOT NULL AND request_id IS NOT NULL
                        AND reviews IS NOT NULL AND evidence IS NOT NULL)
                    OR (status<>'REGISTERED' AND reviews IS NULL AND evidence IS NULL)
                )
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS aut_preregistration_reviews (
                result_id BIGINT UNSIGNED NOT NULL,
                question_version_id BIGINT UNSIGNED NOT NULL,
                exam_question_id BIGINT UNSIGNED NOT NULL,
                production_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                production_revision INT UNSIGNED NOT NULL,
                registered_version_hash BINARY(32) NOT NULL,
                registered_scope_hash BINARY(32) NOT NULL,
                PRIMARY KEY (result_id, production_id),
                UNIQUE (question_version_id),
                UNIQUE (exam_question_id),
                FOREIGN KEY (result_id) REFERENCES aut_registration_results (id),
                FOREIGN KEY (question_version_id) REFERENCES question_versions (id),
                FOREIGN KEY (exam_question_id) REFERENCES exam_questions (id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
    }

    /** Automated receipts and review evidence require forward recovery once used. */
    public function down(): void
    {
        foreach (['aut_preregistration_reviews', 'aut_registration_results'] as $table) {
            if ($this->fetchRow("SELECT 1 FROM $table LIMIT 1")) {
                throw new RuntimeException('Automated registration evidence requires forward recovery.');
            }
        }
        $this->table('aut_preregistration_reviews')->drop()->save();
        $this->table('aut_registration_results')->drop()->save();
    }
}
