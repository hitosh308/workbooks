<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Dev\UiPreviewController;
use Cake\Core\Configure;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

final class UiPreviewControllerTest extends TestCase
{
    use IntegrationTestTrait;

    private const PREVIEW = '/_dev/ui/';

    /**
     * @var array
     */
    private array $originalServer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalServer = $_SERVER;
        $_SERVER['APP_ENV'] = 'development';
        $_SERVER['UI_PREVIEW_ENABLED'] = '1';
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->originalServer;
        parent::tearDown();
    }

    public function testStandardLayout(): void
    {
        $this->get(self::PREVIEW . 'standard');
        $this->assertResponseOk();
        $this->assertHeader('X-Robots-Tag', 'noindex');
        $this->assertHeader('Cache-Control', 'no-store');
        $this->assertResponseContains('パンくずリスト');
        $this->assertResponseContains('ui-bottom-nav');
        // The header and mobile navigation both provide the catalog link.
        $this->assertSame(2, substr_count((string)$this->_response->getBody(), 'href="/certifications"'));
        $this->assertResponseNotContains('管理コンソール');
    }

    public function testExerciseLayoutDoesNotDiscloseAnswerOrAdvertising(): void
    {
        $this->get(self::PREVIEW . 'exercise');
        $this->assertResponseOk();
        $this->assertResponseContains('第3問 / 10問');
        $this->assertResponseContains('自信度（任意）');
        $this->assertResponseContains('data-dialog="finish"');
        $this->assertResponseNotContains('ui-bottom-nav');
        $this->assertResponseNotContains('購入は任意');
        $this->assertResponseNotContains('正解');
        $this->assertResponseNotContains('根拠資料');
    }

    public function testAdminLayoutIsSeparate(): void
    {
        $this->get(self::PREVIEW . 'admin');
        $this->assertResponseOk();
        $this->assertResponseContains('管理コンソール');
        $this->assertResponseContains('管理者アカウント管理');
        $this->assertResponseNotContains('ui-bottom-nav');
        $this->get('/admin');
        $this->assertResponseCode(403);
        $this->assertHeader('Cache-Control', 'private, no-store');
    }

    public function testComponentsAndPagination(): void
    {
        $this->get(self::PREVIEW . 'components?page=2');
        $this->assertResponseOk();
        foreach (
            [
            '正解', '不正解', '未回答', '除外', '未測定', '>0%</dd>', '2 / 2ページ',
            '該当するデータがありません', 'sponsored noopener noreferrer', '購入は任意',
            'name="_csrfToken"', 'for="category"', 'name="sample_multiple[]"',
            ] as $content
        ) {
            $this->assertResponseContains($content);
        }
    }

    public function testPostRequiresCsrfToken(): void
    {
        $this->post(self::PREVIEW . 'components', ['name' => '資格']);
        $this->assertResponseCode(403);
    }

    public function testValidationAndEscaping(): void
    {
        $this->enableCsrfToken();
        $markup = '<script>alert(1)</script>';
        $this->post(self::PREVIEW . 'components', ['name' => '', 'note' => $markup]);
        $this->assertResponseCode(422);
        $this->assertResponseContains('aria-describedby="name-error"');
        $this->assertResponseContains('aria-invalid="true"');
        $this->assertResponseContains('id="name-error"');
        $this->assertResponseContains('資格名を入力してください。');
        $this->assertResponseContains('&lt;script&gt;alert(1)&lt;/script&gt;');
        $this->assertResponseNotContains($markup);
    }

    public function testPostRedirectsAndFlashes(): void
    {
        $this->enableCsrfToken();
        $this->post(self::PREVIEW . 'components', ['name' => '資格']);
        $this->assertResponseCode(303);
        $this->assertRedirect(self::PREVIEW . 'components');
        $this->assertSession('サンプルフォームを確認しました。', 'Flash.flash.0.message');
    }

    public function testAllErrorPagesRetainStatusWithoutExceptionDetails(): void
    {
        Configure::write('debug', true);
        foreach (UiPreviewController::ERROR_CODES as $code) {
            $this->get(self::PREVIEW . $code);
            $this->assertResponseCode($code);
            $this->assertHeader('Cache-Control', 'no-store');
            $this->assertResponseContains('HTTP ' . $code);
            $this->assertResponseContains('ホームへ戻る');
            $this->assertResponseNotContains('Preview exception');
            $this->assertResponseNotContains('stack-frames');
            $this->assertResponseNotContains('UiPreviewController.php');
        }
    }

    public function testPreviewRequiresDevelopmentAndExplicitFlag(): void
    {
        $this->get(self::PREVIEW . 'components');
        $this->assertResponseOk();
        unset($_SERVER['UI_PREVIEW_ENABLED']);
        $this->get(self::PREVIEW . 'components');
        $this->assertResponseCode(404);
        $_SERVER['UI_PREVIEW_ENABLED'] = '1';
        foreach (['production', 'staging', ''] as $environment) {
            $_SERVER['APP_ENV'] = $environment;
            foreach (['standard', 'exercise', 'admin', 'components', '500'] as $screen) {
                $this->get(self::PREVIEW . $screen);
                $this->assertResponseCode(404);
            }
        }
        foreach (['/ui-preview/index/admin', '/dev/ui-preview/index/admin'] as $path) {
            $this->get($path);
            $this->assertResponseCode(404);
        }
    }
}
