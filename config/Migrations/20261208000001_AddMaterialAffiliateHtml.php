<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class AddMaterialAffiliateHtml extends BaseMigration
{
    /** Add optional official HTML without rewriting existing URL rows. */
    public function up(): void
    {
        $this->execute('ALTER TABLE material_links ADD COLUMN affiliate_html TEXT NULL AFTER affiliate_url');
    }

    /** Keep stored HTML available for forward recovery. */
    public function down(): void
    {
        if ($this->fetchRow('SELECT 1 FROM material_links WHERE affiliate_html IS NOT NULL LIMIT 1')) {
            throw new RuntimeException('Material affiliate HTML requires forward recovery.');
        }
        $this->execute('ALTER TABLE material_links DROP COLUMN affiliate_html');
    }
}
