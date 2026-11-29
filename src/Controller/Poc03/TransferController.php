<?php
declare(strict_types=1);

namespace App\Controller\Poc03;

use App\Controller\AppController;
use App\Poc03\Rejected;
use App\Poc03\Sandbox;
use App\Poc03\Transfer;
use Cake\Core\Configure;
use Cake\Http\Response;
use Throwable;

final class TransferController extends AppController
{
    /**
     * Display the isolated verification page and handle its form submissions.
     */
    public function index(): ?Response
    {
        $request = $this->getRequest();
        if (
            !Sandbox::enabled() || Configure::read('debug') || $request->getUri()->getScheme() !== 'https' ||
            !in_array(strtolower((string)($request->getServerParams()['HTTPS'] ?? '')), ['on', '1'], true) ||
            $request->getAttribute('webroot') !== '/'
        ) {
            return new Response(['status' => 404]);
        }
        $request->allowMethod(['get', 'post']);
        $this->setResponse($this->getResponse()->withHeader('Cache-Control', 'no-store, private'));
        $session = $request->getSession();
        $member = $session->read('Poc03.member');
        $guest = $session->read('Poc03.guest');
        $preview = $session->read('Poc03.preview');
        $notice = '';
        if ($request->is('post')) {
            try {
                $operation = $request->getData('operation');
                if ($operation === 'login') {
                    $session->renew();
                    $member = getenv('POC03_FIXTURE_MEMBER') === 'sample-b' ? 'sample-b' : 'sample-a';
                    $session->write('Poc03.member', $member);
                } elseif ($operation === 'skip') {
                    $notice = '今回は移行しません。保存期限内に再開できます。';
                } elseif ($operation === 'fixture' && $guest === null) {
                    $guest = $this->transfer()->createGuest(Sandbox::records(), time() + 86400);
                    $session->write('Poc03.guest', $guest);
                } elseif ($operation === 'preview') {
                    $preview = $this->transfer()->preview($member, $guest ?? '');
                    $session->write('Poc03.preview', $preview);
                } elseif ($operation === 'migrate') {
                    if ($member === null) {
                        throw new Rejected('authentication-required', 401);
                    }
                    $id = $request->getData('transfer_id');
                    $digest = $request->getData('digest');
                    if (!is_string($id) || !is_string($digest)) {
                        throw new Rejected('invalid-transfer', 409);
                    }
                    $result = $this->transfer()->migrate(
                        $member,
                        $guest ?? '',
                        $id,
                        $digest,
                        $request->getData('consent') === 'yes',
                    );
                    $notice = sprintf('移行結果を確認しました。追加レコード %d 件。', $result['inserted']);
                }
            } catch (Rejected $error) {
                $this->setResponse($this->getResponse()->withStatus($error->getCode()));
                $notice = '操作を受け付けられませんでした。';
            } catch (Throwable) {
                $this->setResponse($this->getResponse()->withStatus(503));
                $notice = '処理を確認できませんでした。同じ移行を再試行してください。';
            }
        }
        $this->set(compact('member', 'guest', 'preview', 'notice'));

        return null;
    }

    /**
     * Create the transfer service with the PoC-only connection.
     */
    protected function transfer(): Transfer
    {
        return new Transfer(Sandbox::mysql());
    }
}
