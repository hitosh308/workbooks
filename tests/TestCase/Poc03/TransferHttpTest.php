<?php
declare(strict_types=1);

namespace App\Test\TestCase\Poc03;

use App\Poc03\Sandbox;
use Cake\Core\Configure;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use PDO;

final class TransferHttpTest extends TestCase
{
    use IntegrationTestTrait;

    private const URL = 'https://localhost/poc03/transfer';
    private array $environment = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['APP_ENV' => 'poc03-isolated', 'POC03_ENABLED' => '1', 'DEBUG' => '0'] as $key => $value) {
            $this->environment[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        Configure::write('debug', false);
        Configure::write('App.fullBaseUrl', 'https://localhost');
        $this->configRequest(['environment' => ['HTTPS' => 'on']]);
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        parent::tearDown();
    }

    public function testMissingCsrfRejectsPost(): void
    {
        $this->post(self::URL, ['operation' => 'migrate', 'consent' => 'yes']);
        $this->assertResponseCode(403);
    }

    public function testSignedCsrfStillRequiresServerAuthentication(): void
    {
        $this->enableCsrfToken('__Host-poc03-csrf');
        $this->post(self::URL, ['operation' => 'migrate', 'consent' => 'yes', 'member_id' => 'sample-b']);
        $this->assertResponseCode(401);
    }

    public function testSkipLeavesPreviewAvailable(): void
    {
        $this->enableCsrfToken('__Host-poc03-csrf');
        $this->session(['Poc03' => [
            'member' => 'sample-a',
            'guest' => 'test',
            'preview' => ['id' => 'test', 'digest' => 'test', 'counts' => ['answer' => 2]],
        ]]);
        $this->post(self::URL, ['operation' => 'skip']);
        $this->assertResponseOk();
        $this->assertResponseContains('移行対象 2 件');
        $this->assertSession('test', 'Poc03.preview.id');
    }

    public function testMysqlWebFlowUsesSessionMemberAndRequiresConsent(): void
    {
        if (getenv('POC03_TEST_MYSQL') !== '1') {
            self::markTestSkipped('Requires isolated MySQL');
        }
        $this->enableCsrfToken('__Host-poc03-csrf');
        $this->post(self::URL, ['operation' => 'fixture']);
        $this->assertResponseOk();
        $guest = $_SESSION['Poc03']['guest'] ?? null;
        self::assertIsString($guest);
        $this->session(['Poc03' => ['guest' => $guest]]);
        $this->post(self::URL, ['operation' => 'login', 'member_id' => 'outside-fixtures']);
        $this->assertResponseOk();
        $member = $_SESSION['Poc03']['member'] ?? null;
        self::assertContains($member, ['sample-a', 'sample-b']);
        $this->session(['Poc03' => ['guest' => $guest, 'member' => $member]]);
        $this->post(self::URL, ['operation' => 'preview']);
        $this->assertResponseOk();
        $this->assertResponseContains('移行対象 6 件');
        $preview = $_SESSION['Poc03']['preview'] ?? null;
        $request = [
            'operation' => 'migrate',
            'transfer_id' => $preview['id'],
            'digest' => $preview['digest'],
            'member_id' => 'outside-fixtures',
        ];
        $this->post(self::URL, $request);
        $this->assertResponseCode(422);
        $this->post(self::URL, $request + ['consent' => 'yes']);
        $this->assertResponseOk();
        $this->assertResponseContains('移行結果を確認しました。');
        $db = Sandbox::mysql();
        $statement = $db->prepare('SELECT member_id, records FROM poc03_guests WHERE id = ?');
        $statement->execute([$guest]);
        self::assertSame(['member_id' => $member, 'records' => '[]'], $statement->fetch(PDO::FETCH_ASSOC));
    }

    public function testDisabledInNormalEnvironment(): void
    {
        putenv('APP_ENV=development');
        $this->get(self::URL);
        $this->assertResponseCode(404);
        putenv('APP_ENV=production');
        $this->get(self::URL);
        $this->assertResponseCode(503);
    }
}
