<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreateOperations extends BaseMigration
{
    /** Install TB38, TB39, TB45 and TB46. */
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS question_reports (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                member_id BIGINT UNSIGNED NULL,
                exam_version_id BIGINT UNSIGNED NOT NULL,
                question_version_id BIGINT UNSIGNED NOT NULL,
                report_type VARCHAR(32) NOT NULL,
                description TEXT NULL,
                priority VARCHAR(32) NOT NULL,
                status VARCHAR(32) NOT NULL,
                resolution TEXT NULL,
                handled_by BIGINT UNSIGNED NULL,
                handled_at DATETIME(6) NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                INDEX (status,priority,created),
                INDEX (member_id,question_version_id),
                FOREIGN KEY (member_id) REFERENCES members(id),
                FOREIGN KEY (exam_version_id) REFERENCES exam_versions(id),
                FOREIGN KEY (question_version_id) REFERENCES question_versions(id),
                FOREIGN KEY (handled_by) REFERENCES admins(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS certification_requests (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                member_id BIGINT UNSIGNED NOT NULL,
                certification_name VARCHAR(255) NOT NULL,
                normalized_name VARCHAR(255) NOT NULL,
                description TEXT NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                UNIQUE (member_id,normalized_name),
                FOREIGN KEY (member_id) REFERENCES members(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS notification_outbox (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                notification_type VARCHAR(32) NOT NULL,
                payload JSON NOT NULL,
                status VARCHAR(32) NOT NULL,
                retry_count INT UNSIGNED NOT NULL DEFAULT 0,
                next_retry_at DATETIME(6) NOT NULL,
                sent_at DATETIME(6) NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                INDEX (status,next_retry_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS rate_limit_counters (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                scope VARCHAR(32) NOT NULL,
                subject_hash BINARY(32) NOT NULL,
                window_start DATETIME(6) NOT NULL,
                request_count INT UNSIGNED NOT NULL DEFAULT 0,
                expires_at DATETIME(6) NOT NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                UNIQUE (scope,subject_hash,window_start),
                INDEX (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
    }

    /** Refuse to discard operational data. */
    public function down(): void
    {
        $tables = ['question_reports', 'certification_requests', 'notification_outbox', 'rate_limit_counters'];
        foreach ($tables as $table) {
            if ($this->fetchRow("SELECT 1 FROM $table LIMIT 1")) {
                throw new RuntimeException('Operational data requires forward recovery.');
            }
        }
        foreach ($tables as $table) {
            $this->table($table)->drop()->save();
        }
    }
}
