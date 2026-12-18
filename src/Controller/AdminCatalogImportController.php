<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Admin\AdminDenied;
use App\Service\Admin\AutProduction;
use App\Service\Admin\CatalogImport;
use App\Service\Admin\CatalogImportInput;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Response;
use Cake\Utility\Security;
use RuntimeException;

final class AdminCatalogImportController extends AdminController
{
    private const PATH = '/admin/catalog/integrated-imports';
    private const REVIEW_REQUIRED = '入力を確認し、Dry Runをやり直してください。';

    /** Preview, return to the editor, or commit a successfully reviewed document. */
    public function index(): Response
    {
        try {
            $role = $this->auth->contentScreen($this->token, static fn(string $role): string => $role, touch: false);
            $this->set(['path' => self::PATH, 'owner' => $role === 'OWNER']);
            if (!$this->request->is('post')) {
                return $this->render('index');
            }
            $operation = $this->request->getData('operation');
            if ($operation === 'confirm' && $role !== 'OWNER') {
                throw new AdminDenied('確定登録はOWNERのみ操作できます。', 403);
            }

            return $this->submit($operation);
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Download one of the format examples referenced in the operation guide. */
    public function example(string $kind): Response
    {
        try {
            $this->auth->catalogPreview($this->token, static fn() => null);
            $v2 = str_ends_with($kind, '-v2');
            $format = $v2 ? CatalogImportInput::AUT_FORMAT : CatalogImportInput::FORMAT;
            $name = $format . '.' . ($v2 ? substr($kind, 0, -3) : $kind) . '.example.json';

            return $this->response->withFile(RESOURCES . 'catalog/' . $name, ['download' => true, 'name' => $name]);
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Keep the bounded source document available after validation, conflicts and explicit returns. */
    private function submit(mixed $operation): Response
    {
        $json = '';
        try {
            if (!in_array($operation, ['dry-run', 'edit', 'confirm'], true)) {
                throw new AdminDenied(self::REVIEW_REQUIRED, 422);
            }
            if ($operation === 'dry-run') {
                $paste = $this->request->getData('catalog_json', '');
                if (!is_string($paste)) {
                    throw new AdminDenied('JSONテキストを確認してください。', 422);
                }
                $json = $this->bounded($paste);
                $json = $this->readUpload($json);
            } else {
                $json = $this->reviewedJson();
            }
            if ($operation === 'edit') {
                $this->set('json', $json);

                return $this->render('index');
            }

            /** @var \Cake\Database\Connection $db */
            $db = ConnectionManager::get('default');
            $imports = new CatalogImport($db);
            if ($operation === 'confirm') {
                return $this->confirm($imports, new AutProduction($db), $json);
            }
            $preview = $imports->dryRun($this->token, $json);
            $confirmation = $preview['confirmation'];
            $proof = is_string($confirmation) ? $this->proof($json, $confirmation) : null;
            $this->set(compact('json', 'preview', 'proof'));
            $this->setResponse($this->response->withStatus($preview['status']));
        } catch (AdminDenied $error) {
            $status = $error->getCode();
            $message = $error->getMessage();
            if ($status === 409 && $error->validationCondition === CatalogImport::REQUEST_ID_CONFLICT) {
                $message .= ' JSONの request_id に新しいUUIDを指定し、Dry Runをやり直してください。';
            } elseif ($operation === 'confirm' && $status === 401) {
                $message .= ' ログイン状態とパスワードを確認し、Dry Runからやり直してください。';
            }
            $this->set(['message' => $message, 'json' => $json]);
            $this->setResponse($this->response->withStatus($status));
        }

        return $this->render('index');
    }

    /** Verify the successful review before invoking the service, including on a receipt replay. */
    private function confirm(CatalogImport $imports, AutProduction $aut, string $json): Response
    {
        $confirmation = $this->request->getData('confirmation');
        $proof = $this->request->getData('proof');
        if (
            !is_string($confirmation) || !preg_match('/\A[a-f0-9]{64}\z/', $confirmation)
            || !is_string($proof) || !hash_equals($this->proof($json, $confirmation), $proof)
        ) {
            throw new AdminDenied(self::REVIEW_REQUIRED, 422);
        }
        $password = $this->request->getData('current');
        $reason = $this->request->getData('reason');
        $receipt = $imports->confirm(
            $this->token,
            $json,
            $confirmation,
            is_string($password) ? $password : '',
            is_string($reason) ? $reason : '',
        );
        // The service has verified this document against the new or replayed receipt.
        $code = json_decode($json, true, 64, JSON_THROW_ON_ERROR)['certification_code'];
        $reservable = [];
        if (isset($receipt['aut_production'])) {
            $system = $aut->system();
            foreach ($aut->editions((int)$receipt['certification_id']) as $edition) {
                if (AutProduction::reservable($system, $edition)) {
                    $reservable[$edition['exam_code']] = $edition['profile_id'];
                }
            }
        }
        $this->set(compact('receipt', 'code', 'reservable'));

        return $this->render('complete');
    }

    /** Read the uploaded bytes once, preserving the pasted text if the upload cannot be used. */
    private function readUpload(string $paste): string
    {
        $file = $this->request->getUploadedFile('catalog_file');
        if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
            return $paste;
        }
        if (
            ($file->getSize() ?? 0) > CatalogImportInput::MAX_BYTES
            || in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
        ) {
            throw new AdminDenied('JSONは2 MiBまでです。', 413);
        }
        if (trim($paste) !== '') {
            throw new AdminDenied('JSONファイルか、貼り付けのどちらか一方を使用してください。', 422);
        }
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new AdminDenied('ファイルをアップロードできませんでした。', 422);
        }
        try {
            $json = $file->getStream()->read(CatalogImportInput::MAX_BYTES + 1);
        } catch (RuntimeException) {
            throw new AdminDenied('アップロードしたファイルを読み込めませんでした。', 422);
        }

        return $this->bounded($json);
    }

    /** Decode the form field without changing line endings or allocating an oversized decoded document. */
    private function reviewedJson(): string
    {
        $payload = $this->request->getData('catalog_payload');
        if (!is_string($payload)) {
            throw new AdminDenied(self::REVIEW_REQUIRED, 422);
        }
        if (strlen($payload) > 4 * intdiv(CatalogImportInput::MAX_BYTES + 2, 3)) {
            throw new AdminDenied('JSONは2 MiBまでです。', 413);
        }
        $json = base64_decode($payload, true);
        if ($json === false) {
            throw new AdminDenied(self::REVIEW_REQUIRED, 422);
        }

        return $this->bounded($json);
    }

    /** Enforce the same byte limit before preview, confirmation and return to the editor. */
    private function bounded(string $json): string
    {
        if (strlen($json) > CatalogImportInput::MAX_BYTES) {
            throw new AdminDenied('JSONは2 MiBまでです。', 413);
        }

        return $json;
    }

    /** Bind the service signature and exact source bytes to the authenticated browser session. */
    private function proof(string $json, string $confirmation): string
    {
        return hash_hmac(
            'sha256',
            'catalog-import-review:' . $this->token . ':' . $confirmation . ':' . hash('sha256', $json),
            Security::getSalt(),
        );
    }
}
