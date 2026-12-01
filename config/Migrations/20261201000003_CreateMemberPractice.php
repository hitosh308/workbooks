<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreateMemberPractice extends BaseMigration
{
    /** Apply the member and ordinary learning subset of DB design Ver.0.4. */
    public function up(): void
    {
        $this->create(<<<'SQL'
            members (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                google_sub VARCHAR(255) COLLATE utf8mb4_0900_bin NOT NULL UNIQUE,
                email VARCHAR(254) NOT NULL,
                status VARCHAR(32) NOT NULL,
                last_login_at DATETIME(6) NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL
            )
            SQL);
        $this->create(<<<'SQL'
            member_sessions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                member_id BIGINT UNSIGNED NOT NULL,
                token_hash BINARY(32) NOT NULL UNIQUE,
                authenticated_at DATETIME(6) NOT NULL,
                last_accessed_at DATETIME(6) NOT NULL,
                expires_at DATETIME(6) NOT NULL,
                revoked_at DATETIME(6) NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                INDEX (member_id, expires_at),
                FOREIGN KEY (member_id) REFERENCES members (id)
            )
            SQL);
        $this->create(<<<'SQL'
            policy_versions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                policy_type VARCHAR(32) NOT NULL,
                version_no VARCHAR(64) COLLATE utf8mb4_0900_bin NOT NULL,
                effective_from DATETIME(6) NOT NULL,
                requires_reconsent BOOLEAN NOT NULL,
                content_hash BINARY(32) NOT NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                UNIQUE (policy_type, version_no)
            )
            SQL);
        $this->create(<<<'SQL'
            member_consents (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                member_id BIGINT UNSIGNED NOT NULL,
                policy_version_id BIGINT UNSIGNED NOT NULL,
                consented_at DATETIME(6) NOT NULL,
                created DATETIME(6) NOT NULL,
                UNIQUE (member_id, policy_version_id),
                FOREIGN KEY (member_id) REFERENCES members (id),
                FOREIGN KEY (policy_version_id) REFERENCES policy_versions (id)
            )
            SQL);
        $this->create(<<<'SQL'
            learning_sessions (
                id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
                member_id BIGINT UNSIGNED NOT NULL,
                exam_version_id BIGINT UNSIGNED NOT NULL,
                mode VARCHAR(32) NOT NULL,
                settings JSON NOT NULL,
                status VARCHAR(32) NOT NULL,
                current_position INT UNSIGNED NOT NULL DEFAULT 0,
                revision INT UNSIGNED NOT NULL DEFAULT 0,
                started_at DATETIME(6) NOT NULL,
                completed_at DATETIME(6) NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                INDEX (member_id, status, started_at),
                FOREIGN KEY (member_id) REFERENCES members (id),
                FOREIGN KEY (exam_version_id) REFERENCES exam_versions (id)
            )
            SQL);
        $this->create(<<<'SQL'
            learning_session_items (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                learning_session_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                exam_question_id BIGINT UNSIGNED NOT NULL,
                question_version_id BIGINT UNSIGNED NOT NULL,
                position INT UNSIGNED NOT NULL,
                choice_order JSON NOT NULL,
                status VARCHAR(32) NOT NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                UNIQUE (learning_session_id, position),
                FOREIGN KEY (learning_session_id) REFERENCES learning_sessions (id),
                FOREIGN KEY (exam_question_id) REFERENCES exam_questions (id),
                FOREIGN KEY (question_version_id) REFERENCES question_versions (id)
            )
            SQL);
        $this->create(<<<'SQL'
            answers (
                id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
                learning_session_item_id BIGINT UNSIGNED NOT NULL UNIQUE,
                member_id BIGINT UNSIGNED NOT NULL,
                learning_session_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                exam_version_id BIGINT UNSIGNED NOT NULL,
                question_id BIGINT UNSIGNED NOT NULL,
                question_version_id BIGINT UNSIGNED NOT NULL,
                selected_choices JSON NOT NULL,
                is_correct BOOLEAN NOT NULL,
                confidence VARCHAR(32) NULL,
                answered_at DATETIME(6) NOT NULL,
                accepted_sequence BIGINT UNSIGNED NOT NULL,
                invalidated_at DATETIME(6) NULL,
                created DATETIME(6) NOT NULL,
                INDEX (member_id, question_id, answered_at, accepted_sequence),
                UNIQUE (member_id, accepted_sequence),
                FOREIGN KEY (learning_session_item_id) REFERENCES learning_session_items (id),
                FOREIGN KEY (member_id) REFERENCES members (id),
                FOREIGN KEY (learning_session_id) REFERENCES learning_sessions (id),
                FOREIGN KEY (exam_version_id) REFERENCES exam_versions (id),
                FOREIGN KEY (question_id, question_version_id) REFERENCES question_versions (question_id, id)
            )
            SQL);
        $this->create(<<<'SQL'
            bookmarks (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                member_id BIGINT UNSIGNED NOT NULL,
                question_id BIGINT UNSIGNED NOT NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                UNIQUE (member_id, question_id),
                FOREIGN KEY (member_id) REFERENCES members (id),
                FOREIGN KEY (question_id) REFERENCES questions (id)
            )
            SQL);
        $this->create(<<<'SQL'
            learning_preferences (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                member_id BIGINT UNSIGNED NOT NULL,
                exam_version_id BIGINT UNSIGNED NOT NULL,
                settings JSON NOT NULL,
                revision INT UNSIGNED NOT NULL DEFAULT 0,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                UNIQUE (member_id, exam_version_id),
                FOREIGN KEY (member_id) REFERENCES members (id),
                FOREIGN KEY (exam_version_id) REFERENCES exam_versions (id)
            )
            SQL);
        $this->create(<<<'SQL'
            operation_receipts (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                operation_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
                member_id BIGINT UNSIGNED NULL,
                admin_id BIGINT UNSIGNED NULL,
                operation_type VARCHAR(32) NOT NULL,
                request_hash BINARY(32) NOT NULL,
                result_reference JSON NULL,
                expires_at DATETIME(6) NOT NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                INDEX (expires_at),
                FOREIGN KEY (member_id) REFERENCES members (id)
            )
            SQL);
    }

    /** Remove the member practice tables in reverse dependency order. */
    public function down(): void
    {
        foreach (
            [
                'operation_receipts', 'learning_preferences', 'bookmarks', 'answers', 'learning_session_items',
                'learning_sessions', 'member_consents', 'policy_versions', 'member_sessions', 'members',
            ] as $name
        ) {
            $this->table($name)->drop()->save();
        }
    }

    /** @param string $definition Application table definition. */
    private function create(string $definition): void
    {
        $this->execute('CREATE TABLE IF NOT EXISTS ' . $definition
            . ' ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci');
    }
}
