<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\MemberAccessController;
use App\Service\Practice\GuestStore;
use Cake\Http\Middleware\CsrfProtectionMiddleware;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class MemberAccessControllerTest extends TestCase
{
    use IntegrationTestTrait;

    public function testLoginRemainsAvailableToGuestsWhenGoogleIsUnconfigured(): void
    {
        $client = $_SERVER['MEMBER_GOOGLE_CLIENT_ID'] ?? null;
        $_SERVER['MEMBER_GOOGLE_CLIENT_ID'] = '';
        try {
            $this->get('http://localhost/account/login');
            $this->assertResponseOk();
            $this->assertResponseContains('ゲストで学習を続ける');
            $this->assertResponseNotContains('google-sign-in');
            $this->assertHeader('Cache-Control', 'private, no-store');
            $this->assertHeader('Referrer-Policy', 'no-referrer');
        } finally {
            if ($client === null) {
                unset($_SERVER['MEMBER_GOOGLE_CLIENT_ID']);
            } else {
                $_SERVER['MEMBER_GOOGLE_CLIENT_ID'] = $client;
            }
        }
    }

    public function testFallbackRouteCannotExposeOAuthCallback(): void
    {
        $this->get('http://localhost/member-access/callback');
        $this->assertResponseCode(404);
    }

    #[DataProvider('privateAccountPages')]
    public function testGuestCannotReadAccountPages(string $path): void
    {
        $this->get('http://localhost' . $path);
        $this->assertResponseCode(401);
        $this->assertHeader('Cache-Control', 'private, no-store');
        $this->assertHeader('X-Robots-Tag', 'noindex');
    }

    public static function privateAccountPages(): array
    {
        return [['/account/settings'], ['/account/withdrawal']];
    }

    public function testGuestCanRefuseAnalyticsWithoutCreatingLearningSession(): void
    {
        $csrf = new CsrfProtectionMiddleware();
        $token = $csrf->createToken();
        $this->cookie('csrfToken', $token);
        $this->configRequest(['headers' => [
            'Content-Type' => 'application/json',
            'X-Actor-Context' => GuestStore::actor(null),
            'X-CSRF-Token' => $csrf->saltToken($token),
        ]]);
        $operation = 'c2d2f9e5-461f-432b-abb0-c73906511d14';
        $this->put('http://localhost/api/v1/analytics-consent', json_encode([
            'operation_id' => $operation, 'analytics_enabled' => false,
        ], JSON_THROW_ON_ERROR));
        $this->assertResponseOk();
        $this->assertResponseEquals('{"data":{"operation_id":"' . $operation . '","saved":true}}');
        $this->assertCookie('0', 'cw_analytics_consent');
        $this->assertCookieNotSet(GuestStore::COOKIE);
        $this->assertHeader('Cache-Control', 'private, no-store');
    }

    #[DataProvider('returnTargets')]
    public function testOnlyPublicCatalogPathsAreReturnTargets(mixed $target, string $expected): void
    {
        self::assertSame($expected, MemberAccessController::returnPath($target));
    }

    public static function returnTargets(): array
    {
        return [
            ['/', '/'],
            ['/certifications/sample-ai/2026', '/certifications/sample-ai/2026'],
            ['/categories/ai', '/categories/ai'],
            ['https://example.invalid', '/'],
            ['//example.invalid', '/'],
            ['/\\example.invalid', '/'],
            ['/certifications/%2fexample.invalid', '/'],
            ['/certifications?return_to=//example.invalid', '/'],
            ['/account/login', '/'],
            ['/practice/not-public', '/'],
            [['/certifications'], '/'],
        ];
    }
}
