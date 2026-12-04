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
use UnexpectedValueException;

final class WithdrawalOidcTest extends TestCase
{
    public static function claims(): array
    {
        return [
            'signed fresh proof and DB time' => [['auth_time' => 1001], 1299, 'accepted'],
            'missing time' => [[], 1299, 'freshness-unavailable'],
            'string time' => [['auth_time' => '1001'], 1299, 'freshness-unavailable'],
            'fractional time' => [['auth_time' => 1001.5], 1299, 'freshness-unavailable'],
            'same second' => [['auth_time' => 1000], 1299, 'freshness-unavailable'],
            'before start' => [['auth_time' => 999], 1299, 'freshness-unavailable'],
            'future' => [['auth_time' => 1300], 1299, 'freshness-unavailable'],
            'after issuance' => [['auth_time' => 1002], 1299, 'freshness-unavailable'],
            'deadline reached' => [['auth_time' => 1001], 1300, 'freshness-unavailable'],
            'different subject' => [['auth_time' => 1001, 'sub' => 'other'], 1299, 'different-account'],
            'wrong issuer' => [['auth_time' => 1001, 'iss' => 'https://example.test'], 1299, 'invalid-claims'],
            'wrong audience' => [['auth_time' => 1001, 'aud' => 'other-client'], 1299, 'invalid-claims'],
            'wrong authorized party' => [['auth_time' => 1001, 'azp' => 'other-client'], 1299, 'invalid-claims'],
            'wrong nonce' => [['auth_time' => 1001, 'nonce' => 'other-nonce'], 1299, 'invalid-claims'],
            'JWT expires on DB clock' => [['auth_time' => 1001, 'exp' => 1299], 1299, 'invalid-jwt'],
            'JWT not yet valid on DB clock' => [['auth_time' => 1001, 'nbf' => 1300], 1299, 'invalid-jwt'],
        ];
    }

    #[DataProvider('claims')]
    public function testSignedWithdrawalClaims(array $overrides, int $now, string $expected): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $rsa = openssl_pkey_get_details($key)['rsa'];
        $token = JWT::encode($overrides + [
            'iss' => GoogleOidc::ISSUER,
            'aud' => 'test-client',
            'sub' => 'test-subject',
            'nonce' => 'test-nonce',
            'iat' => 1001,
            'exp' => 1500,
        ], $key, 'RS256', 'test');
        $jwks = ['keys' => [[
            'kid' => 'test', 'kty' => 'RSA', 'alg' => 'RS256',
            'n' => JWT::urlsafeB64Encode($rsa['n']),
            'e' => JWT::urlsafeB64Encode($rsa['e']),
        ]]];
        $http = $this->createMock(Client::class);
        $http->expects(self::once())->method('post')->with(
            GoogleOidc::TOKEN_URL,
            self::callback(static fn(array $form): bool => $form['code_verifier'] === 'test-verifier'),
        )->willReturn(new Response(['HTTP/1.1 200 OK', 'Content-Type: application/json'], json_encode(['id_token' => $token])));
        $http->expects(self::once())->method('get')->with(GoogleOidc::JWKS_URL)
            ->willReturn(new Response(['HTTP/1.1 200 OK', 'Content-Type: application/json'], json_encode($jwks)));
        $oidc = new GoogleOidc($http, 'test-client', 'dummy', 'https://example.test/account/login/callback');
        $timestamp = JWT::$timestamp;
        $leeway = JWT::$leeway;
        try {
            $result = $oidc->verify('test-code', [
                'nonce' => 'test-nonce', 'verifier' => 'test-verifier',
                'subject' => 'test-subject', 'startedAt' => 1000,
            ], withdrawalClock: static fn(): int => $now);
            if ($expected === 'accepted') {
                self::assertSame([
                    'subject' => 'test-subject', 'authenticatedAt' => 1001,
                    'issuedAt' => 1001, 'verifiedAt' => $now,
                ], $result);
            } else {
                self::assertSame(['error' => $expected], $result);
            }
        } catch (UnexpectedValueException) {
            self::assertSame('invalid-jwt', $expected);
        } catch (RuntimeException $error) {
            self::assertSame('invalid-claims', $expected);
            self::assertSame('Invalid ID token claims', $error->getMessage());
        } finally {
            self::assertSame($timestamp, JWT::$timestamp);
            self::assertSame($leeway, JWT::$leeway);
        }
    }
}
