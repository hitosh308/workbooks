<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\MemberAccessController;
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
