<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Announcements;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;

final class AnnouncementsController extends AppController
{
    /** List the public announcements in descending publication order. */
    public function index(): Response
    {
        $category = $this->request->getQuery('category');
        $pageQuery = $this->request->getQuery('page', '1');
        $page = is_string($pageQuery) && strlen($pageQuery) <= 9
            ? filter_var($pageQuery, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if (
            $page === false
            || ($category !== null && (!is_string($category) || !isset(Announcements::CATEGORIES[$category])))
        ) {
            throw new NotFoundException();
        }

        $items = $this->announcements()->publicPage($category, $page);
        if ($page > 1 && !$items) {
            throw new NotFoundException();
        }
        $totalPages = max(1, (int)ceil((int)($items[0]['total'] ?? 0) / Announcements::PAGE_SIZE));
        $params = $category === null ? [] : ['category' => $category];
        $this->set(compact('items', 'category', 'page', 'totalPages') + [
            'previousUrl' => '/announcements?' . http_build_query($params + ['page' => $page - 1]),
            'nextUrl' => '/announcements?' . http_build_query($params + ['page' => $page + 1]),
        ]);

        return $this->render();
    }

    /** Use the same publication condition for direct links as for the list. */
    public function detail(string $id): Response
    {
        $item = $this->announcements()->published($id);
        if ($item === null) {
            throw new NotFoundException();
        }
        $this->set(compact('item'));

        return $this->render();
    }

    /** Open the default connection shared by the guest and member pages. */
    private function announcements(): Announcements
    {
        /** @var \Cake\Database\Connection $db */
        $db = ConnectionManager::get('default');

        return new Announcements($db);
    }
}
