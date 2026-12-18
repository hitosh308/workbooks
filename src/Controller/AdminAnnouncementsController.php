<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Admin\AdminDenied;
use App\Service\Admin\AnnouncementManagement;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Response;

final class AdminAnnouncementsController extends AdminController
{
    private const PATH = '/admin/announcements';

    /** List announcements and their current publication status. */
    public function index(): Response
    {
        try {
            $this->set('items', $this->auth->contentScreen($this->token, fn(): array => $this->service()->listing()));

            return $this->render();
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Display the editor or a read-only view based on the authenticated role and stored status. */
    public function edit(string $id = ''): Response
    {
        try {
            return $this->editor($id);
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Commit an audited draft save, publication or stop. */
    public function change(string $operation, string $id = ''): Response
    {
        $input = (array)$this->request->getData();
        $ownerOnly = $operation !== 'draft';
        try {
            $this->auth->importOperation(
                $this->token,
                'announcement-' . $operation,
                fn(): array => $this->service()->apply($operation, $id, $input),
                password: $ownerOnly && is_string($input['current'] ?? null) ? $input['current'] : null,
                targetType: 'announcements',
                ownerOnly: $ownerOnly,
            );

            return $this->response->withStatus(303)->withLocation(self::PATH);
        } catch (AdminDenied $error) {
            if (in_array($error->getCode(), [409, 422], true)) {
                return $this->editor($id, $error, $input);
            }

            return $this->rejected($error);
        }
    }

    /**
     * Keep submitted text on validation failure, and reload the current row after a conflict.
     *
     * @param string $id Announcement ID or an empty string for creation.
     * @param \App\Service\Admin\AdminDenied|null $error Rejected form submission.
     * @param array<string,mixed> $input Submitted form.
     */
    private function editor(string $id, ?AdminDenied $error = null, array $input = []): Response
    {
        try {
            $form = $this->auth->contentScreen($this->token, fn(string $role): array => $this->service()->form($id)
                + ['owner' => $role === 'OWNER']);
        } catch (AdminDenied $denied) {
            return $this->rejected($denied);
        }

        if ($error !== null) {
            $this->setResponse($this->response->withStatus($error->getCode()));
            $this->set('message', $error->getMessage());
            if (
                $error->getCode() === 422
                && ($form['id'] === '' || ($input['revision'] ?? null) === $form['revision'])
            ) {
                foreach (['category', 'title', 'body', 'starts_at', 'ends_at', 'related_url'] as $key) {
                    if (is_string($input[$key] ?? null)) {
                        $form[$key] = mb_substr($input[$key], 0, 8001);
                    }
                }
            }
        }
        $this->set($form);

        return $this->render('edit');
    }

    /** Use the same connection as AdminAuth. */
    private function service(): AnnouncementManagement
    {
        /** @var \Cake\Database\Connection $db */
        $db = ConnectionManager::get('default');

        return new AnnouncementManagement($db);
    }
}
