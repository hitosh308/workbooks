<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Admin\AdminDenied;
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
        return $this->handle('import-history', function (ImportBatches $batches, int $admin) use ($autService): array {
            $history = ['history' => $batches->history($admin)];
            if (!$this->request->getParam('reviews')) {
                return $history;
            }
            $beforeReview = filter_var($this->request->getQuery('before_review'), FILTER_VALIDATE_INT);
            $beforeEvent = filter_var($this->request->getQuery('before_event'), FILTER_VALIDATE_INT);

            $role = $this->db->execute('SELECT role FROM admins WHERE id=?', [$admin])->fetchColumn(0);
            $publication = new Publication($this->db);
            $approval = $publication->autResult($this->request->getQuery('aut_group'));
            $aut = ($autService ?? new AutPublication($this->db))->dashboard(
                AutPublication::id($this->request->getQuery('aut_result')) ?? $approval['result'] ?? 0,
                AutPublication::id($this->request->getQuery('aut_before')) ?? PHP_INT_MAX,
                AutPublication::id($this->request->getQuery('aut_page')) ?? 1,
                $role === 'OWNER',
            );

            return $history + ['aut' => $aut, 'autApproval' => $approval] + $publication->dashboard(
                $beforeReview ?: PHP_INT_MAX,
                $beforeEvent ?: PHP_INT_MAX,
                $this->request->getQuery('group'),
            );
        });
    }

    /** Submit a human quality decision through the same authenticated admission gate. */
    public function qualityChange(string $operation): Response
    {
        try {
            $input = (array)$this->request->getData();
            $this->auth->importOperation(
                $this->token,
                'quality-' . $operation,
                fn($admin) => (new Publication($this->db))->change($operation, $input, $admin),
                password: is_string($input['current'] ?? null) ? $input['current'] : '',
                targetType: 'publication_event',
            );

            return $this->response->withStatus(303)->withLocation('/admin/quality');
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
                    $publication = new Publication($this->db, $autService);

                    return $operation === 'publish'
                        ? $publication->approveAut($input, $admin)
                        : $publication->change($operation, $input, $admin, aut: true);
                },
                password: is_string($input['current'] ?? null) ? $input['current'] : '',
                targetType: 'publication_event',
                beforeTransaction: fn() => $this->db->getWriteDriver()->execute(
                    'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ WRITE',
                )->closeCursor(),
                ownerOnly: true,
            );
            $query = ['aut_result' => AutPublication::id($input['result'] ?? null),
                'aut_group' => $result['group'] ?? null];

            return $this->response->withStatus(303)
                ->withLocation('/admin/quality?' . http_build_query($query) . '#aut-publication');
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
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
            $read = fn() => ContentExport::stream($this->db);
            $stream = $this->auth->importOperation($this->token, 'content-export', $read);

            return $this->response->withType('json')->withDownload('authoring-content.json')->withBody($stream);
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Dispatch through the shared authority and transaction boundary. */
    private function handle(string $action, Closure $work): Response
    {
        $api = str_starts_with($this->request->getUri()->getPath(), '/admin/api/');
        try {
            $files = null;
            $review = (bool)$this->request->getParam('reviews');
            $run = function (int $admin) use ($work, $review, &$files) {
                $files = new ImportFiles($this->db);
                $files->acquire();

                return $work(new ImportBatches($this->db, $files, $review), $admin, $files);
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
            $this->set($result + ['operation' => Text::uuid()]);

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
