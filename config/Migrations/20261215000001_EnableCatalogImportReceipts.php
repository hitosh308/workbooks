<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class EnableCatalogImportReceipts extends BaseMigration
{
    /** Let the existing catalog batch record receive integrated imports and protect UUID case variants. */
    public function up(): void
    {
        $this->execute(<<<'SQL'
            ALTER TABLE catalog_import_batches
                MODIFY request_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
                DROP CHECK ck_catalog_import_batches_format,
                ADD CONSTRAINT ck_catalog_import_batches_format_v2 CHECK (
                    CAST(format AS BINARY) IN (
                        'certification-presentation-1','certification-materials-1','certification-catalog-1'
                    )
                )
            SQL);
    }

    /** A downgrade would discard the ability to retain integrated import receipts. */
    public function down(): void
    {
        throw new RuntimeException('Integrated catalog receipts require forward recovery.');
    }
}
