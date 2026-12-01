<?php
declare(strict_types=1);

namespace App\Controller;

use App\Poc\GoogleOidc;
use App\Service\Account\MemberSessions;
use App\Service\Question\QuestionMarkdown;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Exception\ServiceUnavailableException;
use Cake\Http\Response;
use Cake\Http\Session;
use RuntimeException;
use Throwable;
use function Cake\Core\env;

final class MemberAccessController extends AppController
{
    private const CALLBACK = '/account/login/callback';
    private const LOGIN = '/account/login';

    private MemberSessions $members;
    private Session $loginSession;
    private bool $secure;

    /** @inheritDoc */
    public function initialize(): void
    {
        parent::initialize();
        $uri = $this->request->getUri();
        $this->secure = $uri->getScheme() === 'https';
        if (
            !$this->secure && (env('APP_ENV') === 'production'
                || !in_array($uri->getHost(), ['localhost', '127.0.0.1', '[::1]'], true))
        ) {
            throw new NotFoundException();
        }
        $connection = ConnectionManager::get('default');
        if (!$connection instanceof Connection) {
            throw new ServiceUnavailableException();
        }
        $this->members = new MemberSessions($connection);
        $this->loginSession = Session::create([
            'cookie' => 'cw_member_login', 'cookiePath' => '/account', 'timeout' => 10, 'defaults' => 'cake',
            'ini' => [
                'session.use_strict_mode' => 1, 'session.use_only_cookies' => 1,
                'session.cookie_httponly' => 1, 'session.cookie_secure' => (int)$this->secure,
                'session.cookie_samesite' => 'Lax', 'session.cookie_lifetime' => 0,
                'session.cache_limiter' => '',
            ],
        ]);
        $this->setResponse($this->response->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('Referrer-Policy', 'no-referrer')->withHeader('X-Robots-Tag', 'noindex'));
    }

    /** Show the login or consent screen. */
    public function index(): void
    {
        $this->request->allowMethod(['get']);
        $policies = $this->members->policies();
        $urls = $this->policyUrls();
        $this->set([
            'enabled' => GoogleOidc::forMembers()->configured() && $this->callbackConfigured() && $policies && $urls,
            'signedIn' => $this->members->member($this->request->getCookie(MemberSessions::COOKIE)) !== null,
            'pending' => $this->pending() !== null,
            'policies' => $policies, 'policyUrls' => $urls,
            'notice' => $this->loginSession->consume('notice'),
        ]);
    }

    /** Start a bound OAuth authorization request. */
    public function start(): Response
    {
        $this->request->allowMethod(['post']);
        $this->loginSession->delete('profile');
        $this->loginSession->delete('transaction');
        $google = GoogleOidc::forMembers();
        if (
            !$google->configured() || !$this->callbackConfigured()
            || !$this->policyUrls() || !$this->members->policies()
        ) {
            return $this->failed('Googleログインを利用できません。ゲストで学習を続けられます。');
        }
        $this->loginSession->renew();
        $transaction = $google->transaction(null);
        $this->loginSession->write('transaction', $transaction);

        return $this->response->withStatus(303)->withLocation($google->authorizationUrl($transaction, email: true));
    }

    /** Validate the Google callback and require consent before inserting a new member. */
    public function callback(): Response
    {
        $this->request->allowMethod(['get']);
        $transaction = $this->loginSession->consume('transaction');
        $state = $this->request->getQuery('state');
        $code = $this->request->getQuery('code');
        $issuer = $this->request->getQuery('iss');
        $google = GoogleOidc::forMembers();
        if (
            !$google->configured() || !$this->callbackConfigured() || !$this->policyUrls()
            || !is_array($transaction) || !is_string($transaction['state'] ?? null)
            || !is_string($transaction['nonce'] ?? null) || !is_string($transaction['verifier'] ?? null)
            || !is_int($transaction['startedAt'] ?? null) || $transaction['startedAt'] > time()
            || time() - $transaction['startedAt'] > GoogleOidc::LIFETIME
            || !is_string($state) || !hash_equals($transaction['state'], $state)
            || ($issuer !== null && $issuer !== GoogleOidc::ISSUER) || !is_string($code) || $code === ''
        ) {
            return $this->failed('ログインを続行できませんでした。');
        }

        try {
            $result = $google->verify($code, [
                'nonce' => $transaction['nonce'], 'verifier' => $transaction['verifier'],
                'subject' => null, 'startedAt' => $transaction['startedAt'],
            ], email: true);
        } catch (Throwable) {
            return $this->failed('Googleログインを確認できませんでした。ゲストで学習を続けられます。');
        }
        if (!isset($result['subject'], $result['email'])) {
            return $this->failed('Googleアカウントを確認できませんでした。');
        }
        $profile = ['subject' => $result['subject'], 'email' => $result['email']];
        $token = $this->members->signIn($profile);
        if ($token !== null) {
            return $this->signedIn($token);
        }
        $this->loginSession->renew();
        $this->loginSession->write('profile', $profile + ['expires' => time() + GoogleOidc::LIFETIME]);

        return $this->response->withStatus(303)->withLocation(self::LOGIN);
    }

    /** Accept exactly the policy versions shown to the verified Google account. */
    public function consent(): Response
    {
        $this->request->allowMethod(['post']);
        $profile = $this->pending();
        if ($profile === null || !$this->policyUrls() || $this->request->getData('consent') !== '1') {
            $this->loginSession->delete('profile');

            return $this->failed('規約に同意すると会員登録できます。ゲストでの学習も利用できます。');
        }
        $raw = $this->request->getData('policy');
        if (!is_array($raw) || !array_is_list($raw) || count($raw) !== 2) {
            throw new BadRequestException('規約を確認してください。');
        }
        $ids = array_map(static function (mixed $value): int {
            if (
                (!is_string($value) && !is_int($value))
                || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
            ) {
                throw new BadRequestException('規約を確認してください。');
            }

            return (int)$value;
        }, $raw);
        $token = $this->members->signIn($profile, $ids);
        if ($token === null) {
            throw new RuntimeException('A member session was not issued after consent.');
        }

        return $this->signedIn($token);
    }

    /** Revoke only the current member session. */
    public function logout(): Response
    {
        $this->request->allowMethod(['post']);
        $this->members->revoke($this->request->getCookie(MemberSessions::COOKIE));
        $this->loginSession->destroy();

        return $this->response->withExpiredCookie(MemberSessions::cookie('', $this->secure))
            ->withStatus(303)->withLocation('/');
    }

    /** Require the deployed OAuth callback and the account route to agree. */
    private function callbackConfigured(): bool
    {
        $url = (string)env('MEMBER_GOOGLE_CALLBACK_URL', '');
        $uri = $this->request->getUri();

        return parse_url($url, PHP_URL_PATH) === self::CALLBACK
            && parse_url($url, PHP_URL_SCHEME) === $uri->getScheme()
            && strcasecmp((string)parse_url($url, PHP_URL_HOST), $uri->getHost()) === 0
            && parse_url($url, PHP_URL_PORT) === $uri->getPort();
    }

    /** @return array<string,string> Approved policy URLs from configuration. */
    private function policyUrls(): array
    {
        $urls = ['TERMS' => (string)env('MEMBER_TERMS_URL', ''), 'PRIVACY' => (string)env('MEMBER_PRIVACY_URL', '')];

        return array_filter($urls, QuestionMarkdown::isAllowedLink(...)) === $urls ? $urls : [];
    }

    /** @return array{subject:string,email:string}|null Verified and still valid pending profile. */
    private function pending(): ?array
    {
        $data = $this->loginSession->read('profile');
        if (
            !is_array($data) || !is_string($data['subject'] ?? null) || !is_string($data['email'] ?? null)
            || !is_int($data['expires'] ?? null) || $data['expires'] <= time()
        ) {
            return null;
        }

        return ['subject' => $data['subject'], 'email' => $data['email']];
    }

    /** @param string $notice Safe message for the returning browser. */
    private function failed(string $notice): Response
    {
        $this->loginSession->write('notice', $notice);

        return $this->response->withStatus(303)->withLocation(self::LOGIN);
    }

    /** @param string $token Newly issued member cookie. */
    private function signedIn(string $token): Response
    {
        $this->members->revoke($this->request->getCookie(MemberSessions::COOKIE));
        $this->loginSession->destroy();

        return $this->response->withCookie(MemberSessions::cookie($token, $this->secure))
            ->withStatus(303)->withLocation('/');
    }
}
