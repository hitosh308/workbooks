<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreateQuestionGroups extends BaseMigration
{
    /** Add immutable sets and their pinned materials without rewriting existing question data. */
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS question_group_versions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                exam_version_id BIGINT UNSIGNED NOT NULL,
                code VARCHAR(64) NOT NULL,
                version_no INT UNSIGNED NOT NULL,
                body MEDIUMTEXT NOT NULL,
                change_type ENUM('MINOR','SCORING') NULL,
                member_count TINYINT UNSIGNED NOT NULL,
                status ENUM('DRAFT','APPROVED','PUBLISHED','SUPERSEDED','SUSPENDED') NOT NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                UNIQUE KEY uq_question_group_version (exam_version_id,code,version_no),
                FOREIGN KEY (exam_version_id) REFERENCES exam_versions(id),
                CHECK (version_no > 0 AND member_count BETWEEN 2 AND 5)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS question_group_members (
                question_group_version_id BIGINT UNSIGNED NOT NULL,
                position TINYINT UNSIGNED NOT NULL,
                exam_question_id BIGINT UNSIGNED NOT NULL,
                question_version_id BIGINT UNSIGNED NOT NULL,
                question_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (question_group_version_id,position),
                UNIQUE KEY (exam_question_id),
                UNIQUE KEY (question_version_id),
                UNIQUE KEY (question_group_version_id,question_id),
                FOREIGN KEY (question_group_version_id) REFERENCES question_group_versions(id),
                FOREIGN KEY (exam_question_id) REFERENCES exam_questions(id),
                FOREIGN KEY (question_version_id) REFERENCES question_versions(id),
                FOREIGN KEY (question_id) REFERENCES questions(id),
                CHECK (position BETWEEN 1 AND 5)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS question_group_media (
                question_group_version_id BIGINT UNSIGNED NOT NULL,
                media_asset_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (question_group_version_id,media_asset_id),
                FOREIGN KEY (question_group_version_id) REFERENCES question_group_versions(id),
                FOREIGN KEY (media_asset_id) REFERENCES media_assets(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
    }

    /** Preserve every registered grouping and its historical references. */
    public function down(): void
    {
        if ($this->fetchRow('SELECT 1 FROM question_group_versions LIMIT 1')) {
            throw new RuntimeException('Registered question groups require forward recovery.');
        }
        foreach (['question_group_media', 'question_group_members', 'question_group_versions'] as $table) {
            $this->table($table)->drop()->save();
        }
    }
}
