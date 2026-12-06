<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Admin\AdminAuth;
use App\Service\Admin\AdminDenied;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Cookie\Cookie;
use Cake\Http\Response;

final class AdminAuthController extends AppController
{
    private AdminAuth $auth;
    private string $token;

    /** @inheritDoc */
    public function initialize(): void
    {
        parent::initialize();
        /** @var \Cake\Database\Connection $db */
        $db = ConnectionManager::get('default');
        $this->auth = new AdminAuth($db);
        $cookie = $this->request->getCookie(AdminAuth::COOKIE);
        $this->token = is_string($cookie) && preg_match('/\A[a-f0-9]{64}\z/', $cookie) ? $cookie : '';
        $this->viewBuilder()->setLayout('admin');
        $this->set(['adminAuthentication' => true, 'adminNavigation' => []]);
    }

    /** S061 also hosts the restricted first-change form. */
    public function login(): Response
    {
        if ($this->token !== '') {
            try {
                $state = $this->auth->screen($this->token, true);
                if (!$state['pending']) {
                    return $this->response->withStatus(302)->withLocation('/admin');
                }
                $this->set($state);
            } catch (AdminDenied) {
                $this->expireCookie();
            }
        }

        return $this->render('login');
    }

    /** Authenticate a fresh session, without adopting any supplied identity. */
    public function signIn(): Response
    {
        try {
            $token = $this->auth->login($this->field('login_id'), $this->field('password'));
            $this->setResponse($this->response->withCookie($this->cookie($token)));

            return $this->response->withStatus(303)->withLocation('/admin/login');
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** S045 is reserved for the subsequent dashboard feature. */
    public function landing(): Response
    {
        try {
            $this->auth->screen($this->token);

            return $this->response->withStatus(302)->withLocation('/admin/accounts');
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Show the account controls available to this actor. */
    public function accounts(): Response
    {
        try {
            $this->set($this->auth->screen($this->token));

            return $this->render('accounts');
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Change or finish initializing this account's password. */
    public function change(): Response
    {
        try {
            $this->auth->change($this->token, $this->field('current'), $this->field('password'));
            $this->expireCookie();

            return $this->response->withStatus(303)->withLocation('/admin/login');
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Execute an OWNER operation and display a generated credential only in its issuing response. */
    public function manage(string $operation): Response
    {
        try {
            $result = $this->auth->manage(
                $this->token,
                $this->field('current'),
                $operation,
                $this->field('login_id'),
                $this->field('role'),
                $this->field('reason'),
            );
            if (!empty($result['signedOut'])) {
                $this->expireCookie();

                return $this->response->withStatus(303)->withLocation('/admin/login');
            }
            if (!isset($result['temporary'])) {
                return $this->response->withStatus(303)->withLocation('/admin/accounts');
            }
            $this->set('temporary', $result['temporary']);

            return $this->render('issued');
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Finish only this administrator session. */
    public function logout(): Response
    {
        try {
            $this->auth->logout($this->token);
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
        $this->expireCookie();

        return $this->response->withStatus(303)->withLocation('/admin/login');
    }

    /** Render an audited denial without reflecting request data. */
    private function rejected(AdminDenied $error): Response
    {
        $this->set('message', $error->getMessage());
        $this->setResponse($this->response->withStatus($error->getCode()));

        return $this->render('rejected');
    }

    /** Accept scalar form fields only. */
    private function field(string $key): string
    {
        $value = $this->request->getData($key);

        return is_string($value) ? $value : '';
    }

    /** Issue a host-bound, session-only administrator cookie. */
    private function cookie(string $token): Cookie
    {
        return new Cookie(AdminAuth::COOKIE, $token, null, '/', '', true, true, 'strict');
    }

    /** Remove only this authentication boundary from the browser. */
    private function expireCookie(): void
    {
        $this->setResponse($this->response->withExpiredCookie($this->cookie('')));
    }
}
