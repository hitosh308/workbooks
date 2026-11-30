<?php
declare(strict_types=1);

use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Migrations\BaseSeed;

final class DevelopmentMastersSeed extends BaseSeed
{
    /**
     * Insert sample rows into the isolated development database.
     *
     * @return void
     */
    public function run(): void
    {
        $connection = $this->getAdapter()->getConnection();
        if (
            getenv('APP_ENV') !== 'dev004-isolated'
            || !$connection->getDriver() instanceof Mysql
            || $connection->config()['database'] !== 'dev004_sandbox'
            || empty($connection->config()['unix_socket'])
        ) {
            throw new RuntimeException('This seed requires the isolated DEV-004 MySQL database.');
        }

        $connection->transactional(static function (Connection $connection): void {
            $common = [
                'status' => 'DRAFT',
                'created' => '2026-11-30 00:00:00.000000',
                'modified' => '2026-11-30 00:00:00.000000',
            ];
            $connection->insert('categories', $common + [
                'code' => 'dev004-example-category',
                'name' => '検証専用の架空カテゴリ',
            ]);
            $connection->insert('knowledge_items', $common + [
                'code' => 'dev004-example-knowledge',
                'name' => '検証専用の架空知識項目',
            ]);
            $connection->insert('sources', $common + [
                'code' => 'dev004-example-source',
                'title' => '検証専用の架空根拠資料',
                'source_type' => 'DOCUMENT',
                'publisher' => '架空の発行元',
                'url' => 'https://example.invalid/dev004',
            ]);
        });
    }
}
