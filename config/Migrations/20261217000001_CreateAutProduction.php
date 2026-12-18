<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreateAutProduction extends BaseMigration
{
    /** Add the production schema and extend the existing catalog receipt contract. */
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS aut_system_settings (
                id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                enabled BOOLEAN NOT NULL DEFAULT FALSE,
                daily_question_limit INT UNSIGNED NOT NULL DEFAULT 50,
                skill_version VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
                quality_rule_version VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
                CONSTRAINT ck_aut_settings_singleton CHECK (id=1),
                CONSTRAINT ck_aut_settings_limit CHECK (daily_question_limit>0)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute('INSERT INTO aut_system_settings (id) SELECT 1
            WHERE NOT EXISTS (SELECT 1 FROM aut_system_settings WHERE id=1)');
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS aut_profiles (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                exam_version_id BIGINT UNSIGNED NOT NULL,
                active_revision_id BIGINT UNSIGNED NULL,
                enabled BOOLEAN NOT NULL DEFAULT FALSE,
                UNIQUE KEY uq_aut_profile_exam (exam_version_id),
                CONSTRAINT fk_aut_profile_exam FOREIGN KEY (exam_version_id) REFERENCES exam_versions(id),
                CONSTRAINT ck_aut_profile_enabled CHECK (
                    enabled IN (0,1) AND (enabled=0 OR active_revision_id IS NOT NULL)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS aut_profile_revisions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                profile_id BIGINT UNSIGNED NOT NULL,
                revision_no INT UNSIGNED NOT NULL,
                settings JSON NOT NULL,
                settings_hash BINARY(32) NOT NULL,
                approval_status ENUM('PENDING','APPROVED') NOT NULL,
                approved_by BIGINT UNSIGNED NULL,
                approved_at DATETIME(6) NULL,
                created DATETIME(6) NOT NULL,
                UNIQUE KEY uq_aut_revision_no (profile_id, revision_no),
                UNIQUE KEY uq_aut_revision_id (profile_id, id),
                UNIQUE KEY uq_aut_revision_hash (profile_id, settings_hash),
                CONSTRAINT fk_aut_revision_profile FOREIGN KEY (profile_id) REFERENCES aut_profiles(id),
                CONSTRAINT fk_aut_revision_approver FOREIGN KEY (approved_by) REFERENCES admins(id),
                CONSTRAINT ck_aut_revision_approval CHECK (
                    (approval_status='PENDING' AND approved_by IS NULL AND approved_at IS NULL)
                    OR (approval_status='APPROVED' AND approved_by IS NOT NULL AND approved_at IS NOT NULL)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $hasActiveRevision = $this->table('aut_profiles')->hasForeignKey(
            ['id', 'active_revision_id'],
            'fk_aut_profile_active_revision',
        );
        if (!$hasActiveRevision) {
            $this->execute('ALTER TABLE aut_profiles ADD CONSTRAINT fk_aut_profile_active_revision
                FOREIGN KEY (id, active_revision_id) REFERENCES aut_profile_revisions(profile_id, id)');
        }
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS aut_jobs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                request_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                reservation_group_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                profile_id BIGINT UNSIGNED NOT NULL,
                scheduled_on DATE NOT NULL,
                question_count INT UNSIGNED NOT NULL,
                issued_revision_id BIGINT UNSIGNED NULL,
                issued_conditions JSON NULL,
                status VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                adopted_attempt_id BIGINT UNSIGNED NULL,
                registration_result_id BIGINT UNSIGNED NULL,
                UNIQUE KEY uq_aut_job_request (request_uuid),
                KEY ix_aut_job_date (scheduled_on, status),
                KEY ix_aut_job_group (reservation_group_uuid),
                CONSTRAINT fk_aut_job_profile FOREIGN KEY (profile_id) REFERENCES aut_profiles(id),
                CONSTRAINT fk_aut_job_revision FOREIGN KEY (profile_id, issued_revision_id)
                    REFERENCES aut_profile_revisions(profile_id, id),
                CONSTRAINT fk_aut_job_result FOREIGN KEY (registration_result_id)
                    REFERENCES aut_registration_results(id),
                CONSTRAINT ck_aut_job_count CHECK (question_count>0)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS aut_job_attempts (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                job_id BIGINT UNSIGNED NOT NULL,
                attempt_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                attempt_no INT UNSIGNED NOT NULL,
                status VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                started_at DATETIME(6) NULL,
                finished_at DATETIME(6) NULL,
                error_details JSON NULL,
                artifacts JSON NULL,
                UNIQUE KEY uq_aut_attempt_uuid (attempt_uuid),
                UNIQUE KEY uq_aut_attempt_no (job_id, attempt_no),
                UNIQUE KEY uq_aut_attempt_id (job_id, id),
                CONSTRAINT fk_aut_attempt_job FOREIGN KEY (job_id) REFERENCES aut_jobs(id),
                CONSTRAINT ck_aut_attempt_no CHECK (attempt_no>0)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        if (!$this->table('aut_jobs')->hasForeignKey(['id', 'adopted_attempt_id'], 'fk_aut_job_adopted_attempt')) {
            $this->execute('ALTER TABLE aut_jobs ADD CONSTRAINT fk_aut_job_adopted_attempt
                FOREIGN KEY (id, adopted_attempt_id) REFERENCES aut_job_attempts(job_id, id)');
        }
        $formatConstraint = $this->fetchRow("SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='catalog_import_batches'
            AND CONSTRAINT_NAME='ck_catalog_import_batches_format_v3'");
        if ($formatConstraint === false) {
            $this->execute(<<<'SQL'
                ALTER TABLE catalog_import_batches
                    DROP CHECK ck_catalog_import_batches_format_v2,
                    ADD CONSTRAINT ck_catalog_import_batches_format_v3 CHECK (
                        CAST(format AS BINARY) IN ('certification-presentation-1','certification-materials-1',
                            'certification-catalog-1','certification-catalog-2')
                    )
                SQL);
        }
    }

    /** Preserve accepted revisions, jobs and catalog receipts during recovery. */
    public function down(): void
    {
        throw new RuntimeException('AUT production settings and catalog receipts require forward recovery.');
    }
}
