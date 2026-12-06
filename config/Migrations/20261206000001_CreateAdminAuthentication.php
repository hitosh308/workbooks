<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreateAdminAuthentication extends BaseMigration
{
    /** Run offline. No earlier feature could legitimately create an administrator receipt. */
    public function up(): void
    {
        if ($this->fetchRow('SELECT id FROM operation_receipts WHERE admin_id IS NOT NULL LIMIT 1')) {
            throw new RuntimeException('Review existing administrator receipts before migration.');
        }
        if ($this->hasTable('admins') && $this->fetchRow('SELECT id FROM admins LIMIT 1')) {
            throw new RuntimeException('Review existing administrator identities before migration.');
        }
        $this->execute("CREATE TABLE IF NOT EXISTS admins (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            login_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
            password_hash VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            role VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(role IN ('OWNER','ADMIN')),
            status VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                CHECK(status IN ('PENDING','ACTIVE','LOCKED','DISABLED')),
            password_changed_at DATETIME(6), temporary_password_expires_at DATETIME(6), locked_until DATETIME(6),
            created DATETIME(6) NOT NULL, modified DATETIME(6) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->execute('CREATE TABLE IF NOT EXISTS admin_sessions (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, admin_id BIGINT UNSIGNED NOT NULL,
            token_hash BINARY(32) NOT NULL UNIQUE, authenticated_at DATETIME(6) NOT NULL,
            last_accessed_at DATETIME(6) NOT NULL, expires_at DATETIME(6) NOT NULL, revoked_at DATETIME(6),
            created DATETIME(6) NOT NULL, modified DATETIME(6) NOT NULL,
            INDEX(admin_id,revoked_at), FOREIGN KEY(admin_id) REFERENCES admins(id)
        ) ENGINE=InnoDB');
        $this->execute('CREATE TABLE IF NOT EXISTS admin_audit_logs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, admin_id BIGINT UNSIGNED, action VARCHAR(32) NOT NULL,
            target_type VARCHAR(32), target_id BIGINT UNSIGNED, result VARCHAR(32) NOT NULL, details JSON,
            created DATETIME(6) NOT NULL, INDEX(admin_id,created), INDEX(target_type,target_id,created),
            FOREIGN KEY(admin_id) REFERENCES admins(id)
        ) ENGINE=InnoDB');
        if (!$this->table('operation_receipts')->hasForeignKey('admin_id', 'fk_receipts_admin')) {
            $this->execute('ALTER TABLE operation_receipts ADD CONSTRAINT fk_receipts_admin
                FOREIGN KEY(admin_id) REFERENCES admins(id)');
        }
    }

    /** Preserve administrator identities and audit evidence. */
    public function down(): void
    {
        throw new RuntimeException('Administrator authentication requires forward recovery.');
    }
}
