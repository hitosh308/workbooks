<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreateCertificationCatalog extends BaseMigration
{
    /**
     * Create the approved catalog tables and their keys.
     *
     * @return void
     */
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE certifications (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                code VARCHAR(64) COLLATE utf8mb4_0900_bin NOT NULL,
                name VARCHAR(255) NOT NULL,
                description TEXT NULL,
                organization VARCHAR(255) NULL,
                official_url VARCHAR(2048) NULL,
                status VARCHAR(32) COLLATE utf8mb4_0900_bin NOT NULL,
                default_exam_version_id BIGINT UNSIGNED NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE (code),
                INDEX (status, name),
                CONSTRAINT ck_certifications_code_not_search CHECK (code <> 'search')
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);

        $this->execute(<<<'SQL'
            CREATE TABLE certification_categories (
                certification_id BIGINT UNSIGNED NOT NULL,
                category_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (certification_id, category_id),
                INDEX (category_id, certification_id),
                FOREIGN KEY (certification_id) REFERENCES certifications (id),
                FOREIGN KEY (category_id) REFERENCES categories (id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);

        $this->execute(<<<'SQL'
            CREATE TABLE certification_aliases (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                certification_id BIGINT UNSIGNED NOT NULL,
                alias VARCHAR(255) NOT NULL,
                normalized_alias VARCHAR(255) COLLATE utf8mb4_0900_bin NOT NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE (certification_id, normalized_alias),
                FOREIGN KEY (certification_id) REFERENCES certifications (id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);

        $this->execute(<<<'SQL'
            CREATE TABLE exam_versions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                certification_id BIGINT UNSIGNED NOT NULL,
                code VARCHAR(64) COLLATE utf8mb4_0900_bin NOT NULL,
                name VARCHAR(255) NOT NULL,
                valid_from DATE NULL,
                valid_to DATE NULL,
                status VARCHAR(32) COLLATE utf8mb4_0900_bin NOT NULL,
                test_enabled BOOLEAN NOT NULL DEFAULT 0,
                default_test_count INT UNSIGNED NOT NULL DEFAULT 20,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE (certification_id, code),
                INDEX (certification_id, status),
                UNIQUE (certification_id, id),
                FOREIGN KEY (certification_id) REFERENCES certifications (id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);

        $this->execute(<<<'SQL'
            CREATE TABLE exam_domains (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                exam_version_id BIGINT UNSIGNED NOT NULL,
                parent_id BIGINT UNSIGNED NULL,
                code VARCHAR(64) COLLATE utf8mb4_0900_bin NOT NULL,
                name VARCHAR(255) NOT NULL,
                sort_order INT UNSIGNED NOT NULL DEFAULT 0,
                status VARCHAR(32) COLLATE utf8mb4_0900_bin NOT NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE (exam_version_id, code),
                INDEX (exam_version_id, parent_id),
                UNIQUE (exam_version_id, id),
                FOREIGN KEY (exam_version_id) REFERENCES exam_versions (id),
                FOREIGN KEY (exam_version_id, parent_id) REFERENCES exam_domains (exam_version_id, id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);

        $this->execute(<<<'SQL'
            CREATE TABLE questions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                certification_id BIGINT UNSIGNED NOT NULL,
                code VARCHAR(64) COLLATE utf8mb4_0900_bin NOT NULL,
                status VARCHAR(32) COLLATE utf8mb4_0900_bin NOT NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE (code),
                INDEX (certification_id, status),
                FOREIGN KEY (certification_id) REFERENCES certifications (id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);

        $this->execute(<<<'SQL'
            CREATE TABLE question_versions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                question_id BIGINT UNSIGNED NOT NULL,
                version_no INT UNSIGNED NOT NULL,
                knowledge_item_id BIGINT UNSIGNED NOT NULL,
                question_type VARCHAR(32) NOT NULL,
                body MEDIUMTEXT NOT NULL,
                explanation MEDIUMTEXT NOT NULL,
                difficulty VARCHAR(32) NOT NULL,
                required_selection_count INT UNSIGNED NULL,
                shuffle_enabled BOOLEAN NOT NULL,
                status VARCHAR(32) COLLATE utf8mb4_0900_bin NOT NULL,
                change_type VARCHAR(32) NULL,
                change_reason TEXT NULL,
                inherits_history BOOLEAN NOT NULL DEFAULT 0,
                predecessor_version_id BIGINT UNSIGNED NULL,
                score_invalidated_at DATETIME(6) NULL,
                content_hidden BOOLEAN NOT NULL DEFAULT 0,
                content_hash BINARY(32) NOT NULL,
                management_title VARCHAR(255) NULL,
                notes TEXT NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE (question_id, version_no),
                INDEX (question_id, status),
                UNIQUE (question_id, id),
                FOREIGN KEY (question_id) REFERENCES questions (id),
                FOREIGN KEY (knowledge_item_id) REFERENCES knowledge_items (id),
                FOREIGN KEY (question_id, predecessor_version_id) REFERENCES question_versions (question_id, id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);

        $this->execute(<<<'SQL'
            CREATE TABLE question_choices (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                question_version_id BIGINT UNSIGNED NOT NULL,
                code VARCHAR(64) COLLATE utf8mb4_0900_bin NOT NULL,
                body MEDIUMTEXT NOT NULL,
                is_correct BOOLEAN NOT NULL,
                explanation MEDIUMTEXT NOT NULL,
                sort_order INT UNSIGNED NOT NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE (question_version_id, code),
                UNIQUE (question_version_id, sort_order),
                FOREIGN KEY (question_version_id) REFERENCES question_versions (id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);

        $this->execute(<<<'SQL'
            CREATE TABLE exam_questions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                exam_version_id BIGINT UNSIGNED NOT NULL,
                question_id BIGINT UNSIGNED NOT NULL,
                question_version_id BIGINT UNSIGNED NOT NULL,
                status VARCHAR(32) COLLATE utf8mb4_0900_bin NOT NULL,
                sort_order INT UNSIGNED NOT NULL,
                suitability_verified_at DATETIME(6) NULL,
                active_question_id BIGINT UNSIGNED GENERATED ALWAYS AS
                    (CASE WHEN status = 'ACTIVE' THEN question_id END) STORED,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE (exam_version_id, active_question_id),
                INDEX (exam_version_id, status, question_id),
                INDEX (question_id, question_version_id),
                FOREIGN KEY (exam_version_id) REFERENCES exam_versions (id),
                FOREIGN KEY (question_id) REFERENCES questions (id),
                FOREIGN KEY (question_id, question_version_id) REFERENCES question_versions (question_id, id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);

        $this->execute(<<<'SQL'
            CREATE TABLE exam_question_domains (
                exam_question_id BIGINT UNSIGNED NOT NULL,
                exam_domain_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (exam_question_id, exam_domain_id),
                FOREIGN KEY (exam_question_id) REFERENCES exam_questions (id),
                FOREIGN KEY (exam_domain_id) REFERENCES exam_domains (id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);

        $this->execute(<<<'SQL'
            ALTER TABLE certifications
                ADD CONSTRAINT fk_certifications_default_version
                FOREIGN KEY (id, default_exam_version_id) REFERENCES exam_versions (certification_id, id)
            SQL);
    }

    /**
     * Drop the catalog foreign keys and tables in dependency order.
     *
     * @return void
     */
    public function down(): void
    {
        $this->execute('ALTER TABLE certifications DROP FOREIGN KEY fk_certifications_default_version');
        $this->table('exam_question_domains')->drop()->save();
        $this->table('exam_questions')->drop()->save();
        $this->table('question_choices')->drop()->save();
        $this->table('question_versions')->drop()->save();
        $this->table('questions')->drop()->save();
        $this->table('exam_domains')->drop()->save();
        $this->table('exam_versions')->drop()->save();
        $this->table('certification_aliases')->drop()->save();
        $this->table('certification_categories')->drop()->save();
        $this->table('certifications')->drop()->save();
    }
}
