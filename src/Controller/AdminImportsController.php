<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Admin\AdminDenied;
use App\Service\Content\ContentExport;
use App\Service\Content\ImportBatches;
use App\Service\Content\ImportFiles;
use App\Service\Content\ImportPackage;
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
    public function index(): Response
    {
        return $this->handle('import-history', function (ImportBatches $batches, int $admin): array {
            return ['history' => $batches->history($admin)];
        });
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
            $run = function (int $admin) use ($work, &$files) {
                $files = new ImportFiles($this->db);
                $files->acquire();

                return $work(new ImportBatches($this->db, $files), $admin, $files);
            };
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
