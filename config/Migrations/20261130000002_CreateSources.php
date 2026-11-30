<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreateSources extends BaseMigration
{
    /**
     * Create the table and its keys.
     *
     * @return void
     */
    public function change(): void
    {
        $this->table('sources', [
            'id' => false,
            'primary_key' => 'id',
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_0900_ai_ci',
        ])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true])
            ->addColumn('code', 'string', ['limit' => 64, 'null' => false, 'collation' => 'utf8mb4_0900_bin'])
            ->addColumn('title', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('source_type', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('publisher', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('url', 'string', ['limit' => 2048, 'null' => false])
            ->addColumn('edition', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('published_at', 'date', ['null' => true])
            ->addColumn('checked_at', 'datetimefractional', ['precision' => 6, 'null' => true])
            ->addColumn('status', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('notes', 'text', ['null' => true])
            ->addColumn('created', 'datetimefractional', ['precision' => 6, 'null' => false])
            ->addColumn('modified', 'datetimefractional', ['precision' => 6, 'null' => false])
            ->addIndex(['code'], ['unique' => true, 'name' => 'uq_sources_code'])
            ->create();
    }
}
