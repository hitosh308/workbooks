<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Account\AnalyticsConsent;
use App\Service\Account\MemberAuthException;
use App\Service\Account\MemberPolicies;
use App\Service\Account\MemberSessions;
use App\Service\Operations\ContactIntake;
use App\Service\Practice\GuestStore;
use App\Service\Release\ReleaseMode;
use Cake\Core\Configure;
use Cake\Database\Exception\MissingConnectionException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Exception\ServiceUnavailableException;
use Cake\Http\Response;
use Cake\Validation\Validation;
use Closure;
use PDOException;

final class InformationController extends AppController
{
    public const PAGES = [
        'about' => 'サイトについて', 'faq' => 'よくある質問', 'contact' => 'お問い合わせ',
        'terms' => '利用規約', 'privacy' => 'プライバシーポリシー', 'advertising' => '広告・アフィリエイトについて',
    ];

    /** Serve the public information pages without requiring an active membership. */
    public function show(string $page): Response
    {
        $guest = ReleaseMode::guest();
        if (ReleaseMode::guarded() && $page === 'contact' && $this->request->is('post')) {
            throw new NotFoundException();
        }
        $title = self::PAGES[$page];
        $this->set(compact('page', 'title') + ['breadcrumbs' => [
            ['label' => 'ホーム', 'url' => '/'], ['label' => $title],
        ]]);
        $this->setResponse($this->response->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Robots-Tag', 'noindex'));
        if ($page === 'terms' || $page === 'privacy') {
            $db = $this->fetchTable('Categories')->getConnection();
            try {
                if ($guest) {
                    $policies = new MemberPolicies($db);
                    $policy = $policies->current($policies->timeline())[strtoupper($page)];
                    $approved = getenv('APP_GUEST_' . strtoupper($page) . '_SHA256');
                    if (!is_string($approved) || !hash_equals($policy['hash'], $approved)) {
                        throw new ServiceUnavailableException();
                    }
                    $document = $policies->document($policy['hash']);
                } else {
                    $members = new MemberSessions($db);
                    $policy = $members->policies()[strtoupper($page)];
                    $document = $members->policyDocument($policy['id'], $policy['hash']);
                }
                $this->set('policy', $policy);
            } catch (MemberAuthException | ServiceUnavailableException | PDOException | MissingConnectionException) {
                if ($guest) {
                    if (getenv('APP_ENV') === 'production') {
                        throw new ServiceUnavailableException();
                    }
                    $document = '承認済みの文書は準備中です。';
                } else {
                    $document = file_get_contents(ROOT . '/resources/policies/' . $page . '-draft.txt');
                }
            }
            $this->set('document', $document);
        }
        if ($page === 'privacy') {
            $token = $guest ? null : $this->request->getCookie(MemberSessions::COOKIE);
            $this->set('analytics', AnalyticsConsent::read($this->request));
            $this->set('actorContext', is_string($token) ? MemberSessions::actorContext($token)
                : GuestStore::actor($this->request->getCookie(GuestStore::COOKIE)));
        }
        $inbox = ReleaseMode::guarded() ? null : Configure::read('Contact.inboxWriter');
        $this->set('contactEnabled', $inbox instanceof Closure);
        if ($page === 'contact' && $this->request->is('post')) {
            $reply = $this->request->getData('reply');
            $body = $this->request->getData('body');
            $valid = is_string($reply) && mb_strlen($reply) <= 254 && Validation::email($reply)
                && in_array($this->request->getData('kind'), ['service', 'privacy', 'other'], true)
                && is_string($body) && trim($body) !== '' && mb_strlen($body) <= 2000
                && $this->request->getData('consent') === '1';
            if (!$valid) {
                $this->setResponse($this->response->withStatus(422));
                $this->set('invalid', true);
            } elseif (!$inbox instanceof Closure) {
                $this->setResponse($this->response->withStatus(503));
            } else {
                $intake = new ContactIntake($this->fetchTable('Categories')->getConnection(), $inbox);
                $intake->accept(
                    (string)$this->request->getEnv('REMOTE_ADDR'),
                    $reply,
                    $this->request->getData('kind'),
                    trim($body),
                );
                $this->Flash->success('お問い合わせを受け付けました。');

                return $this->response->withStatus(303)->withLocation('/contact');
            }
        }

        return $this->render('show');
    }
}
