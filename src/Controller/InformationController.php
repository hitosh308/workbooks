<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Account\AnalyticsConsent;
use App\Service\Account\MemberAuthException;
use App\Service\Account\MemberSessions;
use App\Service\Operations\ContactIntake;
use App\Service\Practice\GuestStore;
use Cake\Core\Configure;
use Cake\Http\Response;
use Cake\Validation\Validation;
use Closure;

final class InformationController extends AppController
{
    public const PAGES = [
        'about' => 'サイトについて', 'faq' => 'よくある質問', 'contact' => 'お問い合わせ',
        'terms' => '利用規約', 'privacy' => 'プライバシーポリシー', 'advertising' => '広告・アフィリエイトについて',
    ];

    /** Serve the public information pages without requiring an active membership. */
    public function show(string $page): Response
    {
        $title = self::PAGES[$page];
        $this->set(compact('page', 'title') + ['breadcrumbs' => [
            ['label' => 'ホーム', 'url' => '/'], ['label' => $title],
        ]]);
        $this->setResponse($this->response->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Robots-Tag', 'noindex'));
        if ($page === 'terms' || $page === 'privacy') {
            $members = new MemberSessions($this->fetchTable('Categories')->getConnection());
            try {
                $policy = $members->policies()[strtoupper($page)];
                $document = $members->policyDocument($policy['id'], $policy['hash']);
                $this->set('policy', $policy);
            } catch (MemberAuthException) {
                $document = file_get_contents(ROOT . '/resources/policies/' . $page . '-draft.txt');
            }
            $this->set('document', $document);
        }
        if ($page === 'privacy') {
            $token = $this->request->getCookie(MemberSessions::COOKIE);
            $this->set('analytics', AnalyticsConsent::read($this->request));
            $this->set('actorContext', is_string($token) ? MemberSessions::actorContext($token)
                : GuestStore::actor($this->request->getCookie(GuestStore::COOKIE)));
        }
        $inbox = Configure::read('Contact.inboxWriter');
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
