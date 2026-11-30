<?php
declare(strict_types=1);

namespace App\Test\TestCase;

use Cake\Database\Connection;
use Cake\Database\Driver\Sqlite;
use Cake\Datasource\ConnectionManager;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

final class DevelopmentEnvironmentTest extends TestCase
{
    use IntegrationTestTrait;

    public function testDefaultConnectionUsesInMemoryTestDatabase(): void
    {
        self::assertSame(['test'], ConnectionManager::configured());

        $connection = ConnectionManager::get('test');
        self::assertSame($connection, ConnectionManager::get('default'));
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(Sqlite::class, $connection->getDriver());
        self::assertSame(':memory:', $connection->config()['database']);
        self::assertSame(1, (int)$connection->execute('SELECT 1')->fetchColumn(0));
    }

    public function testProductionDisablesGoogleVerificationRouteEvenWithFlagEnabled(): void
    {
        $original = $_SERVER;
        try {
            $_SERVER['APP_ENV'] = 'production';
            $_SERVER['POC_GOOGLE_OIDC_ENABLED'] = '1';
            $this->get('/poc/google-oidc');
            $this->assertResponseCode(404);
        } finally {
            $_SERVER = $original;
        }
    }
}
