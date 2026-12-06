<?php
declare(strict_types=1);

use App\Poc\GoogleOidc;
use Cake\Http\Client;
use Cake\Http\Client\Response;
use Firebase\JWT\JWT;
use Psr\Http\Message\RequestInterface;

require __DIR__ . '/history-fault.php';
require __DIR__ . '/admission-fault.php';
if (
    PHP_SAPI === 'cli-server' && getenv('APP_ENV') === 'dev004-isolated'
    && getenv('WITHDRAWAL_FINALIZATION') === 'isolated'
    && ($_SERVER['REQUEST_URI'] ?? '') === '/account/withdrawal/confirm'
    && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && isset($_SERVER['HTTP_X_WITHDRAWAL_TEST_FAULT'])
) {
    require __DIR__ . '/withdrawal-finalization-fault.php';
}

if (
    PHP_SAPI === 'cli-server' && getenv('APP_ENV') === 'dev004-isolated' && getenv('DEV009_AUTH') === '1'
    && ($_SERVER['REQUEST_URI'] ?? '') === '/account/login/consent'
) {
    // Exercise the registration receipt only; no rendered page loads a vendor tag in this fixture.
    putenv('GA4_MEASUREMENT_ID=G-FIXTURE20');
}

// The isolated CLI web server loads this fixture explicitly. Production never loads it.
$keyFile = getenv('DEV009_OIDC_FIXTURE_KEY');
if (
    PHP_SAPI !== 'cli-server' || getenv('APP_ENV') !== 'dev004-isolated' || $keyFile === false
    || parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) !== '/account/login/callback'
    || !is_string($_GET['code'] ?? null)
) {
    return;
}
require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

$code = $_GET['code'];
$payload = base64_decode($code, true);
$fixture = $payload === false ? null : json_decode($payload, true);
if (!is_array($fixture)) {
    return;
}

$mode = $fixture['mode'];
$key = openssl_pkey_get_private('file://' . $keyFile);
if ($key === false) {
    throw new RuntimeException('Missing isolated Google signing key.');
}
$rsa = openssl_pkey_get_details($key)['rsa'];
$now = time();
$claims = [
    'sub' => $fixture['sub'], 'email' => $fixture['email'], 'email_verified' => $mode !== 'unverified',
    'iss' => $mode === 'issuer' ? 'https://example.invalid' : GoogleOidc::ISSUER,
    'aud' => $mode === 'audience' ? 'different-client' : (string)getenv('MEMBER_GOOGLE_CLIENT_ID'),
    'exp' => $now + ($mode === 'expired' ? -1 : 300), 'iat' => $now,
    'nonce' => $mode === 'nonce' ? str_repeat('0', 64) : $fixture['nonce'],
];
if (str_starts_with($mode, 'withdrawal-')) {
    $claims['auth_time'] = $mode === 'withdrawal-old' ? $now - 60 : $now;
    if ($mode === 'withdrawal-nonce') {
        $claims['nonce'] = str_repeat('0', 64);
    }
}
if ($mode === 'missing') {
    unset($claims['sub']);
}
$kid = 'isolated-google';
$signatureKey = $mode === 'signature'
    ? openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048])
    : $key;
$idToken = JWT::encode($claims, $signatureKey, 'RS256', $kid);
Client::addMockResponse(
    'POST',
    GoogleOidc::TOKEN_URL,
    $mode === 'unavailable'
        ? new Response(['HTTP/1.1 503 Service Unavailable'])
        : new Response(['HTTP/1.1 200 OK'], json_encode(['id_token' => $idToken], JSON_THROW_ON_ERROR)),
    ['match' => static function (RequestInterface $request) use ($code, $fixture, $mode): bool {
        if ($mode === 'withdrawal-race') {
            usleep(500000);
        }
        parse_str((string)$request->getBody(), $parameters);
        if (
            ($parameters['code'] ?? null) !== $code
            || ($parameters['grant_type'] ?? null) !== 'authorization_code'
            || ($parameters['redirect_uri'] ?? null) !== getenv('MEMBER_GOOGLE_CALLBACK_URL')
            || !is_string($parameters['code_verifier'] ?? null)
            || JWT::urlsafeB64Encode(hash('sha256', $parameters['code_verifier'], true)) !== $fixture['challenge']
        ) {
            throw new RuntimeException('Missing or mismatched authorization code binding.');
        }

        if ($mode === 'withdrawal-store-lost' && is_string(getenv('WITHDRAWAL_TEST_STATE'))) {
            $path = getenv('WITHDRAWAL_TEST_STATE') . '/records';
            if (!rename($path, $path . '.fault')) {
                throw new RuntimeException('Withdrawal fault injection failed.');
            }
        }

        if ($mode === 'admission-exchange-pause' && getenv('WITHDRAWAL_ADMISSION') === 'isolated') {
            $id = $fixture['barrier'] ?? null;
            $base = getenv('MEMBER_LOGIN_SESSION_BASE');
            if (!is_string($id) || preg_match('/\A[0-9a-f]{32}\z/', $id) !== 1 || !is_string($base)) {
                throw new RuntimeException('Invalid isolated exchange barrier.');
            }
            $barrier = $base . '/exchange-' . $id;
            $ready = fopen($barrier . '.ready', 'wb');
            if ($ready === false) {
                throw new RuntimeException('Isolated exchange barrier unavailable.');
            }
            fwrite($ready, (string)getmypid());
            fclose($ready);
            $deadline = hrtime(true) + 25_000_000_000;
            do {
                clearstatcache(true, $barrier . '.release');
                if (is_file($barrier . '.release')) {
                    return true;
                }
                usleep(10000);
            } while (hrtime(true) < $deadline);
            throw new RuntimeException('Isolated exchange barrier timed out.');
        }

        return true;
    }],
);
Client::addMockResponse('GET', GoogleOidc::JWKS_URL, new Response(['HTTP/1.1 200 OK'], json_encode([
    'keys' => [['kid' => $kid, 'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig',
        'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e'])]],
], JSON_THROW_ON_ERROR)));
