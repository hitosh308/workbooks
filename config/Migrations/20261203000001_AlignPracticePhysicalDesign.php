<?php
declare(strict_types=1);

use Cake\Database\Connection;
use Migrations\BaseMigration;

final class AlignPracticePhysicalDesign extends BaseMigration
{
    /** Apply with all application writers stopped and a verified pre-migration backup. */
    public function up(): void
    {
        $db = $this->getAdapter()->getConnection();
        $this->checkExistingData($db);

        if (!$this->hasConstraint($db, 'operation_receipts', 'ck_receipts_one_actor')) {
            $this->execute('ALTER TABLE operation_receipts
                ADD CONSTRAINT uq_receipts_member_operation UNIQUE (member_id, operation_uuid),
                ADD CONSTRAINT uq_receipts_admin_operation UNIQUE (admin_id, operation_uuid),
                ADD CONSTRAINT ck_receipts_one_actor CHECK ((member_id IS NULL) <> (admin_id IS NULL))');
        }
        if ($this->hasConstraint($db, 'operation_receipts', 'operation_uuid')) {
            $this->execute('ALTER TABLE operation_receipts DROP INDEX operation_uuid');
        }

        if (!$this->hasConstraint($db, 'answers', 'uq_answers_sequence')) {
            $this->renumberAnswers($db);
            $this->execute('ALTER TABLE answers ADD CONSTRAINT uq_answers_sequence UNIQUE (accepted_sequence)');
        }
        if (
            $db->execute("SELECT EXTRA FROM information_schema.columns
            WHERE table_schema = DATABASE() AND table_name = 'answers' AND column_name = 'accepted_sequence'")
            ->fetchColumn(0) !== 'auto_increment'
        ) {
            $this->execute('ALTER TABLE answers MODIFY accepted_sequence BIGINT UNSIGNED NOT NULL AUTO_INCREMENT');
        }

        if (!$this->hasConstraint($db, 'learning_sessions', 'uq_learning_sessions_scope')) {
            $this->execute('ALTER TABLE learning_sessions ADD CONSTRAINT uq_learning_sessions_scope
                UNIQUE (id, member_id, exam_version_id)');
        }
        if (!$this->hasConstraint($db, 'learning_session_items', 'uq_learning_items_scope')) {
            $this->execute('ALTER TABLE learning_session_items ADD CONSTRAINT uq_learning_items_scope
                UNIQUE (id, learning_session_id, question_version_id)');
        }
        if (!$this->hasConstraint($db, 'answers', 'fk_answers_session_scope')) {
            $this->execute('ALTER TABLE answers
                ADD INDEX ix_answers_session_scope (learning_session_id, member_id, exam_version_id),
                ADD INDEX ix_answers_item_scope (learning_session_item_id, learning_session_id, question_version_id),
                ADD CONSTRAINT fk_answers_session_scope
                    FOREIGN KEY (learning_session_id, member_id, exam_version_id)
                    REFERENCES learning_sessions (id, member_id, exam_version_id)
                    ON UPDATE RESTRICT ON DELETE RESTRICT,
                ADD CONSTRAINT fk_answers_item_scope
                    FOREIGN KEY (learning_session_item_id, learning_session_id, question_version_id)
                    REFERENCES learning_session_items (id, learning_session_id, question_version_id)
                    ON UPDATE RESTRICT ON DELETE RESTRICT');
        }
    }

    /** Empty target tables can be reverted. For data, restore the verified backup or repair forward. */
    public function down(): void
    {
        $db = $this->getAdapter()->getConnection();
        if (
            $db->execute('SELECT 1 FROM answers UNION ALL SELECT 1 FROM operation_receipts LIMIT 1')
            ->fetchColumn(0) !== false
        ) {
            throw new RuntimeException('GAP-007 rollback requires empty answers and operation_receipts.');
        }

        // MySQL can replace the old implicit FK indexes when the new indexes cover them.
        $this->restoreFkIndex($db, 'answers', 'learning_session_id');
        $this->restoreFkIndex($db, 'operation_receipts', 'member_id');
        $this->execute('ALTER TABLE answers DROP FOREIGN KEY fk_answers_session_scope,
            DROP FOREIGN KEY fk_answers_item_scope');
        $this->execute('ALTER TABLE answers
            MODIFY accepted_sequence BIGINT UNSIGNED NOT NULL,
            ADD CONSTRAINT member_id_2 UNIQUE (member_id, accepted_sequence),
            DROP INDEX uq_answers_sequence, DROP INDEX ix_answers_session_scope, DROP INDEX ix_answers_item_scope');
        $this->execute('ALTER TABLE learning_session_items DROP INDEX uq_learning_items_scope');
        $this->execute('ALTER TABLE learning_sessions DROP INDEX uq_learning_sessions_scope');
        $this->execute('ALTER TABLE operation_receipts
            ADD UNIQUE (operation_uuid),
            DROP CHECK ck_receipts_one_actor, DROP INDEX uq_receipts_member_operation,
            DROP INDEX uq_receipts_admin_operation');
    }

    /** Refuse to modify an inconsistent baseline while the application is offline. */
    private function checkExistingData(Connection $db): void
    {
        if ((int)$db->execute('SELECT @@SESSION.foreign_key_checks')->fetchColumn(0) !== 1) {
            throw new RuntimeException('GAP-007 requires foreign_key_checks=1.');
        }
        $invalidReceipt = $db->execute(<<<'SQL'
            SELECT 1
            FROM operation_receipts r
            LEFT JOIN members m ON m.id = r.member_id
            LEFT JOIN learning_sessions s
              ON s.member_id = r.member_id AND s.id = JSON_UNQUOTE(r.result_reference)
            WHERE r.member_id IS NULL OR r.admin_id IS NOT NULL OR m.id IS NULL
               OR r.result_reference IS NULL
               OR NOT CASE BINARY r.operation_type
                    WHEN 'SHORTAGE' THEN JSON_TYPE(r.result_reference) = 'INTEGER'
                         AND CAST(JSON_UNQUOTE(r.result_reference) AS SIGNED) > 0
                    WHEN 'PRACTICE' THEN JSON_TYPE(r.result_reference) = 'STRING' AND s.id IS NOT NULL
                    WHEN 'PREFERENCE' THEN JSON_TYPE(r.result_reference) = 'STRING'
                         AND BINARY JSON_UNQUOTE(r.result_reference) IN ('bookmark', 'preferences')
                    ELSE FALSE
               END
            LIMIT 1
            SQL)->fetchColumn(0);
        if ($invalidReceipt !== false) {
            throw new RuntimeException('GAP-007 stopped: invalid actor or result in operation_receipts.');
        }

        $invalidAnswer = $db->execute('SELECT 1 FROM answers a
            LEFT JOIN learning_sessions s ON (s.id,s.member_id,s.exam_version_id) =
                (a.learning_session_id,a.member_id,a.exam_version_id)
            LEFT JOIN learning_session_items i ON (i.id,i.learning_session_id,i.question_version_id) =
                (a.learning_session_item_id,a.learning_session_id,a.question_version_id)
            LEFT JOIN question_versions v ON (v.question_id,v.id) = (a.question_id,a.question_version_id)
            WHERE s.id IS NULL OR i.id IS NULL OR v.id IS NULL OR a.accepted_sequence = 0
            UNION ALL
            SELECT 1 FROM answers GROUP BY member_id, accepted_sequence HAVING COUNT(*) > 1
            LIMIT 1')->fetchColumn(0);
        if ($invalidAnswer !== false) {
            throw new RuntimeException('GAP-007 stopped: inconsistent answer references or legacy sequence.');
        }
    }

    /** Stage the deterministic mapping before dropping the old uniqueness constraint. */
    private function renumberAnswers(Connection $db): void
    {
        $this->execute('CREATE TEMPORARY TABLE gap007_answer_order (
            id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
            old_sequence BIGINT UNSIGNED NOT NULL,
            new_sequence BIGINT UNSIGNED NOT NULL UNIQUE
        ) ENGINE=InnoDB');
        try {
            $this->execute('INSERT INTO gap007_answer_order (id, old_sequence, new_sequence)
                SELECT id, accepted_sequence, ROW_NUMBER() OVER (ORDER BY member_id, accepted_sequence)
                FROM answers');
            $count = $db->execute('SELECT COUNT(*) FROM answers')->fetchColumn(0);
            $mapped = $db->execute('SELECT COUNT(*) FROM gap007_answer_order')->fetchColumn(0);
            if ((string)$count !== (string)$mapped || (float)$mapped >= PHP_INT_MAX) {
                throw new RuntimeException('GAP-007 stopped: incomplete or out-of-range answer mapping.');
            }
            if ($this->hasConstraint($db, 'answers', 'member_id_2')) {
                $this->execute('ALTER TABLE answers DROP INDEX member_id_2');
            }

            $db->transactional(static function (Connection $db): void {
                $db->execute('UPDATE answers a JOIN gap007_answer_order m ON m.id = a.id
                    SET a.accepted_sequence = m.new_sequence WHERE a.accepted_sequence = m.old_sequence');
                $unmatched = $db->execute('SELECT 1 FROM answers a
                    LEFT JOIN gap007_answer_order m ON m.id = a.id AND m.new_sequence = a.accepted_sequence
                    WHERE m.id IS NULL LIMIT 1')->fetchColumn(0);
                if ($unmatched !== false) {
                    throw new RuntimeException('GAP-007 stopped: answer mapping verification failed.');
                }
            });
        } finally {
            $this->execute('DROP TEMPORARY TABLE gap007_answer_order');
        }
    }

    /** Check a DDL checkpoint before applying it. */
    private function hasConstraint(Connection $db, string $table, string $name): bool
    {
        return $db->execute(
            'SELECT 1 FROM information_schema.table_constraints
             WHERE constraint_schema = DATABASE() AND table_name = ? AND constraint_name = ?',
            [$table, $name],
        )->fetchColumn(0) !== false;
    }

    /** Reinstate a supporting index when it was replaced by a composite index. */
    private function restoreFkIndex(Connection $db, string $table, string $column): void
    {
        $exists = $db->execute('SELECT 1 FROM information_schema.statistics
            WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?', [$table, $column])
            ->fetchColumn(0);
        if ($exists === false) {
            $this->execute("ALTER TABLE `$table` ADD INDEX `$column` (`$column`)");
        }
    }
}
