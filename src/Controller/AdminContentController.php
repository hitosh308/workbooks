<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Admin\AdminDenied;
use App\Service\Admin\CertificationManagement;
use App\Service\Admin\ContentCatalog;
use App\Service\Admin\ContentChanges;
use App\Service\Admin\QuestionTree;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Response;

final class AdminContentController extends AdminController
{
    private ContentCatalog $catalog;
    private CertificationManagement $certifications;
    private ContentChanges $changes;
    private QuestionTree $questionTree;

    /** @inheritDoc */
    public function initialize(): void
    {
        parent::initialize();
        /** @var \Cake\Database\Connection $db */
        $db = ConnectionManager::get('default');
        $this->catalog = new ContentCatalog($db, $this->getTableLocator());
        $this->certifications = new CertificationManagement($db);
        $this->changes = new ContentChanges($db, $this->catalog);
        $this->questionTree = new QuestionTree($db);
    }

    /** Search the selected collection or preview one scoped record. */
    public function index(string $section): Response
    {
        try {
            $data = $this->auth->contentScreen($this->token, function (string $role) use ($section): array {
                $owner = $role === 'OWNER';
                if ($this->request->getQuery('id') !== null) {
                    $cert = ContentChanges::id($this->request->getQuery('cert'));
                    $id = ContentChanges::id($this->request->getQuery('id'));

                    $detail = $this->catalog->detail($section, $cert, $id);
                    if ($section === 'certifications') {
                        $detail['categories'] = $this->certifications->categories($cert);
                    }
                    $previews = [];
                    foreach ($detail['versions'] ?? [] as $v) {
                        $previews[$v['id']] = $this->catalog->preview(
                            $v,
                            [$v['body'], ...array_column($v['choices'], 'body')],
                            [$v['explanation'], ...array_column($v['choices'], 'explanation')],
                        );
                    }

                    return compact('id', 'cert', 'detail', 'previews', 'owner');
                }
                $q = $this->request->getQuery('q', '');
                $page = ContentChanges::id($this->request->getQuery('page', '1'));
                if (!is_string($q) || mb_strlen($q) > 200 || $page < 1 || $page > 1000000) {
                    throw new AdminDenied('検索条件を確認してください。', 422);
                }
                if ($section === 'questions') {
                    return $this->questionIndex($q, $page);
                }
                if ($section === 'exam-versions') {
                    $statuses = $this->statusFilter(ContentCatalog::EXAM_VERSION_STATUSES, '試験版ステータス');
                    $expanded = $this->request->getQuery('expanded');
                    $expanded = $expanded === null ? null : ContentChanges::id($expanded);
                    $examPage = ContentChanges::id($this->request->getQuery('examPage', '1'));
                    if (!mb_check_encoding($q, 'UTF-8') || $examPage < 1 || $examPage > 1000000) {
                        throw new AdminDenied('検索条件を確認してください。', 422);
                    }

                    return [
                        'q' => $q,
                        'statuses' => $statuses,
                        'tree' => $this->catalog->examVersionTree($q, $page, $expanded, $examPage, $statuses),
                    ];
                }
                if ($section !== 'certifications') {
                    throw new AdminDenied('管理画面を確認してください。', 404);
                }
                $rows = $this->catalog->searchCertifications($q, ($page - 1) * 50);
                $more = count($rows) > 50;

                return compact('page', 'q', 'more', 'owner') + ['rows' => array_slice($rows, 0, 50)];
            });
            $this->set($data + ['section' => $section]);

            return $this->render(match (true) {
                isset($data['detail']) => 'detail',
                isset($data['tree']) => $section === 'questions' ? 'questions' : 'exam_versions',
                default => 'index',
            });
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Display the OWNER form or commit a reauthenticated certification change. */
    public function manageCertification(?string $target = null): Response
    {
        $path = $this->request->getPath();
        try {
            if ($this->request->is('post')) {
                $input = $this->request->getData();
                $result = $this->auth->importOperation(
                    $this->token,
                    $target === null ? 'catalog-certification-create' : 'catalog-certification-edit',
                    fn(): array => $this->certifications->save(
                        $target === null ? null : ContentChanges::id($target),
                        $input,
                    ),
                    password: is_string($input['current'] ?? null) ? $input['current'] : '',
                    targetType: 'certifications',
                    ownerOnly: true,
                );
                $id = $result['id'];

                return $this->response->withStatus(303)
                    ->withLocation('/admin/certifications?' . http_build_query(['cert' => $id, 'id' => $id]));
            }
            $form = $this->auth->contentScreen($this->token, function (string $role) use ($target): array {
                if ($role !== 'OWNER') {
                    throw new AdminDenied('資格の登録・編集はOWNERのみ操作できます。', 403);
                }

                return $this->certifications->form($target === null ? null : ContentChanges::id($target));
            });
            $this->set($form + ['path' => $path]);

            return $this->render('manage_certification');
        } catch (AdminDenied $error) {
            if (in_array($error->getCode(), [404, 409, 422], true)) {
                $this->set(['message' => $error->getMessage(), 'path' => $path]);
                $this->setResponse($this->response->withStatus($error->getCode()));

                return $this->render('certification_error');
            }

            return $this->rejected($error);
        }
    }

    /** @return array<string,mixed> */
    private function questionIndex(string $q, int $page): array
    {
        $statuses = $this->statusFilter(QuestionTree::STATUSES, '問題版ステータス');
        $expanded = $this->request->getQuery('expanded');
        $expanded = $expanded === null ? null : ContentChanges::id($expanded);
        $exam = $this->request->getQuery('exam');
        $exam = $exam === null || $exam === QuestionTree::UNASSIGNED ? $exam : ContentChanges::id($exam);
        $examPage = ContentChanges::id($this->request->getQuery('examPage', '1'));
        $questionPage = ContentChanges::id($this->request->getQuery('questionPage', '1'));
        if (
            !mb_check_encoding($q, 'UTF-8')
            || min($examPage, $questionPage) < 1 || max($examPage, $questionPage) > 1000000
        ) {
            throw new AdminDenied('検索条件を確認してください。', 422);
        }

        return [
            'q' => $q,
            'statuses' => $statuses,
            'tree' => $this->questionTree->browse($q, $statuses, $page, $expanded, $examPage, $exam, $questionPage),
        ];
    }

    /**
     * @param list<string> $allowed Statuses in display order.
     * @return list<string>
     */
    private function statusFilter(array $allowed, string $label): array
    {
        $statuses = $this->request->getQuery('status', []);
        if (!is_array($statuses) || !array_is_list($statuses) || count($statuses) > count($allowed)) {
            throw new AdminDenied($label . 'を確認してください。', 422);
        }
        foreach ($statuses as $status) {
            if (!in_array($status, $allowed, true)) {
                throw new AdminDenied($label . 'を確認してください。', 422);
            }
        }
        $selected = array_values(array_intersect($allowed, $statuses));

        return $selected === $allowed ? [] : $selected;
    }

    /** Authorize preview media independently of a previous page load. */
    public function media(string $version, string $code): Response
    {
        try {
            return $this->auth->contentScreen(
                $this->token,
                fn() => $this->catalog->media(ContentChanges::id($version), $code, $this->response),
            );
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Apply one action to the record and revision displayed in its form. */
    public function change(string $section, string $operation): Response
    {
        $input = $this->request->getData();
        try {
            $this->auth->changeContent($this->token, $this->changes, $section, $operation, $input);

            return $this->response->withStatus(303)->withLocation('/admin/' . $section . '?' .
                http_build_query(['id' => $input['id'], 'cert' => $input['cert']]
                    + ($operation === 'detach-material' ? ['panel' => 'materials'] : [])));
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }
}
