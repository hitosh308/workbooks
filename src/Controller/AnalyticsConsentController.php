<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Account\AnalyticsConsent;
use App\Service\Account\AnalyticsEvents;
use App\Service\Account\MemberSessions;
use App\Service\Practice\GuestStore;
use App\Service\Release\ReleaseMode;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Exception\ServiceUnavailableException;
use Cake\Http\Response;
use Cake\Validation\Validation;

final class AnalyticsConsentController extends AppController
{
    /** Serve a separate, opaque document so the tag cannot inspect forms, navigation or learner data. */
    public function frame(): Response
    {
        $stream = AnalyticsEvents::stream();
        if (
            $stream === '' || AnalyticsEvents::generation($this->request) === null || $this->request->getQueryParams()
            || $this->request->getHeaderLine('Sec-Fetch-Dest') !== 'iframe'
        ) {
            throw new NotFoundException();
        }
        $this->viewBuilder()->disableAutoLayout();
        $this->set('stream', $stream);
        $this->setResponse($this->response->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Robots-Tag', 'noindex')->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Content-Security-Policy', "sandbox allow-scripts; default-src 'none'; "
                . "frame-ancestors 'self'; script-src 'self' https://www.googletagmanager.com; "
                . 'connect-src https://*.google-analytics.com '
                . "https://*.analytics.google.com; img-src https://*.google-analytics.com; base-uri 'none'"));

        return $this->render('frame');
    }

    /** Update API20 for the current browser without changing its learning or authentication state. */
    public function update(): Response
    {
        if ($this->request->getPath() !== '/api/v1/analytics-consent') {
            throw new NotFoundException();
        }
        $this->request->allowMethod(['put']);
        $token = ReleaseMode::guest() ? null : $this->request->getCookie(MemberSessions::COOKIE);
        $context = GuestStore::actor($this->request->getCookie(GuestStore::COOKIE));
        if ($token !== null) {
            $db = ConnectionManager::get('default');
            if (!$db instanceof Connection) {
                throw new ServiceUnavailableException();
            }
            (new MemberSessions($db))->authenticate($token)->requireMember();
            $context = MemberSessions::actorContext($token);
        }
        if (!hash_equals($context, $this->request->getHeaderLine('X-Actor-Context'))) {
            throw new ForbiddenException('現在の利用状態で画面を開き直してください。');
        }

        $input = $this->request->getData();
        $operation = $input['operation_id'] ?? null;
        $enabled = $input['analytics_enabled'] ?? null;
        $contentType = strtolower(trim(explode(';', $this->request->getHeaderLine('Content-Type'), 2)[0]));
        if (
            $contentType !== 'application/json' || count($input) !== 2 || !is_string($operation)
            || !Validation::uuid($operation) || !is_bool($enabled)
        ) {
            throw new BadRequestException('解析設定の指定を確認してください。');
        }

        $secure = $this->request->getUri()->getScheme() === 'https';

        return $this->response->withType('json')
            ->withCookie(AnalyticsEvents::signal($enabled, $secure, AnalyticsEvents::generation($this->request)))
            ->withCookie(AnalyticsConsent::cookie($enabled, $secure))
            ->withStringBody(json_encode([
                'data' => ['operation_id' => $operation, 'saved' => true],
            ], JSON_THROW_ON_ERROR));
    }
}
