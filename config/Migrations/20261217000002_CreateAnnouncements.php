<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreateAnnouncements extends BaseMigration
{
    /** Add public notices with no dependency on member data. */
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS announcements (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                category ENUM('catalog','features','maintenance','other') NOT NULL,
                title VARCHAR(160) NOT NULL,
                body TEXT NOT NULL,
                starts_at DATETIME NULL,
                ends_at DATETIME NULL,
                related_url VARCHAR(2048) NULL,
                status ENUM('DRAFT','PUBLISHED','STOPPED') NOT NULL,
                modified DATETIME(6) NOT NULL,
                KEY ix_announcements_public (status, starts_at, id),
                CONSTRAINT ck_announcements_start CHECK (status='DRAFT' OR starts_at IS NOT NULL),
                CONSTRAINT ck_announcements_period CHECK (ends_at IS NULL OR starts_at IS NULL OR ends_at>starts_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);
    }

    /** Preserve announcements during recovery. */
    public function down(): void
    {
        throw new RuntimeException('Announcements require forward recovery.');
    }
}
