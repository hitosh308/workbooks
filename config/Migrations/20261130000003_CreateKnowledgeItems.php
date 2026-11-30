<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreateKnowledgeItems extends BaseMigration
{
    /**
     * Create the table and its keys.
     *
     * @return void
     */
    public function change(): void
    {
        $this->table('knowledge_items', [
            'id' => false,
            'primary_key' => 'id',
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_0900_ai_ci',
        ])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true])
            ->addColumn('code', 'string', ['limit' => 64, 'null' => false, 'collation' => 'utf8mb4_0900_bin'])
            ->addColumn('name', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('description', 'text', ['null' => true])
            ->addColumn('status', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('created', 'datetimefractional', ['precision' => 6, 'null' => false])
            ->addColumn('modified', 'datetimefractional', ['precision' => 6, 'null' => false])
            ->addIndex(['code'], ['unique' => true, 'name' => 'uq_knowledge_items_code'])
            ->create();
    }
}
