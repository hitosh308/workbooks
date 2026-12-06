<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Admin\AdminDenied;
use App\Service\Admin\ContentChanges;
use App\Service\Operations\AdminOperations;
use App\Service\PublicQuestions;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Response;
use Cake\Utility\Text;
use RuntimeException;

final class AdminOperationsController extends AdminController
{
    private AdminOperations $operations;

    /** @inheritDoc */
    public function initialize(): void
    {
        parent::initialize();
        $db = ConnectionManager::get('default');
        if (!$db instanceof Connection) {
            throw new RuntimeException('Operations database unavailable');
        }
        $this->operations = new AdminOperations($db, new PublicQuestions($this->getTableLocator()));
    }

    /** Show current operational totals. */
    public function dashboard(): Response
    {
        try {
            $this->set($this->auth->contentScreen($this->token, $this->operations->dashboard(...)));

            return $this->render('dashboard');
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Render a collection or a single scoped form. */
    public function index(string $section): Response
    {
        $members = $section === 'members';
        try {
            $data = $this->auth->contentScreen($this->token, function () use ($section, $members): array {
                $query = $this->request->is('post') ? $this->request->getData() : $this->request->getQueryParams();
                if (!isset($query['id'])) {
                    return $this->operations->listing($members, $query);
                }
                $id = ContentChanges::id($query['id']);
                $row = $this->operations->detail($members, $id);
                $uuid = Text::uuid();
                $context = AdminOperations::signature($this->token, $section, $id, $uuid, $row['revision']);

                return compact('row', 'uuid', 'context');
            });
            $this->set($data + compact('section', 'members'));

            return $this->render(isset($data['row']) ? 'detail' : 'index');
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Commit a reauthenticated management operation. */
    public function change(string $section, string $id): Response
    {
        $members = $section === 'members';
        $input = $this->request->getData();
        $action = $input['action'] ?? '';
        $label = $members && is_string($action) && isset(AdminOperations::ACTIONS[$action])
            ? 'member-' . $action : 'report-update';
        try {
            $target = ContentChanges::id($id);
            $this->auth->importOperation(
                $this->token,
                $label,
                fn(int $admin) => $this->operations->change($admin, $this->token, $section, $target, $input),
                password: is_string($input['current'] ?? null) ? $input['current'] : '',
                targetType: $members ? 'member' : 'question_report',
                beforeTransaction: fn() => $this->operations->protectTarget($this->token, $section, $target, $input),
            );

            return $this->response->withStatus(303)->withLocation('/admin/' . $section . '?id=' . $id);
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }
}
