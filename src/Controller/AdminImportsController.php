<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Admin\AdminDenied;
use App\Service\Admin\QuestionScope;
use App\Service\Admin\QuestionTree;
use App\Service\Content\AutPublication;
use App\Service\Content\ContentExport;
use App\Service\Content\ImportBatches;
use App\Service\Content\ImportFiles;
use App\Service\Content\ImportPackage;
use App\Service\Content\Publication;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Response;
use Cake\Utility\Text;
use Closure;
use Psr\Http\Message\UploadedFileInterface;

final class AdminImportsController extends AdminController
{
    private Connection $db;

    /** @inheritDoc */
    public function initialize(): void
    {
        parent::initialize();
        /** @var \Cake\Database\Connection $db */
        $db = ConnectionManager::get('default');
        $this->db = $db;
    }

    /** Display the upload form and scoped history. */
    public function index(?AutPublication $autService = null): Response
    {
        return $this->importIndex($autService);
    }

    /** @param array<mixed>|null $selection Posted selection for an authorized business error. */
    private function importIndex(
        ?AutPublication $autService,
        ?AdminDenied $error = null,
        ?int $resultId = null,
        ?array $selection = null,
    ): Response {
        $index = function (
            ImportBatches $batches,
            int $admin,
            ImportFiles $files,
            ?QuestionScope $scope,
        ) use (
            $autService,
            $error,
            $resultId,
            $selection,
): array {
            if ($error === null && !$this->request->getParam('reviews')) {
                return ['panel' => $this->request->getQuery('panel') === 'history' ? 'history' : 'upload',
                    'history' => $batches->history($admin)];
            }
            $panel = $error === null ? $this->qualityPanel() : 'aut';
            $publication = new Publication($this->db);
            if ($panel !== 'aut') {
                $history = $panel === 'reviews' ? $batches->history($admin) : [];

                return compact('panel', 'history') + $publication->dashboard(
                    AutPublication::id($this->request->getQuery('before_review')) ?? PHP_INT_MAX,
                    AutPublication::id($this->request->getQuery('before_event')) ?? PHP_INT_MAX,
                    $this->request->getQuery('group'),
                    $scope,
                    AutPublication::id($this->request->getQuery('question_group')),
                );
            }

            $role = $this->db->execute('SELECT role FROM admins WHERE id=?', [$admin])->fetchColumn(0);
            $approval = $error === null ? $publication->autResult($this->request->getQuery('aut_group')) : null;
            $aut = ($autService ?? new AutPublication($this->db))->dashboard(
                $resultId ?? AutPublication::id($this->request->getQuery('aut_result')) ?? $approval['result'] ?? 0,
                AutPublication::id($this->request->getQuery('aut_before')) ?? PHP_INT_MAX,
                AutPublication::id($this->request->getQuery('aut_page')) ?? 1,
                $role === 'OWNER',
                $scope,
                AutPublication::DISPLAY_PAGE_SIZE,
            );
            if ((int)($aut['package']['id'] ?? 0) !== ($approval['result'] ?? 0)) {
                $approval = null;
            }

            $selected = $selection === null ? null : array_keys(array_intersect_key(
                array_fill_keys(array_filter($selection, 'is_string'), true),
                $aut['candidates'],
            ));

            return compact('panel', 'aut') + ['autApproval' => $approval, 'autError' => $error?->getMessage(),
                'autSelected' => $selected];
        };

        return $this->handle(
            'import-history',
            $index,
            status: $error?->getCode() ?? 200,
            reviewOverride: $error === null ? null : true,
        );
    }

    /** Route current tabs and earlier history URLs to their corresponding view. */
    private function qualityPanel(): string
    {
        $panel = $this->request->getQuery('panel');
        if (in_array($panel, ['aut', 'manual', 'history', 'reviews'], true)) {
            return $panel;
        }
        if ($this->request->getQuery('group') || $this->request->getQuery('before_event')) {
            return 'history';
        }

        return $this->request->getQuery('before_review') ? 'manual' : 'aut';
    }

    /** Submit a human quality decision through the same authenticated admission gate. */
    public function qualityChange(string $operation): Response
    {
        try {
            $input = (array)$this->request->getData();
            $result = $this->auth->importOperation(
                $this->token,
                'quality-' . $operation,
                function (int $admin) use ($operation, $input): array {
                    $this->questionScope();

                    return (new Publication($this->db))->change($operation, $input, $admin);
                },
                password: is_string($input['current'] ?? null) ? $input['current'] : '',
                targetType: 'publication_event',
            );

            if (in_array($operation, ['stop-group', 'stop-shared-material', 'stop-shared-image'], true)) {
                return $this->response->withStatus(303)
                    ->withLocation('/admin/questions/groups/' . (int)$input['group_id']);
            }
            $query = $this->qualityQuery();
            if ($operation === 'approve') {
                $query['group'] = $result['group'];
            } elseif ($operation === 'publish' && is_string($input['group'] ?? null)) {
                $query['group'] = $input['group'];
            }

            $history = in_array($operation, ['approve', 'publish'], true);
            $query['panel'] = $history ? 'history' : 'manual';

            return $this->qualityRedirect($query, $history ? '#approval-sets' : '#manual-reviews');
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Complete the owner-only AUT-005 approval or maintain a previously published AUT version. */
    public function autQualityChange(string $operation, ?AutPublication $autService = null): Response
    {
        try {
            $input = (array)$this->request->getData();
            $result = $this->auth->importOperation(
                $this->token,
                'quality-aut-' . $operation,
                function (int $admin) use ($operation, $input, $autService): array {
                    $scope = $this->questionScope();
                    $publication = new Publication($this->db, $autService);

                    return $operation === 'publish'
                        ? $publication->approveAut($input, $admin, $scope)
                        : $publication->change($operation, $input, $admin, aut: true);
                },
                password: is_string($input['current'] ?? null) ? $input['current'] : '',
                targetType: 'publication_event',
                beforeTransaction: fn() => $this->db->getWriteDriver()->execute(
                    'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ WRITE',
                )->closeCursor(),
                ownerOnly: true,
            );
            $query = array_filter([
                'aut_result' => AutPublication::id($input['result'] ?? null),
                'aut_group' => $result['group'] ?? null,
            ]) + array_intersect_key($this->qualityQuery(), array_flip([
                'cert', 'exam', 'aut_result', 'aut_before', 'aut_page',
            ]));

            return $this->qualityRedirect($query, '#aut-publication');
        } catch (AdminDenied $error) {
            if ($operation === 'publish' && in_array($error->getCode(), [409, 422], true)) {
                return $this->importIndex(
                    $autService,
                    $error,
                    AutPublication::id($input['result'] ?? null) ?? 0,
                    is_array($input['selected'] ?? null)
                        ? array_slice($input['selected'], 0, AutPublication::PAGE_SIZE) : [],
                );
            }

            return $this->rejected($error);
        }
    }

    /** @return array<string,string> Navigation only. Operation targets still come from the existing forms. */
    private function qualityQuery(): array
    {
        $query = [];
        $panel = $this->request->getQuery('panel');
        if (in_array($panel, ['aut', 'manual', 'history', 'reviews'], true)) {
            $query['panel'] = $panel;
        }
        $numeric = [
            'cert', 'exam', 'before_review', 'before_event', 'question_group', 'aut_result', 'aut_before', 'aut_page',
        ];
        foreach ($numeric as $key) {
            $value = $this->request->getQuery($key);
            if (AutPublication::id($value) !== null) {
                $query[$key] = (string)$value;
            }
        }
        foreach (['group', 'aut_group'] as $key) {
            $value = $this->request->getQuery($key);
            if (is_string($value) && preg_match('/\A[a-f0-9-]{36}\z/', $value)) {
                $query[$key] = $value;
            }
        }

        return $query;
    }

    /** Resolve the optional target in the authorized request. */
    private function questionScope(): ?QuestionScope
    {
        return QuestionScope::read($this->db, $this->request->getQuery('cert'), $this->request->getQuery('exam'));
    }

    /** @param array<string,string> $query Display state from the previous screen. */
    private function qualityRedirect(array $query, string $anchor): Response
    {
        $url = '/admin/quality' . ($query === [] ? '' : '?' . http_build_query($query));

        return $this->response->withStatus(303)->withLocation($url . $anchor);
    }

    /** Read one validation or commit result. */
    public function result(string $id): Response
    {
        return $this->handle('import-view', fn($batches, $admin) => $batches->detail($id, $admin));
    }

    /** Read the submitted upload only after authorization. */
    public function validatePackage(): Response
    {
        $validate = function (ImportBatches $batches, int $admin, ImportFiles $files): array {
            $upload = $this->request->getUploadedFile('file');
            if (!$upload instanceof UploadedFileInterface) {
                throw new AdminDenied('登録ファイルが必要です。', 400);
            }
            if ($upload->getError() !== UPLOAD_ERR_OK || $upload->getSize() > ImportPackage::MAX_UPLOAD) {
                throw new AdminDenied('JSONまたはZIPのファイルと容量を確認してください。', 413);
            }
            $path = $files->receive($upload);
            $ext = strtolower(pathinfo((string)$upload->getClientFilename(), PATHINFO_EXTENSION));
            $zip = file_get_contents($path, false, null, 0, 2) === 'PK';
            if ($ext !== ($zip ? 'zip' : 'json')) {
                throw new AdminDenied('拡張子と実形式が一致しません。', 422);
            }

            return $batches->validate($path, $admin);
        };

        return $this->handle('import-validate', $validate);
    }

    /** Confirm the selected package and hash. */
    public function commit(string $id): Response
    {
        return $this->handle('import-commit', fn($batches, $admin) => $batches->commit(
            $id,
            $admin,
            $this->request->getData('package_hash'),
            $this->request->getData('operation_id'),
        ));
    }

    /** Download the authoring snapshot. */
    public function export(): Response
    {
        try {
            $groups = $this->request->getQuery('format') === 'authoring-2';
            $read = fn() => ContentExport::stream($this->db, $groups);
            $stream = $this->auth->importOperation($this->token, 'content-export', $read);

            return $this->response->withType('json')->withDownload('authoring-content.json')->withBody($stream);
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Dispatch through the shared authority and transaction boundary. */
    private function handle(
        string $action,
        Closure $work,
        int $status = 200,
        ?bool $reviewOverride = null,
    ): Response {
        $api = str_starts_with($this->request->getUri()->getPath(), '/admin/api/');
        try {
            $files = null;
            $scope = null;
            $listState = [];
            $review = $reviewOverride ?? (bool)$this->request->getParam('reviews');
            $run = function (int $admin) use ($work, $review, $api, &$files, &$scope, &$listState) {
                $scope = $api ? null : $this->questionScope();
                if ($scope !== null) {
                    $listState = (new QuestionTree($this->db))->folderLocation($scope);
                }
                $files = new ImportFiles($this->db);
                $files->acquire();

                return $work(new ImportBatches($this->db, $files, $review), $admin, $files, $scope);
            };
            $this->set('reviewMode', $review);
            $action = $review ? str_replace('import-', 'review-', $action) : $action;
            $result = $this->auth->importOperation($this->token, $action, $run, function () use (&$files): void {
                $files?->release();
            });
            unset($result['id']);
            if ($api) {
                unset($result['diff'], $result['package_id'], $result['version_hashes']);

                $json = json_encode(['data' => $result], JSON_THROW_ON_ERROR);

                return $this->response->withType('json')->withStringBody($json);
            }
            $this->set($result + compact('scope', 'listState') + [
                'operation' => Text::uuid(), 'qualityQuery' => $this->qualityQuery(),
            ]);

            $this->setResponse($this->response->withStatus($status));

            return $this->render('index');
        } catch (AdminDenied $error) {
            if (!$api) {
                return $this->rejected($error);
            }
            $code = match ($error->getCode()) {
                400 => 'INVALID_REQUEST', 401 => 'AUTH_REQUIRED', 403 => 'ACCESS_DENIED', 404 => 'NOT_FOUND',
                409 => 'REVISION_CONFLICT',
                413 => 'FILE_TOO_LARGE', 422 => 'VALIDATION_ERROR', default => 'SERVICE_UNAVAILABLE',
            };

            return $this->response->withType('json')->withStatus($error->getCode())->withStringBody(json_encode([
                'error' => ['code' => $code, 'message' => $error->getMessage(), 'request_id' => Text::uuid()],
            ], JSON_THROW_ON_ERROR));
        }
    }
}
