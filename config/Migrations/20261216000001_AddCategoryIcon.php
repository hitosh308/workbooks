<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class AddCategoryIcon extends BaseMigration
{
    /** Preserve existing category rows and let an unset icon use the shared default. */
    public function change(): void
    {
        $this->table('categories')->addColumn('icon_key', 'string', ['limit' => 32, 'null' => true])->update();
    }
}
