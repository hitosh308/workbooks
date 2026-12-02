<?php
declare(strict_types=1);

use Cake\Utility\Text;
use Migrations\BaseMigration;

final class AlignMemberAuthentication extends BaseMigration
{
    private const SESSION_TIMES = 'authenticated_at <= last_accessed_at
        AND last_accessed_at < expires_at
        AND expires_at = authenticated_at + INTERVAL 30 DAY
        AND (revoked_at IS NULL OR revoked_at >= last_accessed_at)';

    /** Apply with registration and member writes paused. MySQL commits each ALTER separately. */
    public function up(): void
    {
        $db = $this->getAdapter()->getConnection();
        $columns = $db->execute("SELECT column_name FROM information_schema.columns
            WHERE table_schema=DATABASE() AND table_name='members' AND column_name='incarnation_uuid'")->fetchColumn(0);
        $invalid = $db->execute("SELECT id FROM members
            WHERE BINARY status NOT IN ('ACTIVE','SUSPENDED','WITHDRAWN') LIMIT 1")->fetchColumn(0);
        $badTimes = $db->execute('SELECT id FROM member_sessions WHERE NOT (' . self::SESSION_TIMES . ') LIMIT 1')
            ->fetchColumn(0);
        $foreignKeys = $db->execute("SELECT table_name, referenced_table_name, column_name, referenced_column_name,
                delete_rule, update_rule
            FROM information_schema.key_column_usage
            JOIN information_schema.referential_constraints
                USING (constraint_schema, constraint_name, table_name, referenced_table_name)
            WHERE constraint_schema=DATABASE()
                AND table_name IN ('members','member_sessions','member_consents','policy_versions')
            ORDER BY table_name, column_name")->fetchAll('num');
        $expectedKeys = [
            ['member_consents', 'members', 'member_id', 'id', 'NO ACTION', 'NO ACTION'],
            ['member_consents', 'policy_versions', 'policy_version_id', 'id', 'NO ACTION', 'NO ACTION'],
            ['member_sessions', 'members', 'member_id', 'id', 'NO ACTION', 'NO ACTION'],
        ];
        $orphans = $db->execute('SELECT 1 FROM member_sessions s LEFT JOIN members m ON m.id=s.member_id
                WHERE m.id IS NULL
            UNION ALL
            SELECT 1 FROM member_consents c LEFT JOIN members m ON m.id=c.member_id
                LEFT JOIN policy_versions p ON p.id=c.policy_version_id
                WHERE m.id IS NULL OR p.id IS NULL LIMIT 1')->fetchColumn(0);
        if ($invalid !== false || $badTimes !== false || $foreignKeys !== $expectedKeys || $orphans !== false) {
            throw new RuntimeException('Authentication migration stopped: verify status, dates and foreign keys.');
        }

        if ($columns === false) {
            $this->execute(
                'ALTER TABLE members ADD incarnation_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL',
            );
        }
        while (
            $ids = $db->execute('SELECT id FROM members WHERE incarnation_uuid IS NULL ORDER BY id LIMIT 500')
            ->fetchAll('num')
        ) {
            $db->transactional(static function () use ($db, $ids): void {
                foreach ($ids as [$id]) {
                    $db->execute(
                        'UPDATE members SET incarnation_uuid=? WHERE id=? AND incarnation_uuid IS NULL',
                        [Text::uuid(), $id],
                    );
                }
            });
        }
        $invalidUuid = $db->execute("SELECT 1 FROM members
            WHERE incarnation_uuid IS NULL
                OR NOT REGEXP_LIKE(incarnation_uuid, '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$','c')
            UNION ALL SELECT 1 FROM members GROUP BY incarnation_uuid HAVING COUNT(*) > 1 LIMIT 1")->fetchColumn(0);
        if ($invalidUuid !== false) {
            throw new RuntimeException('Authentication migration stopped: invalid or duplicate registration UUID.');
        }

        if ($this->hasConstraint('members', 'chk_members_status') === false) {
            $this->execute("ALTER TABLE members
                MODIFY incarnation_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                ADD CONSTRAINT uq_members_incarnation_uuid UNIQUE (incarnation_uuid),
                ADD CONSTRAINT chk_members_status CHECK (BINARY status IN ('ACTIVE','SUSPENDED','WITHDRAWN'))");
        }
        if ($this->hasConstraint('member_sessions', 'chk_member_sessions_times') === false) {
            $this->execute('ALTER TABLE member_sessions
                ADD INDEX idx_member_sessions_revoked (member_id, revoked_at),
                ADD INDEX idx_member_sessions_expires (expires_at),
                ADD CONSTRAINT chk_member_sessions_times CHECK (' . self::SESSION_TIMES . ')');
        }
    }

    /** This removes registration UUIDs. Recover operational registration UUIDs from backup. */
    public function down(): void
    {
        if ($this->hasConstraint('member_sessions', 'chk_member_sessions_times')) {
            $this->execute('ALTER TABLE member_sessions
                DROP CHECK chk_member_sessions_times,
                DROP INDEX idx_member_sessions_revoked, DROP INDEX idx_member_sessions_expires');
        }
        if ($this->hasConstraint('members', 'chk_members_status')) {
            $this->execute('ALTER TABLE members DROP CHECK chk_members_status, DROP COLUMN incarnation_uuid');
        }
    }

    /** Read the migration marker installed in the same ALTER as each set of changes. */
    private function hasConstraint(string $table, string $name): bool
    {
        return $this->getAdapter()->getConnection()->execute(
            'SELECT 1 FROM information_schema.table_constraints
             WHERE constraint_schema=DATABASE() AND table_name=? AND constraint_name=?',
            [$table, $name],
        )->fetchColumn(0) !== false;
    }
}
