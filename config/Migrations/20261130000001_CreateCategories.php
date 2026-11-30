<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreateCategories extends BaseMigration
{
    /**
     * Create the table and its keys.
     *
     * @return void
     */
    public function change(): void
    {
        $this->table('categories', [
            'id' => false,
            'primary_key' => 'id',
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_0900_ai_ci',
        ])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true])
            ->addColumn('code', 'string', ['limit' => 64, 'null' => false, 'collation' => 'utf8mb4_0900_bin'])
            ->addColumn('name', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('parent_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('sort_order', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('status', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('created', 'datetimefractional', ['precision' => 6, 'null' => false])
            ->addColumn('modified', 'datetimefractional', ['precision' => 6, 'null' => false])
            ->addIndex(['code'], ['unique' => true, 'name' => 'uq_categories_code'])
            ->addIndex(['parent_id', 'sort_order'], ['name' => 'ix_categories_parent_order'])
            ->addForeignKey('parent_id', 'categories', 'id', [
                'constraint' => 'fk_categories_parent',
                'delete' => 'RESTRICT',
                'update' => 'RESTRICT',
            ])
            ->create();
    }
}
