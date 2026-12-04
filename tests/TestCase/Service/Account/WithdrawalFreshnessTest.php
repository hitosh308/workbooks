<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Account;

use App\Poc\GoogleOidc;
use App\Service\Account\WithdrawalFreshness;
use Cake\Http\Client;
use PHPUnit\Framework\TestCase;

final class WithdrawalFreshnessTest extends TestCase
{
    public function testCallbackAtRequestAndAuthenticationBoundaries(): void
    {
        self::assertTrue(WithdrawalFreshness::callback(1000, 1001, 1001, 1299));
        self::assertFalse(WithdrawalFreshness::callback(1000, 1001, 1001, 1300));
        self::assertFalse(WithdrawalFreshness::callback(1000, 1000, 1001, 1001));
        self::assertFalse(WithdrawalFreshness::callback(1000, 999, 1001, 1001));
        self::assertFalse(WithdrawalFreshness::callback(1000, 1002, 1002, 1001));
        self::assertFalse(WithdrawalFreshness::callback(1000, 1002, 1001, 1002));
        self::assertFalse(WithdrawalFreshness::callback(1000, 0, 1001, 1001));
    }

    public function testConfirmationUsesEarliestDeadline(): void
    {
        self::assertTrue(WithdrawalFreshness::confirmation(1000, 1400, 1299));
        self::assertFalse(WithdrawalFreshness::confirmation(1000, 1400, 1300));
        self::assertTrue(WithdrawalFreshness::confirmation(1000, 1100, 1099));
        self::assertFalse(WithdrawalFreshness::confirmation(1000, 1100, 1100));
        self::assertFalse(WithdrawalFreshness::confirmation(1000, 1100, 999));
    }

    public function testWithdrawalAuthorizationRequest(): void
    {
        $callback = 'https://example.test/account/login/callback';
        $oidc = new GoogleOidc(new Client(), 'synthetic-client', 'dummy', $callback);
        $transaction = $oidc->transaction('synthetic-subject');
        parse_str((string)parse_url($oidc->authorizationUrl($transaction, withdrawal: true), PHP_URL_QUERY), $query);
        self::assertSame('synthetic-client', $query['client_id']);
        self::assertSame($callback, $query['redirect_uri']);
        self::assertSame('code', $query['response_type']);
        self::assertSame('openid', $query['scope']);
        self::assertSame($transaction['state'], $query['state']);
        self::assertSame($transaction['nonce'], $query['nonce']);
        self::assertSame('S256', $query['code_challenge_method']);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $transaction['verifier'], true)), '+/', '-_'), '=');
        self::assertSame($challenge, $query['code_challenge']);
        self::assertSame('{"id_token":{"auth_time":{"essential":true}}}', $query['claims']);
        self::assertArrayNotHasKey('max_age', $query);
        self::assertArrayNotHasKey('prompt', $query);
    }
}
