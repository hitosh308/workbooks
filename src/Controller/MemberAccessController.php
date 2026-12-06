<?php
declare(strict_types=1);

namespace App\Controller;

use App\Poc\GoogleOidc;
use App\Service\Account\AnalyticsConsent;
use App\Service\Account\AnalyticsEvents;
use App\Service\Account\LoginSessionFiles;
use App\Service\Account\MemberAuthException;
use App\Service\Account\MemberAuthStatus;
use App\Service\Account\MemberSessions;
use App\Service\Account\OAuthRestartRequired;
use App\Service\Account\WithdrawalReauthentication;
use App\Service\Deletion\MemberAdmission;
use App\Service\Practice\GuestStore;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Cookie\Cookie;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Exception\ServiceUnavailableException;
use Cake\Http\Exception\TooManyRequestsException;
use Cake\Http\Response;
use Cake\Http\Session;
use RuntimeException;
use Throwable;
use function Cake\Core\env;

final class MemberAccessController extends AppController
{
    private const CALLBACK = '/account/login/callback';
    private const LOGIN = '/account/login';
    private const WITHDRAWAL = '/account/withdrawal';
    private const PURPOSE = 'member-login';
    private const LOGIN_COOKIE = LoginSessionFiles::COOKIE;

    private MemberSessions $members;
    private Connection $connection;
    private Session $loginSession;
    private bool $secure;

    /** @inheritDoc */
    public function initialize(): void
    {
        parent::initialize();
        $uri = $this->request->getUri();
        $this->secure = $uri->getScheme() === 'https';
        if (
            !str_starts_with($this->request->getPath(), '/account/')
            || (!$this->secure && (env('APP_ENV') === 'production'
                || !in_array($uri->getHost(), ['localhost', '127.0.0.1', '[::1]'], true)))
        ) {
            throw new NotFoundException();
        }
        $connection = ConnectionManager::get('default');
        if (!$connection instanceof Connection) {
            throw new ServiceUnavailableException();
        }
        $this->connection = $connection;
        $this->members = new MemberSessions($connection);
        if (in_array($this->request->getParam('action'), ['index', 'start', 'callback', 'consent', 'logout'], true)) {
            $this->initializeLoginSession();
        }
        $this->setResponse($this->response->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('Referrer-Policy', 'no-referrer')->withHeader('X-Robots-Tag', 'noindex'));
        $this->set('navigation', [
            ['label' => 'ホーム', 'url' => '/'],
            ['label' => '資格検索', 'url' => '/certifications'],
            ['label' => '復習', 'url' => '/review'],
            ['label' => 'マイページ', 'url' => '/mypage'],
        ]);
    }

    /** Configure only the native short-lived login namespace. */
    private function initializeLoginSession(): void
    {
        $this->loginSession = PHP_SAPI === 'cli' ? Session::create() : $this->request->getSession();
        $this->loginSession->setSessionLifetime(LoginSessionFiles::TIMEOUT_MINUTES * 60);
        $this->loginSession->options([
            'session.name' => self::LOGIN_COOKIE,
            'session.cookie_path' => '/account',
            'session.save_handler' => 'files',
            'session.save_path' => LoginSessionFiles::directory(),
            'session.serialize_handler' => 'php_serialize',
            'session.gc_probability' => 0,
            'session.use_trans_sid' => 0,
            'session.use_cookies' => 1,
            'session.use_strict_mode' => 1,
            'session.use_only_cookies' => 1,
            'session.cookie_httponly' => 1,
            'session.cookie_secure' => (int)$this->secure,
            'session.cookie_samesite' => 'Lax',
            'session.cookie_lifetime' => 0,
            'session.cache_limiter' => '',
        ]);
    }

    /** Show the login or consent screen. */
    public function index(): void
    {
        $this->request->allowMethod(['get']);
        $hasGuestHistory = MemberAdmission::required() && $this->request->getCookie(MemberSessions::COOKIE) !== null
            ? $this->hasGuestHistory()
            : null;
        $cookie = $this->request->getCookie(MemberSessions::COOKIE);
        $this->members->protectSession($cookie);
        $auth = $this->members->authenticate($cookie);
        $error = new MemberAuthException($auth->status);
        if ($error->getCode() === 503) {
            throw $error;
        }
        $pending = $this->pending();
        if ($pending === null && $error->clearCookie()) {
            $this->setResponse($this->response->withExpiredCookie(MemberSessions::cookie('', $this->secure)));
        }
        $enabled = GoogleOidc::forMembers()->configured() && $this->callbackConfigured();
        $policies = $enabled ? $this->members->policies() : [];
        $policyRevision = null;
        if ($pending !== null && $enabled) {
            $policyRevision = MemberSessions::policyFingerprint($policies);
            $this->loginSession->write('displayedPolicies', $policyRevision);
        }
        $notice = $this->loginSession->consume('notice');
        $this->loginSession->close();
        $showConsent = $enabled && $pending !== null;
        $signedIn = $auth->status === MemberAuthStatus::Authenticated && !$showConsent;
        $this->set([
            'enabled' => $enabled, 'policies' => $policies, 'pending' => $showConsent,
            'confirmation' => $pending['confirmation'] ?? null,
            'policyRevision' => $policyRevision,
            'loginContext' => $pending === null && $error->clearCookie()
                ? MemberSessions::browserContext(null) : $this->browserContext(),
            'memberLogoutContext' => $signedIn ? $this->browserContext() : null,
            'signedIn' => $signedIn, 'hasGuestHistory' => $signedIn && ($hasGuestHistory ?? $this->hasGuestHistory()),
            'returnTo' => self::returnPath($this->request->getQuery('return_to')),
            'notice' => $notice
                ?? ($auth->status === MemberAuthStatus::ReconsentRequired ? $error->getMessage() : null),
        ]);
    }

    /** Display the current member's account and policy details. */
    public function settings(): void
    {
        $this->request->allowMethod(['get']);
        $token = $this->request->getCookie(MemberSessions::COOKIE);
        $this->set([
            'account' => $this->members->account($token),
            'policies' => $this->members->policies(),
            'analytics' => AnalyticsConsent::read($this->request),
            'actorContext' => MemberSessions::actorContext($token),
            'memberLogoutContext' => $this->browserContext(),
        ]);
    }

    /** Explain withdrawal and render the current verified confirmation. */
    public function withdrawal(): void
    {
        $this->request->allowMethod(['get']);
        $token = $this->request->getCookie(MemberSessions::COOKIE);
        $account = $this->members->account($token);
        $reauth = $this->withdrawalReauthentication();
        $browser = $this->withdrawalBrowser();
        $this->set([
            'withdrawalEnabled' => $reauth !== null,
            'withdrawalProof' => $browser !== '' ? $reauth?->confirmation($token, $browser) : null,
            'account' => $account,
            'privacy' => $this->members->policies()['PRIVACY'],
            'memberLogoutContext' => $this->browserContext(),
        ]);
    }

    /** Start or cancel the isolated withdrawal authentication flow. */
    public function withdrawalReauth(): Response
    {
        $this->request->allowMethod(['post']);
        $token = $this->request->getCookie(MemberSessions::COOKIE);
        $this->members->authenticate($token)->requireMember();
        $this->requireBrowserContext();
        $reauth = $this->withdrawalReauthentication();
        $google = GoogleOidc::forMembers();
        if ($reauth === null || !$google->configured() || !$this->callbackConfigured()) {
            throw new ServiceUnavailableException('現在、退会手続きを開始できません。');
        }
        $location = $reauth->start(
            $token,
            $this->withdrawalBrowser(),
            $google,
            $this->request->getData('intent') === 'cancel',
        );

        return $this->response->withStatus(303)->withLocation($location ?? self::WITHDRAWAL);
    }

    /** Resolve the isolated service when the fixture is configured. */
    private function withdrawalReauthentication(): ?WithdrawalReauthentication
    {
        return WithdrawalReauthentication::isolated($this->connection, $this->members);
    }

    /** Bind the withdrawal challenge to the browser and member session. */
    private function withdrawalBrowser(): string
    {
        $csrf = $this->request->getCookie('csrfToken');

        return is_string($csrf) && $csrf !== '' ? hash('sha256', $csrf . ':' . $this->browserContext()) : '';
    }

    /** Verify the explicit consent and return the independently confirmed result. */
    public function withdrawalConfirm(): Response
    {
        $this->request->allowMethod(['post']);
        $token = $this->request->getCookie(MemberSessions::COOKIE);
        $enabled = WithdrawalReauthentication::finalizationEnabled($this->connection);
        if (!$enabled) {
            $this->members->authenticate($token)->requireMember();
        }
        $this->requireBrowserContext();
        $reauth = $this->withdrawalReauthentication();
        if ($reauth !== null) {
            if ($this->request->getData('confirmed') !== '1') {
                throw new BadRequestException('退会の意思を確認してください。');
            }
            if ($enabled) {
                $result = $reauth->finalize(
                    $token,
                    $this->withdrawalBrowser(),
                    $this->request->getData('withdrawal_operation'),
                    $this->request->getData('withdrawal_context'),
                );
                $this->set(compact('result'));
                $this->response = $this->response->withStatus(match ($result) {
                    'completed' => 200,
                    'processing' => 202,
                    'unconfirmed' => 409,
                    default => 503,
                });
                if (in_array($result, ['completed', 'processing'], true)) {
                    $this->response = $this->response->withExpiredCookie(MemberSessions::cookie('', $this->secure));
                }

                return $this->render('withdrawal_result');
            }
            $reauth->confirm(
                $token,
                $this->withdrawalBrowser(),
                $this->request->getData('withdrawal_operation'),
                $this->request->getData('withdrawal_context'),
            );
        }

        throw new ServiceUnavailableException('現在、退会を確定できません。');
    }

    /** Start a bound OAuth authorization request. */
    public function start(): Response
    {
        $this->request->allowMethod(['post']);
        $this->requireBrowserContext();
        $google = GoogleOidc::forMembers();
        if (!$google->configured() || !$this->callbackConfigured()) {
            return $this->failed('Googleログインを利用できません。ゲストで学習を続けられます。');
        }
        $this->members->policies();
        if (!$this->loginSession->start()) {
            throw new ServiceUnavailableException();
        }
        $now = time();
        $attempts = $this->loginSession->read('attempts');
        $attempts = is_array($attempts) ? array_values(array_filter(
            $attempts,
            static fn(mixed $at): bool => is_int($at) && $at > $now - 60 && $at <= $now,
        )) : [];
        if (count($attempts) >= 5) {
            throw new TooManyRequestsException('しばらく待ってからログインをお試しください。');
        }
        $this->loginSession->write('attempts', [...$attempts, $now]);
        $this->clearPending();
        $this->loginSession->renew();
        $transaction = $google->transaction(null);
        $this->loginSession->write('transaction', $transaction + [
            'purpose' => self::PURPOSE,
            'browserGeneration' => $this->oauthBrowserGeneration(),
            'flow' => MemberAdmission::oauthFlowGeneration(),
            'browser' => $this->browserContext(),
            'returnTo' => self::returnPath($this->request->getData('return_to')),
        ]);
        $this->loginSession->close();

        return $this->response->withStatus(303)->withLocation($google->authorizationUrl($transaction, email: true));
    }

    /** Validate the Google callback and require consent before inserting a new member. */
    public function callback(): Response
    {
        $this->request->allowMethod(['get']);
        if ($this->invalidCallbackParameters()) {
            return $this->response->withStatus(400);
        }
        $transaction = $this->loginSession->read('transaction');
        $state = $this->request->getQuery('state');
        $code = $this->request->getQuery('code');
        $issuer = $this->request->getQuery('iss');
        $google = GoogleOidc::forMembers();
        $reauth = $this->withdrawalReauthentication();
        if ($reauth !== null && $reauth->matches($state)) {
            $normalState = is_array($transaction) ? ($transaction['state'] ?? null) : null;
            $this->loginSession->close();
            if (
                !is_string($state) || $normalState === $state || !$google->configured() || !$this->callbackConfigured()
                || ($issuer !== null && $issuer !== GoogleOidc::ISSUER)
            ) {
                throw new ForbiddenException();
            }
            $error = $this->request->getQuery('error');
            $exchangeCode = $error === null && is_string($code) && $code !== '' && strlen($code) <= 4096
                ? $code
                : null;
            try {
                $reauth->complete(
                    $this->request->getCookie(MemberSessions::COOKIE),
                    $this->withdrawalBrowser(),
                    $google,
                    $state,
                    $exchangeCode,
                );
            } catch (Throwable) {
                // Avoid exposing the callback query or provider errors.
            }

            return $this->response->withStatus(303)->withLocation(self::WITHDRAWAL);
        }
        $now = time();
        if (
            !$google->configured() || !$this->callbackConfigured()
            || !is_array($transaction) || !is_string($transaction['state'] ?? null)
            || !is_string($transaction['nonce'] ?? null) || !is_string($transaction['verifier'] ?? null)
            || !is_int($transaction['startedAt'] ?? null) || $transaction['startedAt'] > $now
            || $now - $transaction['startedAt'] >= GoogleOidc::LIFETIME
            || ($transaction['purpose'] ?? null) !== self::PURPOSE
            || !array_key_exists('subject', $transaction) || $transaction['subject'] !== null
            || !is_string($transaction['browser'] ?? null)
            || !hash_equals($transaction['browser'], $this->browserContext())
            || !is_string($state) || !hash_equals($transaction['state'], $state)
            || ($issuer !== null && $issuer !== GoogleOidc::ISSUER)
        ) {
            return $this->failed('ログインを続行できませんでした。ゲストで学習を続けられます。');
        }
        $this->loginSession->delete('transaction');
        if (
            !is_int($transaction['flow'] ?? null) || $transaction['flow'] < 0
            || !array_key_exists('browserGeneration', $transaction)
            || $transaction['browserGeneration'] !== $this->oauthBrowserGeneration()
        ) {
            return $this->failed('ログイン画面を開き直して認証をやり直してください。');
        }
        $returnTo = self::returnPath($transaction['returnTo'] ?? null);
        $error = $this->request->getQuery('error');
        if ($error === 'access_denied') {
            return $this->failed('Googleログインをキャンセルしました。', $returnTo);
        }
        if ($error !== null || !is_string($code) || $code === '' || strlen($code) > 4096) {
            return $this->failed('Googleログインを利用できませんでした。', $returnTo);
        }

        try {
            $result = $google->verify($code, [
                'nonce' => $transaction['nonce'], 'verifier' => $transaction['verifier'],
                'subject' => null, 'startedAt' => $transaction['startedAt'],
            ], email: true);
        } catch (Throwable) {
            return $this->failed('Googleログインを確認できませんでした。ゲストで学習を続けられます。', $returnTo);
        }
        if (!isset($result['subject'], $result['email'])) {
            return $this->failed('Googleアカウントを確認できませんでした。', $returnTo);
        }
        $profile = ['subject' => $result['subject'], 'email' => $result['email']];
        $guestHistory = $this->guestBeforeSignIn();
        try {
            return MemberAdmission::oauthFinalization(function () use (
                $profile,
                $transaction,
                $returnTo,
                $guestHistory,
            ): Response {
                $oauth = [
                    'generation' => $this->members->oauthGeneration($profile['subject']),
                    'browserGeneration' => $transaction['browserGeneration'],
                    'flow' => $transaction['flow'],
                ];
                $token = $this->members->signIn(
                    $profile,
                    previousToken: $this->request->getCookie(MemberSessions::COOKIE),
                    oauth: $oauth,
                );
                if ($token !== null) {
                    return $this->signedIn($token, $returnTo, $guestHistory);
                }
                $this->loginSession->renew();
                $this->loginSession->write('profile', $profile + $oauth + [
                    'expires' => time() + GoogleOidc::LIFETIME, 'returnTo' => $returnTo,
                    'browser' => $this->browserContext(), 'confirmation' => bin2hex(random_bytes(32)),
                ]);

                return $this->response->withStatus(303)->withLocation(self::LOGIN);
            });
        } catch (OAuthRestartRequired $error) {
            $this->clearPending();

            return $this->failed($error->getMessage(), $returnTo);
        }
    }

    /** Accept exactly the policy versions shown to the verified Google account. */
    public function consent(): Response
    {
        $this->request->allowMethod(['post']);
        $profile = $this->pending();
        $confirmation = $this->request->getData('confirmation');
        if ($profile === null || !is_string($confirmation) || !hash_equals($profile['confirmation'], $confirmation)) {
            throw new ConflictException('ログイン画面を開き直して、規約をご確認ください。');
        }
        if ($this->request->getData('consent') === '0') {
            $this->clearPending();

            return $this->failed('規約への同意を見送りました。ゲストで学習を続けられます。', $profile['returnTo']);
        }
        $raw = $this->request->getData('policy');
        if (
            $this->request->getData('consent') !== '1'
            || !is_array($raw) || !array_is_list($raw) || count($raw) !== 2
        ) {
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
        $displayed = $this->loginSession->read('displayedPolicies');
        $revision = $this->request->getData('policy_revision');
        if (!is_string($displayed) || !is_string($revision) || !hash_equals($displayed, $revision)) {
            return $this->failed('ログイン画面で最新の規約をご確認ください。', $profile['returnTo']);
        }
        $guestHistory = $this->guestBeforeSignIn();
        try {
            $token = MemberAdmission::oauthFinalization(fn(): ?string => $this->members->signIn(
                ['subject' => $profile['subject'], 'email' => $profile['email']],
                $ids,
                $this->request->getCookie(MemberSessions::COOKIE),
                $displayed,
                ['generation' => $profile['generation'], 'browserGeneration' => $profile['browserGeneration'],
                    'flow' => $profile['flow']],
            ));
        } catch (OAuthRestartRequired $error) {
            $this->clearPending();

            return $this->failed($error->getMessage(), $profile['returnTo']);
        } catch (ConflictException) {
            return $this->failed(
                '規約が更新されました。新しい版を確認してから同意してください。',
                $profile['returnTo'],
            );
        }
        if ($token === null) {
            throw new RuntimeException('A member session was not issued after consent.');
        }

        $response = $this->signedIn($token, $profile['returnTo'], $guestHistory);

        return $profile['generation'] === null
            ? AnalyticsEvents::success($this->request, $response, ['sign_up'])
            : $response;
    }

    /** Revoke only the current member session. */
    public function logout(): Response
    {
        $this->request->allowMethod(['post']);
        $this->requireBrowserContext();
        $this->members->revoke($this->request->getCookie(MemberSessions::COOKIE));
        $this->loginSession->destroy();

        return $this->response->withExpiredCookie(MemberSessions::cookie('', $this->secure))
            ->withExpiredCookie($this->loginCookie())
            ->withStatus(303)->withLocation('/');
    }

    /** Reject ambiguous OAuth parameters before routing or consuming either challenge. */
    private function invalidCallbackParameters(): bool
    {
        $seen = [];
        foreach (preg_split('/[&;]/', $this->request->getUri()->getQuery()) ?: [] as $parameter) {
            $key = urldecode(explode('=', $parameter, 2)[0]);
            if ($key !== '' && !preg_match('/\A[A-Za-z0-9_-]+\z/', $key)) {
                return true;
            }
            if (in_array($key, ['state', 'code', 'error', 'iss'], true)) {
                if (isset($seen[$key])) {
                    return true;
                }
                $seen[$key] = true;
            }
        }

        return isset($seen['code'], $seen['error']);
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

    /** Present the versioned, verified document using its exact UTF-8 text. */
    public function policy(string $id, string $hash): Response
    {
        $this->request->allowMethod(['get', 'head']);
        $document = $this->members->policyDocument((int)$id, $hash);

        return $this->response->withType('txt')->withCharset('UTF-8')->withStringBody($document);
    }

    /**
     * @return array{subject:string,email:string,confirmation:string,returnTo:string,generation:?string,
     *     browserGeneration:?string,flow:int}|null Verified pending profile.
     */
    private function pending(): ?array
    {
        $data = $this->loginSession->read('profile');
        if ($data === null) {
            return null;
        }
        if (
            !is_array($data) || !is_string($data['subject'] ?? null) || !is_string($data['email'] ?? null)
            || !is_int($data['expires'] ?? null) || $data['expires'] <= time()
            || !is_string($data['confirmation'] ?? null) || !is_string($data['browser'] ?? null)
            || !hash_equals($data['browser'], $this->browserContext())
            || !is_int($data['flow'] ?? null) || $data['flow'] < 0
            || !array_key_exists('generation', $data)
            || ($data['generation'] === null && $data['flow'] !== MemberAdmission::oauthFlowGeneration())
            || $data['generation'] !== $this->members->oauthGeneration($data['subject'])
            || !array_key_exists('browserGeneration', $data)
            || $data['browserGeneration'] !== $this->oauthBrowserGeneration()
        ) {
            $this->clearPending();

            return null;
        }

        return [
            'subject' => $data['subject'], 'email' => $data['email'], 'confirmation' => $data['confirmation'],
            'returnTo' => self::returnPath($data['returnTo'] ?? null),
            'generation' => $data['generation'], 'browserGeneration' => $data['browserGeneration'],
            'flow' => $data['flow'],
        ];
    }

    /** Resolve the generation of the current browser cookie without touching the session. */
    private function oauthBrowserGeneration(): ?string
    {
        return $this->members->oauthBrowserGeneration($this->request->getCookie(MemberSessions::COOKIE));
    }

    /** Forget Google identity and displayed policy versions after cancellation or a new start. */
    private function clearPending(): void
    {
        $this->loginSession->delete('profile');
        $this->loginSession->delete('displayedPolicies');
    }

    /**
     * @param string $notice Safe message for the returning browser.
     * @param string $returnTo Allowlisted public route.
     */
    private function failed(string $notice, string $returnTo = '/'): Response
    {
        $this->loginSession->write('notice', $notice);

        return $this->response->withStatus(303)->withLocation(self::loginUrl($returnTo));
    }

    /**
     * @param string $token Newly issued member cookie.
     * @param string $returnTo Allowlisted public route.
     * @param bool|null $guestHistory History checked before admission locks, when enabled.
     */
    private function signedIn(string $token, string $returnTo, ?bool $guestHistory): Response
    {
        $this->loginSession->destroy();
        $destination = $guestHistory ?? $this->hasGuestHistory()
            ? '/account/history-migration?' . http_build_query(['return_to' => $returnTo]) : $returnTo;

        return $this->response->withCookie(MemberSessions::cookie($token, $this->secure))
            ->withExpiredCookie($this->loginCookie())->withStatus(303)->withLocation($destination);
    }

    /** Match only public catalog paths; account, admin and learning URLs carry distinct contexts. */
    public static function returnPath(mixed $value): string
    {
        return is_string($value)
            && preg_match('~\A/(?:certifications(?:/[a-zA-Z0-9_-]+){0,2}|categories/[a-zA-Z0-9_-]+)?\z~', $value)
            ? $value : '/';
    }

    /** Build the account link with a public continuation route. */
    public static function loginUrl(string $path): string
    {
        $returnTo = self::returnPath($path);

        return self::LOGIN . ($returnTo === '/' ? '' : '?' . http_build_query(['return_to' => $returnTo]));
    }

    /** Use the same path and attributes when expiring the temporary login cookie. */
    private function loginCookie(): Cookie
    {
        return new Cookie(self::LOGIN_COOKIE, '', null, '/account', null, $this->secure, true, 'Lax');
    }

    /** Resolve independent guest state before acquiring provider and member locks. */
    private function guestBeforeSignIn(): ?bool
    {
        if (!MemberAdmission::required()) {
            return null;
        }
        $this->loginSession->close();

        return $this->hasGuestHistory();
    }

    /** Read guest history for the migration notice without changing it or extending its lifetime. */
    private function hasGuestHistory(): bool
    {
        try {
            return (new GuestStore($this->request))->hasHistory();
        } catch (ServiceUnavailableException) {
            return false;
        }
    }

    /** Bind forms and pending OAuth to the browser's current member cookie. */
    private function browserContext(): string
    {
        return MemberSessions::browserContext($this->request->getCookie(MemberSessions::COOKIE));
    }

    /** Reject POSTs that were rendered for a different browser member session. */
    private function requireBrowserContext(): void
    {
        $context = $this->request->getData('account_context');
        if (!is_string($context) || !hash_equals($this->browserContext(), $context)) {
            throw new ForbiddenException('現在のログイン状態で画面を開き直してください。');
        }
    }
}
