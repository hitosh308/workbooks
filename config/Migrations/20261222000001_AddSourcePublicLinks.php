<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class AddSourcePublicLinks extends BaseMigration
{
    /** Existing source references start with no public link. */
    public function change(): void
    {
        $this->table('sources')
            ->addColumn('public_url', 'string', ['limit' => 2048, 'null' => true])
            ->addColumn('link_conditions', 'string', ['limit' => 2000, 'null' => true])
            ->addColumn('link_basis', 'string', ['limit' => 2000, 'null' => true])
            ->update();
    }
}
