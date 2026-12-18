<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Admin\AdminDenied;
use App\Service\Admin\CatalogImportInput;
use App\Service\Admin\ContentChanges;
use App\Service\Admin\PresentationApprovalFailure;
use App\Service\Admin\PresentationCatalog;
use App\Service\Admin\PresentationDecisions;
use App\Service\Admin\PresentationImport;
use App\Service\Admin\PresentationInput;
use App\Service\Content\ImportPackage;
use App\Service\MaterialImages;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Response;
use Cake\Utility\Text;
use Closure;
use PDOException;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

/** @phpstan-import-type ApprovalSelection from \App\Service\Admin\PresentationDecisions */
final class AdminPresentationController extends AdminController
{
    private Connection $db;
    private PresentationCatalog $catalog;

    /** @inheritDoc */
    public function initialize(): void
    {
        parent::initialize();
        /** @var \Cake\Database\Connection $db */
        $db = ConnectionManager::get('default');
        $this->db = $db;
        $this->catalog = new PresentationCatalog($db);
    }

    /** Dispatch management reads, dry runs, authorized draft saves and reasoned stops. */
    public function manage(string $cert, string $exam, string $kind): Response
    {
        $path = '/admin/catalog/' . $cert . '/' . $exam . '/' . $kind;
        $tab = match ($kind) {
            'profile' => 'basic',
            'metrics', 'schedule' => 'exam',
            default => 'materials',
        };
        try {
            $certId = ContentChanges::id($cert);
            $examId = ContentChanges::id($exam);
            $this->set(compact('certId', 'examId', 'path', 'kind', 'tab'));
            if ($this->request->is('post')) {
                return $this->submit($kind, $certId, $examId, $path);
            }
            $view = $this->auth->contentScreen($this->token, function () use ($kind, $certId, $examId): array {
                $scope = $this->catalog->scope($kind, $certId, $examId);

                return $this->catalog->screen(
                    $kind,
                    $scope,
                    PresentationInput::code($this->request->getQuery('code')),
                    ContentChanges::id($this->request->getQuery('draft', '0')),
                    ContentChanges::id($this->request->getQuery('copy', '0')),
                ) + $scope;
            });
            $this->set($view);

            return $this->render('manage');
        } catch (AdminDenied $error) {
            if (isset($certId, $examId)) {
                return $this->certificationError(
                    $error,
                    $path,
                    PresentationCatalog::KINDS[$kind][1],
                    $tab,
                    fn(): array => $this->catalog->scope($kind, $certId, $examId),
                );
            }

            return $this->rejected($error);
        }
    }

    /** Accept a JSON file or pasted JSON, then render a read-only review or save the reviewed batch. */
    public function imports(): Response
    {
        $path = '/admin/catalog/imports';
        $imports = new PresentationImport($this->db, $this->catalog);
        try {
            if (!$this->request->is('post')) {
                $this->auth->contentScreen($this->token, static fn() => null);
                $this->set(compact('path'));

                return $this->render('imports');
            }
            $operation = $this->request->getData('operation');
            if ($operation === 'dry-run') {
                $view = $this->auth->contentScreen($this->token, function () use ($imports): array {
                    $json = '';
                    try {
                        $json = $this->importJson();

                        return ['json' => $json, 'preview' => $imports->plan(
                            PresentationImport::parse($json),
                            PresentationImport::payloadHash($json),
                        )];
                    } catch (AdminDenied $error) {
                        return [
                            'json' => $json, 'inputError' => $error->getMessage(), 'statusCode' => $error->getCode(),
                        ];
                    }
                }, touch: false);
                $this->set($view + compact('path'));
                $status = $view['statusCode'] ?? ($view['preview']['errors'] ? 422 : 200);
                $this->setResponse($this->response->withStatus($status));

                return $this->render('imports');
            }
            if ($operation !== 'save-batch') {
                throw new AdminDenied('一括登録の操作を確認してください。', 422);
            }
            $planHash = $this->hex('plan_hash', 64);
            $reason = $this->reason();
            $saved = $this->auth->importOperation(
                $this->token,
                'catalog-batch-save',
                function (int $actor) use ($imports, $planHash, $reason): array {
                    $json = $this->importJson();

                    return $imports->save(
                        PresentationImport::parse($json),
                        $actor,
                        PresentationImport::payloadHash($json),
                        $planHash,
                        $reason,
                    );
                },
                password: $this->password(),
                targetType: 'catalog_import_batches',
            );

            return $this->redirectTo('/admin/catalog/drafts', ['batch' => $saved['id'], 'saved' => 1]);
        } catch (AdminDenied $error) {
            return $this->certificationError($error, $path, '表示情報の一括登録', 'basic', static fn(): array => []);
        }
    }

    /** Show draft, apply and cancellation history for a batch or across the catalog. */
    public function drafts(): Response
    {
        try {
            $batch = ContentChanges::id($this->request->getQuery('batch', '0'));
            $before = ContentChanges::id($this->request->getQuery('before', '0'));
            $certFilter = $this->request->getQuery('cert');
            $certId = $certFilter === null ? null : ContentChanges::id($certFilter);
            $view = $this->request->getQuery('view', 'items');
            $status = $this->request->getQuery('status', '');
            if (
                !in_array($view, ['items', 'receipts'], true)
                || ($status !== '' && (!is_string($status) || !isset(PresentationDecisions::STATES[$status])))
            ) {
                throw new AdminDenied('明細の状態を確認してください。', 422);
            }
            $decisions = new PresentationDecisions($this->db, $this->catalog);
            $data = $this->auth->contentScreen($this->token, function () use (
                $decisions,
                $view,
                $certId,
                $batch,
                $before,
                $status,
            ): array {
                $certId ??= $batch === 0 ? 0 : $decisions->receiptCertification($batch);
                $cert = $certId === 0 ? null : $this->catalog->scope('profile', $certId, 0)['cert'];
                $choices = $decisions->historyCertifications();
                $items = $view === 'receipts' ? $decisions->receipts($certId, $before)
                    : $decisions->history($batch, $before, $status === '' ? null : $status, $certId);

                return compact('cert', 'choices', 'items', 'certId');
            });
            $items = $data['items'];
            $next = count($items) > 50 ? (int)$items[49]['id'] : null;
            $this->set(['items' => array_slice($items, 0, 50)] + $data
                + compact('batch', 'status', 'next', 'before', 'view'));

            return $this->render('drafts');
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Inspect the entire integrated receipt and atomically approve the selected items. */
    public function receiptApproval(string $batch): Response
    {
        $path = '/admin/catalog/drafts/batches/' . $batch . '/approval';
        $decisions = new PresentationDecisions($this->db, $this->catalog);
        $result = null;
        try {
            $batchId = ContentChanges::id($batch);
            if ($this->request->is('post')) {
                $result = $this->auth->approvePresentationReceipt(
                    $this->token,
                    $this->password(),
                    $decisions,
                    $batchId,
                    ContentChanges::id($this->request->getData('cert')),
                    $this->uuid($this->request->getData('decision_id')),
                    $this->reason(),
                    $this->approvalSelection(),
                );
            }

            return $this->receiptApprovalScreen($decisions, $batchId, $path, $result);
        } catch (AdminDenied $error) {
            if (!isset($batchId) || !$this->request->is('post') || in_array($error->getCode(), [401, 403], true)) {
                return $this->rejected($error);
            }
        } catch (PresentationApprovalFailure $failure) {
            $error = new AdminDenied($failure->getMessage(), $failure->getCode());
        } catch (PDOException) {
            $error = new AdminDenied('一括承認の結果を確認できませんでした。受付を開き直して確認してください。', 503);
        }

        if (!isset($batchId)) {
            return $this->rejected($error);
        }

        return $this->certificationError(
            $error,
            $path,
            'この受付の下書きを一括承認',
            'publication',
            fn(): array => $this->catalog->scope(
                'profile',
                (int)$decisions->approvalReceipt($batchId)['certification_id'],
                0,
            ),
        );
    }

    /**
     * Load the receipt and each still-pending decision for the history screen.
     *
     * @param array<string,mixed>|null $result Confirmed or replayed operation.
     */
    private function receiptApprovalScreen(
        PresentationDecisions $decisions,
        int $batchId,
        string $path,
        ?array $result,
    ): Response {
        $data = $this->auth->contentScreen($this->token, function (string $role) use ($decisions, $batchId): array {
            $receipt = $decisions->approvalReceipt($batchId);
            $certId = (int)$receipt['certification_id'];
            $max = CatalogImportInput::MAX_PRESENTATION_ROWS;
            $items = $decisions->history($batchId, 0, null, $certId, $max + 1);
            if (count($items) > $max) {
                throw new AdminDenied('この受付の明細数を確認してください。', 409);
            }
            $reviews = [];
            foreach ($items as $item) {
                if ($item['status'] === 'DRAFT') {
                    $reviews[$item['id']] = $decisions->review((int)$item['id']);
                }
            }

            return compact('receipt', 'certId', 'items', 'reviews')
                + $this->catalog->scope('profile', $certId, 0) + ['owner' => $role === 'OWNER'];
        });
        $this->set($data + compact('result') + [
            'view' => 'approval', 'approvalPath' => $path, 'decisionId' => Text::uuid(),
        ]);

        return $this->render('drafts');
    }

    /** @return ApprovalSelection */
    private function approvalSelection(): array
    {
        $selected = $this->request->getData('selected');
        $items = $this->request->getData('items');
        if (
            !is_array($selected) || !$selected || count($selected) > CatalogImportInput::MAX_PRESENTATION_ROWS
            || !is_array($items) || count($items) > CatalogImportInput::MAX_PRESENTATION_ROWS
        ) {
            throw new AdminDenied('一括承認する明細を選択してください。', 422);
        }
        if ($this->request->getData('impact_confirmed') !== '1') {
            throw new AdminDenied('選択した明細の差分と影響範囲を確認してください。', 422);
        }
        $selection = [];
        foreach ($selected as $value) {
            $id = ContentChanges::id($value);
            $entry = $items[$id] ?? null;
            $hash = is_array($entry) ? ($entry['plan_hash'] ?? null) : null;
            if (
                $id === 0 || isset($selection[$id]) || !is_array($entry)
                || !is_string($hash) || strlen($hash) !== 64 || !ctype_xdigit($hash)
            ) {
                throw new AdminDenied('明細 #' . $id . ' の選択と承認内容を確認してください。', 422);
            }
            try {
                $revision = ContentChanges::id($entry['revision'] ?? null);
            } catch (AdminDenied $error) {
                throw new AdminDenied('明細 #' . $id . ' の改訂を確認してください。', 422, $error);
            }
            $selection[$id] = compact('revision', 'hash') + [
                'republish' => ($entry['republish'] ?? null) === '1',
                'videoConfirmed' => ($entry['video_confirmed'] ?? null) === '1',
            ];
        }

        return $selection;
    }

    /** Review and decide one item, including a draft saved by the individual editor. */
    public function draft(string $item): Response
    {
        $path = '/admin/catalog/drafts/' . $item;
        $decisions = new PresentationDecisions($this->db, $this->catalog);
        try {
            $id = ContentChanges::id($item);
            if (!$this->request->is('post')) {
                $view = $this->auth->contentScreen(
                    $this->token,
                    fn(string $role) => $decisions->review($id) + ['owner' => $role === 'OWNER'],
                );
                $this->set($view + ['path' => $path, 'decisionId' => Text::uuid(), 'cancelId' => Text::uuid()]);

                return $this->render('draft');
            }
            $operation = $this->request->getData('operation');
            if (!in_array($operation, ['approve', 'cancel'], true)) {
                throw new AdminDenied('明細の操作を確認してください。', 422);
            }
            $uuid = $this->uuid($this->request->getData('decision_id'));
            $revision = ContentChanges::id($this->request->getData('draft_revision'));
            $planHash = $this->hex('plan_hash', 64);
            $reason = $this->reason();
            $approve = $operation === 'approve';
            $republish = $approve && $this->request->getData('republish') === '1';
            $confirmed = $this->request->getData('impact_confirmed') === '1';
            $videoConfirmed = $approve && $this->request->getData('video_confirmed') === '1';
            $decide = function (int $actor) use (
                $decisions,
                $id,
                $operation,
                $uuid,
                $revision,
                $planHash,
                $reason,
                $republish,
                $confirmed,
                $videoConfirmed,
            ): array {
                if ($operation === 'approve' && !$confirmed) {
                    throw new AdminDenied('承認する差分と影響範囲を確認してください。', 422);
                }

                return $decisions->decide(
                    $id,
                    $actor,
                    $operation,
                    $uuid,
                    $revision,
                    $planHash,
                    $reason,
                    $republish,
                    $videoConfirmed,
                );
            };
            $this->auth->importOperation(
                $this->token,
                'catalog-draft-' . $operation,
                $decide,
                password: $this->password(),
                targetType: 'catalog_import_items',
                ownerOnly: $approve,
            );

            return $this->redirectTo($path, ['decided' => 1]);
        } catch (AdminDenied $error) {
            if (isset($id) && $this->request->is('post')) {
                return $this->certificationError(
                    $error,
                    $path,
                    '下書きの個別確認・承認',
                    'publication',
                    fn(): array => array_intersect_key($decisions->review($id), ['cert' => true, 'exam' => true]),
                );
            }

            return $this->rejected($error);
        }
    }

    /** Bound the uploaded stream before decoding and reject mixed input sources. */
    private function importJson(): string
    {
        $json = $this->request->getData('catalog_json', '');
        $file = $this->request->getUploadedFile('catalog_file');
        if (!is_string($json)) {
            throw new AdminDenied('JSONを入力してください。', 422);
        }
        if ($file !== null && $file->getError() !== UPLOAD_ERR_NO_FILE) {
            if (
                $file->getSize() > PresentationImport::MAX_BYTES
                || in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ) {
                throw new AdminDenied('JSONは1 MiBまでです。', 413);
            }
            if (trim($json) !== '' || $file->getError() !== UPLOAD_ERR_OK) {
                throw new AdminDenied('アップロードまたは貼り付けのいずれかで入力してください。', 422);
            }
            $json = $file->getStream()->read(PresentationImport::MAX_BYTES + 1);
        }
        if (strlen($json) > PresentationImport::MAX_BYTES) {
            throw new AdminDenied('JSONは1 MiBまでです。', 413);
        }
        if (trim($json) === '') {
            throw new AdminDenied('JSONを入力してください。', 422);
        }

        return $json;
    }

    /** Stream only a verified, rights-confirmed material image to the active administrator. */
    public function image(string $code): Response
    {
        try {
            return $this->auth->contentScreen($this->token, function () use ($code): Response {
                $image = $this->catalog->image($code);
                $path = $image === null ? null : $this->catalog->imagePath($image);
                if ($path === null) {
                    throw new AdminDenied('表示できる教材画像が見つかりません。', 404);
                }

                return $this->response->withFile($path)->withType($image['mime_type'])
                    ->withHeader('Cache-Control', 'private, no-store')->withHeader('X-Content-Type-Options', 'nosniff');
            });
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Parse the common edit envelope and dispatch a single operation. */
    private function submit(string $kind, int $cert, int $exam, string $path): Response
    {
        $operation = $this->request->getData('operation');
        if (!in_array($operation, ['preview', 'save', 'stop', 'stop-offer', 'upload'], true)) {
            throw new AdminDenied('管理操作を確認してください。', 422);
        }
        if ($operation === 'upload' && $kind === 'images') {
            return $this->upload($cert, $exam, $path);
        }
        $code = PresentationInput::code($this->request->getData('code'));
        if ($code !== null && !in_array($kind, ['schedule', 'materials', 'images'], true)) {
            throw new AdminDenied('対象コードを確認してください。', 422);
        }
        $revision = $this->hex('revision', 64);
        if ($operation === 'stop' || ($operation === 'stop-offer' && $kind === 'materials')) {
            $this->stop($operation, $kind, $cert, $exam, $code, $revision);

            return $this->redirectTo($path, ['code' => $code]);
        }
        if (!in_array($operation, ['preview', 'save'], true) || $kind === 'images') {
            throw new AdminDenied('管理操作を確認してください。', 422);
        }

        $draft = ContentChanges::id($this->request->getData('draft', '0'));
        $copy = ContentChanges::id($this->request->getData('copy', '0'));
        $confirmed = $this->request->getData('copy_confirmed') === '1';
        $sourceHash = $copy === 0 ? null : $this->hex('source_hash', 64);
        $fields = $this->fields($kind);
        $offer = $this->request->getData('offer_enabled') === '1' ? $this->request->getData('offer') : null;
        if ($offer !== null && !is_array($offer)) {
            throw new AdminDenied('販売先の登録内容を確認してください。', 422);
        }
        $requestId = $this->uuid($this->request->getData('request_id'));
        $group = null;
        $groupInput = $this->request->getData('material_group');
        if ($groupInput !== null) {
            if (
                $kind !== 'materials' || $draft === 0 || !is_array($groupInput)
                || array_diff_key($groupInput, ['editions' => true, 'offers' => true])
                || !is_array($groupInput['editions'] ?? []) || !is_array($groupInput['offers'] ?? [])
            ) {
                throw new AdminDenied('下書きの試験版または販売先を確認してください。', 422);
            }
            $group = $groupInput + ['editions' => [], 'offers' => []];
        }
        $prepare = fn(bool $lock) => $this->catalog->plan(
            $kind,
            $this->catalog->scope($kind, $cert, $exam, $lock),
            $code,
            $fields,
            $offer,
            $draft,
            $copy,
            $confirmed,
            $lock,
            $revision,
            $sourceHash,
            $group,
        );

        if ($operation === 'preview') {
            $view = $this->auth->contentScreen($this->token, function () use (
                $kind,
                $cert,
                $exam,
                $code,
                $draft,
                $copy,
                $prepare,
            ): array {
                $scope = $this->catalog->scope($kind, $cert, $exam);

                return $this->catalog->screen($kind, $scope, $code, $draft, $copy)
                    + ['plan' => $prepare(false)] + $scope;
            });
            foreach (['editions' => 'groupEditions', 'offers' => 'groupOffers'] as $type => $viewKey) {
                foreach ($group[$type] ?? [] as $id => $values) {
                    $view[$viewKey][$id] = $values + $view[$viewKey][$id];
                }
            }
            $this->set(array_replace($view, [
                'fields' => $view['plan']['payload']['fields'],
                'offer' => $offer ?? [], 'requestId' => $requestId,
                'copyConfirmed' => $confirmed,
                'previewImage' => $view['plan']['image'],
            ]));

            return $this->render('manage');
        }

        $reason = $this->reason();
        $planHash = $this->hex('plan_hash', 64);
        $inputHash = PresentationCatalog::digest([
            $cert, $exam, $kind, $code, $fields, $offer, $copy, $confirmed, $sourceHash, $reason,
        ]);
        $result = $this->auth->importOperation(
            $this->token,
            'catalog-draft-save',
            function (int $actor) use (
                $kind,
                $cert,
                $exam,
                $draft,
                $requestId,
                $inputHash,
                $prepare,
                $planHash,
                $reason,
            ): array {
                if ($draft === 0) {
                    $this->catalog->scope($kind, $cert, $exam, true);
                    $saved = $this->catalog->replay($cert, $actor, $requestId, $inputHash);
                    if ($saved !== null) {
                        return $saved;
                    }
                }
                $plan = $prepare(true);
                if (!hash_equals($plan['planHash'], $planHash)) {
                    throw new AdminDenied('変更差分を再確認してください。', 409);
                }

                return $this->catalog->save($plan, $cert, $actor, $requestId, $inputHash, $reason);
            },
            password: $this->password(),
            targetType: 'catalog_import_items',
        );

        return $this->redirectTo($path, ['draft' => $result['id'], 'saved' => 1]);
    }

    /** @return array<string,mixed> Shared typed fields from standard HTML controls. */
    private function fields(string $kind): array
    {
        $fields = $this->request->getData('fields');
        if (!is_array($fields)) {
            throw new AdminDenied('変更項目を確認してください。', 422);
        }
        if ($kind === 'schedule') {
            foreach (PresentationInput::BOUNDARIES as $key => [, $label]) {
                $raw = $fields[$key] ?? null;
                if ($raw !== null && !is_string($raw)) {
                    throw new AdminDenied($label . 'を確認してください。', 422);
                }
                if ($raw === '' || $raw === null) {
                    $fields[$key] = null;
                } elseif (strlen($raw) === 10) {
                    $fields[$key] = ['date' => $raw];
                } else {
                    $local = str_replace(' ', 'T', $raw);
                    $fields[$key] = ['at' => $local . (strlen($local) === 16 ? ':00' : '') . '+09:00'];
                }
            }
        }

        return $fields;
    }

    /** Use the same authenticated change transaction for immediate, restrictive operations. */
    private function stop(
        string $operation,
        string $kind,
        int $cert,
        int $exam,
        ?string $code,
        string $revision,
    ): void {
        $reason = $this->reason();
        $targetType = $operation === 'stop-offer' ? 'material_links' : PresentationCatalog::KINDS[$kind][2];
        $this->auth->importOperation(
            $this->token,
            'catalog-' . $operation,
            function () use ($kind, $cert, $exam, $code, $revision, $reason, $operation): array {
                $scope = $this->catalog->scope($kind, $cert, $exam, true);
                if ($operation === 'stop-offer') {
                    return $this->catalog->stopOffer(
                        $scope,
                        $code,
                        ContentChanges::id($this->request->getData('offer_id')),
                        $revision,
                        $reason,
                    );
                }

                return $this->catalog->stop($kind, $scope, $code, $revision, $reason);
            },
            password: $this->password(),
            targetType: $targetType,
        );
    }

    /** Hold the request admission permit and register the private image with the reauthenticated audit. */
    private function upload(int $cert, int $exam, string $path): Response
    {
        $this->auth->contentScreen($this->token, fn() => $this->catalog->scope('images', $cert, $exam));
        $code = PresentationInput::code($this->request->getData('code'));
        $alt = PresentationInput::text($this->request->getData('alt_text'), 255, '代替テキスト');
        $rights = PresentationInput::text($this->request->getData('rights_notes'), 4000, '画像の許諾根拠');
        $confirmed = $this->request->getData('rights_confirmed') === '1';
        $file = $this->request->getUploadedFile('image');
        if (
            !$confirmed || !$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK
            || $file->getSize() < 1 || $file->getSize() > ImportPackage::MAX_UPLOAD
            || $code === null || $alt === null || $rights === null
        ) {
            throw new AdminDenied('許諾確認・画像ファイル・代替テキストを確認してください。', 422);
        }
        $bytes = $file->getStream()->read(ImportPackage::MAX_UPLOAD + 1);
        $reason = $this->reason();
        try {
            (new MaterialImages($this->db))->store(
                $code,
                $bytes,
                $alt,
                $rights,
                $confirmed,
                function (Closure $write) use ($cert, $exam, $reason): int {
                    $result = $this->auth->importOperation(
                        $this->token,
                        'catalog-image-store',
                        function () use ($cert, $exam, $reason, $write): array {
                            $this->catalog->scope('images', $cert, $exam, true);

                            return $write() + ['reason' => $reason, 'context' => [
                                'certification_id' => $cert, 'exam_version_id' => $exam,
                            ]];
                        },
                        password: $this->password(),
                        targetType: 'material_images',
                    );

                    return (int)$result['id'];
                },
            );
        } catch (AdminDenied $denied) {
            throw $denied;
        } catch (RuntimeException $error) {
            $message = '画像を登録できませんでした。同じコード・画像・許諾情報で再試行できます。';
            throw new AdminDenied($message, 422);
        }

        return $this->redirectTo($path, ['code' => $code, 'saved' => 1]);
    }

    /** Read UUIDs generated by the existing individual editor and decision forms. */
    private function uuid(mixed $value): string
    {
        if (
            !is_string($value)
            || !preg_match('/\\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\\z/', $value)
        ) {
            throw new AdminDenied('受付IDまたは決定IDを確認してください。', 422);
        }

        return $value;
    }

    /** Verify a form revision or dry-run hash before comparing it on the writer. */
    private function hex(string $field, int $size): string
    {
        $value = $this->request->getData($field);
        if (!is_string($value) || strlen($value) !== $size || !ctype_xdigit($value)) {
            throw new AdminDenied('対象の内容を再確認してください。', 409);
        }

        return $value;
    }

    /** Require a controlled reason, without copying arbitrary form values to the log. */
    private function reason(): string
    {
        $value = $this->request->getData('reason');
        if (!is_string($value) || !isset(PresentationCatalog::REASONS[$value])) {
            throw new AdminDenied('操作理由を選択してください。', 422);
        }

        return $value;
    }

    /** Use the existing password verification and lockout rules. */
    private function password(): string
    {
        $password = $this->request->getData('current');

        return is_string($password) ? $password : '';
    }

    /** @param array<string,int|string|null> $query Safe redirect context. */
    private function redirectTo(string $path, array $query): Response
    {
        return $this->response->withStatus(303)->withLocation($path . '?' . http_build_query($query));
    }
}
