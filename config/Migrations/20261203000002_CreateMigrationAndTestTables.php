<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreateMigrationAndTestTables extends BaseMigration
{
    private const TABLES = ['test_domain_results', 'test_results', 'test_draft_answers', 'history_migrations'];

    /** Apply GAP-008's formal storage definitions after the member practice tables. */
    public function up(): void
    {
        $this->create(<<<'SQL'
            history_migrations (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                migration_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                source_snapshot_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                member_id BIGINT UNSIGNED NULL DEFAULT NULL,
                snapshot_hash BINARY(32) NOT NULL,
                source_guest_hash BINARY(32) NOT NULL,
                migrated_counts JSON NOT NULL,
                completed_at DATETIME(6) NOT NULL,
                expires_at DATETIME(6) NOT NULL,
                created DATETIME(6) NOT NULL,
                CONSTRAINT uq_history_migration_uuid UNIQUE (migration_uuid),
                CONSTRAINT uq_history_snapshot_uuid UNIQUE (source_snapshot_uuid),
                INDEX ix_history_guest_completed (source_guest_hash, completed_at),
                INDEX ix_history_member (member_id),
                CONSTRAINT fk_history_member FOREIGN KEY (member_id) REFERENCES members (id)
                    ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        $this->create(<<<'SQL'
            test_draft_answers (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                learning_session_item_id BIGINT UNSIGNED NOT NULL,
                selected_choices JSON NOT NULL,
                confidence VARCHAR(32) NULL DEFAULT NULL,
                created DATETIME(6) NOT NULL,
                modified DATETIME(6) NOT NULL,
                CONSTRAINT uq_test_draft_item UNIQUE (learning_session_item_id),
                CONSTRAINT fk_test_draft_item FOREIGN KEY (learning_session_item_id)
                    REFERENCES learning_session_items (id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        $this->create(<<<'SQL'
            test_results (
                id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
                learning_session_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                question_count INT UNSIGNED NOT NULL,
                answered_count INT UNSIGNED NOT NULL,
                correct_count INT UNSIGNED NOT NULL,
                unanswered_count INT UNSIGNED NOT NULL,
                excluded_count INT UNSIGNED NOT NULL,
                submitted_at DATETIME(6) NOT NULL,
                created DATETIME(6) NOT NULL,
                CONSTRAINT uq_test_result_session UNIQUE (learning_session_id),
                CONSTRAINT fk_test_result_session FOREIGN KEY (learning_session_id)
                    REFERENCES learning_sessions (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                CONSTRAINT ck_test_result_counts CHECK (
                    question_count = answered_count + unanswered_count + excluded_count
                    AND correct_count <= answered_count
                )
            )
            SQL);
        $this->create(<<<'SQL'
            test_domain_results (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                test_result_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                exam_domain_id BIGINT UNSIGNED NOT NULL,
                question_count INT UNSIGNED NOT NULL,
                answered_count INT UNSIGNED NOT NULL,
                correct_count INT UNSIGNED NOT NULL,
                unanswered_count INT UNSIGNED NOT NULL,
                excluded_count INT UNSIGNED NOT NULL,
                created DATETIME(6) NOT NULL,
                CONSTRAINT uq_test_domain_result UNIQUE (test_result_id, exam_domain_id),
                INDEX ix_test_domain (exam_domain_id),
                CONSTRAINT fk_test_domain_result FOREIGN KEY (test_result_id)
                    REFERENCES test_results (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                CONSTRAINT fk_test_domain FOREIGN KEY (exam_domain_id) REFERENCES exam_domains (id)
                    ON UPDATE RESTRICT ON DELETE RESTRICT,
                CONSTRAINT ck_test_domain_counts CHECK (
                    question_count = answered_count + unanswered_count + excluded_count
                    AND correct_count <= answered_count
                )
            )
            SQL);
    }

    /** Revert only empty tables with application writers stopped. */
    public function down(): void
    {
        $db = $this->getAdapter()->getConnection();
        foreach (self::TABLES as $table) {
            if ($this->hasTable($table) && $db->execute("SELECT 1 FROM $table LIMIT 1")->fetchColumn(0) !== false) {
                throw new RuntimeException('GAP-007 rollback requires empty migration and test tables.');
            }
        }
        foreach (self::TABLES as $table) {
            $this->execute("DROP TABLE IF EXISTS $table");
        }
    }

    /** Create a formal InnoDB table, including re-application after an interrupted deployment. */
    private function create(string $definition): void
    {
        $this->execute('CREATE TABLE IF NOT EXISTS ' . $definition
            . ' ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci');
    }
}
