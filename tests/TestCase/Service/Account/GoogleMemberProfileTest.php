<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Account;

use App\Poc\GoogleOidc;
use Cake\Http\Client;
use Cake\Http\Client\Response;
use Firebase\JWT\JWT;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GoogleMemberProfileTest extends TestCase
{
    /** @return array<string,array{string,bool,bool}> */
    public static function profiles(): array
    {
        return [
            'verified member email' => ['member@example.invalid', true, true],
            'unverified member email' => ['member@example.invalid', false, false],
            'invalid member email' => ['invalid', true, false],
        ];
    }

    #[DataProvider('profiles')]
    public function testMemberProfileRequiresSignedVerifiedEmail(string $email, bool $verified, bool $valid): void
    {
        $clientId = 'isolated-member.apps.googleusercontent.com';
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        $public = openssl_pkey_get_details($key);
        self::assertIsArray($public);
        $http = $this->createMock(Client::class);
        $google = new GoogleOidc($http, $clientId, 'test', 'https://example.invalid/account/login/callback');
        $transaction = $google->transaction(null);
        $token = JWT::encode([
            'iss' => GoogleOidc::ISSUER, 'aud' => $clientId, 'iat' => time() - 1, 'exp' => time() + 60,
            'sub' => 'synthetic-member', 'nonce' => $transaction['nonce'], 'email' => $email,
            'email_verified' => $verified,
        ], $key, 'RS256', 'fixture');
        $http->expects(self::once())->method('post')->with(GoogleOidc::TOKEN_URL, self::anything())
            ->willReturn($this->response(['id_token' => $token]));
        $http->expects(self::once())->method('get')->with(GoogleOidc::JWKS_URL)
            ->willReturn($this->response(['keys' => [[
                'kty' => 'RSA', 'alg' => 'RS256', 'kid' => 'fixture',
                'n' => JWT::urlsafeB64Encode($public['rsa']['n']),
                'e' => JWT::urlsafeB64Encode($public['rsa']['e']),
            ]]]));
        if (!$valid) {
            $this->expectException(RuntimeException::class);
        }
        self::assertSame(
            ['subject' => 'synthetic-member', 'email' => $email],
            $google->verify('fixture-code', $transaction, email: true),
        );
    }

    /** @param array<string,mixed> $body Simulated Google response. */
    private function response(array $body): Response
    {
        return new Response(
            ['HTTP/1.1 200 OK', 'Content-Type: application/json'],
            json_encode($body, JSON_THROW_ON_ERROR),
        );
    }
}
