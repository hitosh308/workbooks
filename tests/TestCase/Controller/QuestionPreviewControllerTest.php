<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

final class QuestionPreviewControllerTest extends TestCase
{
    use IntegrationTestTrait;

    private const PREVIEW = '/_dev/questions/';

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
        unset($_SERVER['DEV007_VIDEO_ENABLED']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->originalServer;
        parent::tearDown();
    }

    public function testBeforeAnswerHasNoHiddenExplanation(): void
    {
        $this->get(self::PREVIEW . 'single?confirmed=1&version_id=1');
        $this->assertResponseOk();
        $this->assertHeader('Cache-Control', 'no-store, private');
        $this->assertResponseContains('name="_csrfToken"');
        $this->assertResponseContains('name="selected"');
        $this->assertResponseContains('dev007-diagram.png');
        $this->assertResponseContains('<table>');
        $this->assertResponseContains('data-math="inline"');
        $this->assertNoExplanation();
        $this->get('/questions/1/explanation');
        $this->assertResponseCode(404);
    }

    public function testInvalidInputAndSaveFailureNeverRevealExplanation(): void
    {
        $this->enableCsrfToken();
        $this->post(self::PREVIEW . 'fixed', ['selected' => ['21']]);
        $this->assertResponseCode(422);
        $this->assertResponseContains('選択肢を2件選んでください。');
        $this->assertNoExplanation();

        $this->post(self::PREVIEW . 'save-failure', ['selected' => '51']);
        $this->assertResponseCode(503);
        $this->assertResponseContains('模擬保存に失敗しました。');
        $this->assertNoExplanation();
        $this->get(self::PREVIEW . 'save-failure');
        $this->assertResponseOk();
        $this->assertNoExplanation();
    }

    public function testExplanationUsesSavedAnswerAndSameOrder(): void
    {
        $this->session(['Dev007' => ['single' => ['order' => [13, 11, 12]]]]);
        $this->enableCsrfToken();
        $this->post(self::PREVIEW . 'single', ['selected' => '13', 'confidence' => 'HIGH']);
        $this->assertResponseOk();
        foreach (['不正解', '選択肢別の解説', '根拠資料', '検証日未登録', 'dev007-pair.png', '外部動画は無効'] as $text) {
            $this->assertResponseContains($text);
        }
        $this->assertSession([13, 11, 12], 'Dev007.single.order');
        $this->assertSession([13], 'Dev007.single.answer.selected');
        $this->assertResponseNotContains('name="confidence"');
        $this->assertResponseNotContains('youtube-nocookie');
        $this->session(['Dev007' => ['single' => [
            'order' => [13, 11, 12],
            'answer' => [
                'exam_id' => 1, 'inclusion_id' => 1, 'version_id' => 1,
                'selected' => [13], 'correct' => false, 'confidence' => 'HIGH',
            ],
        ]]]);
        $this->post(self::PREVIEW . 'single', ['selected' => '11', 'confidence' => 'LOW']);
        $this->assertResponseOk();
        $this->assertResponseContains('不正解');
        $this->assertSession([13], 'Dev007.single.answer.selected');
        $this->assertSession('HIGH', 'Dev007.single.answer.confidence');
    }

    public function testUnsubmittedTestAndOtherSessionCannotReadExplanation(): void
    {
        $this->enableCsrfToken();
        $this->post(self::PREVIEW . 'unsubmitted', ['selected' => '61']);
        $this->assertResponseOk();
        $this->assertResponseContains('提出前です。');
        $this->assertNoExplanation();
        $this->get(self::PREVIEW . 'unsubmitted?submitted=1');
        $this->assertResponseOk();
        $this->assertNoExplanation();
        $this->session([]);
        $this->get(self::PREVIEW . 'true-false');
        $this->assertResponseOk();
        $this->assertNoExplanation();
    }

    public function testPreviewRequiresEnvironmentAndCsrf(): void
    {
        $this->post(self::PREVIEW . 'single', ['selected' => '11']);
        $this->assertResponseCode(403);
        $this->assertNoExplanation();
        foreach (['production', 'staging', ''] as $environment) {
            $_SERVER['APP_ENV'] = $environment;
            $this->get(self::PREVIEW . 'single');
            $this->assertResponseCode(404);
        }
        $_SERVER['APP_ENV'] = 'development';
        unset($_SERVER['UI_PREVIEW_ENABLED']);
        $this->get(self::PREVIEW . 'single');
        $this->assertResponseCode(404);
    }

    private function assertNoExplanation(): void
    {
        foreach (['選択肢別の解説', '根拠資料', 'dev007-pair.png', 'youtube-nocookie', 'is_correct'] as $text) {
            $this->assertResponseNotContains($text);
        }
    }
}
