<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Admin\AdminDenied;
use App\Service\Admin\CategoryManagement;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Response;

final class AdminCategoriesController extends AdminController
{
    private const PATH = '/admin/categories';

    /** List the category master with direct qualification counts. */
    public function index(): Response
    {
        try {
            $query = $this->request->getQuery('q', '');
            $keyword = is_string($query) ? mb_substr(trim($query), 0, 255) : '';
            $this->set($this->auth->contentScreen($this->token, fn(string $role): array => [
                'owner' => $role === 'OWNER',
                'categories' => $this->categories()->listing($keyword),
                'keyword' => $keyword,
            ]));

            return $this->render();
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Display the owner editor or commit the reauthenticated change. */
    public function manage(string $operation, string $target = '0'): Response
    {
        $id = (int)$target;
        $service = $this->categories();
        try {
            if ($this->request->is('post')) {
                $input = (array)$this->request->getData();
                $this->auth->importOperation(
                    $this->token,
                    'catalog-category-' . $operation,
                    fn(): array => $service->apply($operation, $id, $input),
                    password: is_string($input['current'] ?? null) ? $input['current'] : '',
                    targetType: 'categories',
                    ownerOnly: true,
                );

                return $this->response->withStatus(303)->withLocation(self::PATH);
            }
            $form = $this->auth->contentScreen(
                $this->token,
                static function (string $role) use ($service, $id): array {
                    if ($role !== 'OWNER') {
                        throw new AdminDenied('カテゴリの変更はOWNERのみ操作できます。', 403);
                    }

                    return $service->form($id);
                },
            );
            $this->set($form + ['operation' => $operation, 'path' => $this->request->getPath()]);

            return $this->render('manage');
        } catch (AdminDenied $error) {
            if (in_array($error->getCode(), [404, 409, 422], true)) {
                $this->set('message', $error->getMessage());
                $this->setResponse($this->response->withStatus($error->getCode()));

                return $this->render('conflict');
            }

            return $this->rejected($error);
        }
    }

    /** Use the connection shared with the administrator authentication service. */
    private function categories(): CategoryManagement
    {
        /** @var \Cake\Database\Connection $db */
        $db = ConnectionManager::get('default');

        return new CategoryManagement($db);
    }
}
