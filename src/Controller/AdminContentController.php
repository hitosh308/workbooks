<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Admin\AdminDenied;
use App\Service\Admin\CertificationManagement;
use App\Service\Admin\ContentCatalog;
use App\Service\Admin\ContentChanges;
use App\Service\Admin\PresentationCatalog;
use App\Service\Admin\PresentationDecisions;
use App\Service\Admin\QuestionScope;
use App\Service\Admin\QuestionTree;
use App\Service\Admin\SourcePublicLink;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Response;

final class AdminContentController extends AdminController
{
    private Connection $db;
    private ContentCatalog $catalog;
    private CertificationManagement $certifications;
    private ContentChanges $changes;
    private QuestionTree $questionTree;
    private PresentationCatalog $presentation;
    private PresentationDecisions $decisions;

    /** @inheritDoc */
    public function initialize(): void
    {
        parent::initialize();
        /** @var \Cake\Database\Connection $db */
        $db = ConnectionManager::get('default');
        $this->db = $db;
        $this->catalog = new ContentCatalog($db, $this->getTableLocator());
        $this->certifications = new CertificationManagement($db);
        $this->changes = new ContentChanges($db, $this->catalog);
        $this->questionTree = new QuestionTree($db);
        $this->presentation = new PresentationCatalog($db);
        $this->decisions = new PresentationDecisions($db, $this->presentation);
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
                        return compact('id', 'detail', 'owner') + $this->certificationDetail($detail['certification']);
                    }
                    if ($section === 'exam-versions') {
                        $panel = $this->request->getQuery('panel');
                        $examTab = match ($panel) {
                            'scope' => 'scope',
                            'materials' => 'basic',
                            default => $this->request->getQuery('tab', 'basic'),
                        };
                        if (!is_string($examTab) || !isset(ContentCatalog::EXAM_VERSION_TABS[$examTab])) {
                            throw new AdminDenied('試験版の管理項目を確認してください。', 422);
                        }
                        $questionCounts = $examTab === 'practice'
                            ? $this->catalog->examQuestionCounts($cert, [$id])[$id] : null;

                        return compact('id', 'cert', 'detail', 'panel', 'examTab', 'questionCounts');
                    }
                    $previews = [];
                    foreach ($detail['versions'] ?? [] as $v) {
                        $previews[$v['id']] = $this->catalog->preview(
                            $v,
                            [$v['body'], ...array_column($v['choices'], 'body')],
                            [$v['explanation'], ...array_column($v['choices'], 'explanation')],
                        );
                    }

                    $scope = QuestionScope::read($this->db, (string)$cert, null);

                    $listState = $scope === null ? [] : $this->questionTree->folderLocation($scope);

                    return compact('id', 'cert', 'detail', 'previews', 'owner', 'scope', 'listState');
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
                isset($data['tab']) => 'certification',
                isset($data['examTab']) => $data['panel'] === 'materials' ? 'exam_materials' : 'exam_detail',
                isset($data['detail']) => 'detail',
                isset($data['tree']) => $section === 'questions' ? 'questions' : 'exam_versions',
                default => 'index',
            });
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /**
     * @param array<string,mixed> $certification Verified qualification.
     * @return array<string,mixed>
     */
    private function certificationDetail(array $certification): array
    {
        $tab = $this->request->getQuery('tab', 'basic');
        if (!is_string($tab) || !isset(ContentCatalog::CERTIFICATION_TABS[$tab])) {
            throw new AdminDenied('資格の管理項目を確認してください。', 422);
        }
        $cert = (int)$certification['id'];
        $editions = $this->catalog->certificationExams($cert);
        $requested = $this->request->getQuery('exam');
        if ($requested === null) {
            $edition = $editions[$certification['default_exam_version_id']] ?? (reset($editions) ?: null);
        } else {
            $edition = $editions[ContentChanges::id($requested)]
                ?? throw new AdminDenied('対象資格と試験版の所属を確認してください。', 404);
        }
        $exam = (int)($edition['id'] ?? 0);

        return compact('tab', 'certification', 'editions', 'edition') + match ($tab) {
            'basic' => [
                'categories' => $this->certifications->categories($cert),
                'profile' => $this->presentation->registeredProfile('profile', $cert, 0),
            ],
            'exam' => $edition === null ? [] : [
                'metrics' => $this->presentation->registeredProfile('metrics', $cert, $exam),
                'schedule' => $this->presentation->records('schedule', $exam),
            ],
            'materials' => ['materials' => $edition === null ? [] : $this->presentation->records('materials', $exam)],
            'publication' => ['pending' => array_slice($this->decisions->history(0, 0, 'DRAFT', $cert), 0, 5)],
        };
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
            if ($this->request->is('post')) {
                return $this->certificationError(
                    $error,
                    $path,
                    $target === null ? '資格を登録' : '資格を編集',
                    'basic',
                    fn(): array => $target === null ? [] : $this->presentation->scope(
                        'profile',
                        ContentChanges::id($target),
                        0,
                    ),
                );
            }

            return $this->rejected($error);
        }
    }

    /** Show the shared source and apply OWNER changes to its public link policy. */
    public function sourcePublicLink(string $target): Response
    {
        $path = $this->request->getPath();
        try {
            $id = ContentChanges::id($target);
            if ($this->request->is('post')) {
                $input = (array)$this->request->getData();
                $this->auth->importOperation(
                    $this->token,
                    'catalog-source-public-link',
                    fn(): array => SourcePublicLink::save($this->db, $id, $input),
                    password: is_string($input['current'] ?? null) ? $input['current'] : '',
                    targetType: 'sources',
                    ownerOnly: true,
                );

                return $this->response->withStatus(303)->withLocation($path);
            }
            $this->set($this->auth->contentScreen($this->token, fn(string $role): array => SourcePublicLink::read(
                $this->db,
                $id,
            ) + ['owner' => $role === 'OWNER', 'path' => $path]));

            return $this->render('source_public_link');
        } catch (AdminDenied $error) {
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

        $tree = $this->questionTree->browse($q, $statuses, $page, $expanded, $examPage, $exam, $questionPage);
        $scope = $tree['expanded'] === null ? null : QuestionScope::read(
            $this->db,
            (string)$tree['expanded'],
            is_int($tree['expandedExam']) ? (string)$tree['expandedExam'] : null,
        );

        return compact('q', 'statuses', 'tree', 'scope');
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

    /** Show a fixed group and the preview of each registered small question. */
    public function group(string $id): Response
    {
        try {
            $this->set($this->auth->contentScreen(
                $this->token,
                fn(): array => $this->catalog->groupPreview(ContentChanges::id($id)),
            ));

            return $this->render('question_group');
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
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
                    + match ($operation) {
                        'detach-material' => ['panel' => 'materials'],
                        'edit-exam' => ['tab' => 'basic'],
                        'test-settings' => ['tab' => 'practice'],
                        'default-exam', 'stop-exam', 'stop-certification' => ['tab' => 'publication'],
                        default => [],
                    }));
        } catch (AdminDenied $error) {
            if (in_array($operation, ['stop-certification', 'detach-material'], true)) {
                $detach = $operation === 'detach-material';
                try {
                    $cert = ContentChanges::id($input['cert'] ?? null);
                    $id = ContentChanges::id($input['id'] ?? null);
                } catch (AdminDenied) {
                    return $this->rejected($error);
                }
                $tab = $detach ? 'materials' : 'publication';
                $retry = '/admin/' . $section . '?' . http_build_query([
                    'cert' => $cert, 'id' => $id,
                ] + ($detach ? ['panel' => $tab] : ['tab' => $tab]));

                return $this->certificationError(
                    $error,
                    $retry,
                    $detach ? '対応教材の関連付け' : '資格の公開状態',
                    $tab,
                    fn(): array => $detach
                        ? $this->presentation->scope('materials', $cert, $id)
                        : ['cert' => $this->catalog->detail('certifications', $cert, $id)['certification']],
                );
            }

            return $this->rejected($error);
        }
    }
}
