<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Admin\AdminAuth;
use App\Service\Admin\AdminDenied;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Response;

abstract class AdminController extends AppController
{
    protected AdminAuth $auth;
    protected string $token;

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

    /** Render an audited denial without reflecting request data. */
    protected function rejected(AdminDenied $error): Response
    {
        $this->set('message', $error->getMessage());
        $this->setResponse($this->response->withStatus($error->getCode()));

        return $this->render('/AdminAuth/rejected');
    }
}
