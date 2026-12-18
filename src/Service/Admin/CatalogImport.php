<?php
declare(strict_types=1);

namespace App\Service\Admin;

use Cake\Database\Connection;
use Cake\Utility\Security;
use PDOException;
use stdClass;

final class CatalogImport
{
    public const REQUEST_ID_CONFLICT = 'catalog_request_id_conflict';

    private const CONFLICT = '対象の状態が変更されています。Dry Runからやり直してください。';

    private readonly AdminAuth $auth;
    private readonly PresentationCatalog $catalog;

    /** Use a single writer transaction for authorization, planning and persistence. */
    public function __construct(private readonly Connection $db)
    {
        $this->auth = new AdminAuth($db);
        $this->catalog = new PresentationCatalog($db);
    }

    /**
     * For an active ADMIN or OWNER session. Return input or business diagnostics without writing to the DB.
     *
     * @return array<string,mixed>
     */
    public function dryRun(string $token, string $json): array
    {
        return $this->auth->catalogPreview($token, function () use ($json): array {
            $plan = new CatalogImportPlan($this->db, false);
            try {
                [$input, $hash] = $this->parse($json);
            } catch (CatalogImportInputError $error) {
                foreach ($error->issues as $issue) {
                    $plan->error(
                        $issue['path'],
                        'input',
                        '',
                        $issue['reason'],
                        $issue['rule'],
                        $issue['byte_offset'] ?? null,
                    );
                }

                return $plan->result() + ['status' => $error->getCode(), 'confirmation' => null];
            }

            $this->plan($plan, $input);
            $result = $plan->result();
            $valid = $result['counts']['errors'] === 0;

            return $result + [
                'status' => $valid ? 200 : 422,
                'request_id' => $input['request_id'],
                'certification_code' => $input['certification_code'],
                'confirmation' => $valid ? $this->sign($input['format'], $plan->digest($hash)) : null,
            ];
        });
    }

    /**
     * Confirm a reviewed plan under the existing OWNER-only, reauthenticated writer transaction.
     *
     * @return array<string,mixed>
     */
    public function confirm(
        string $token,
        string $json,
        string $confirmation,
        string $password,
        string $reason,
    ): array {
        try {
            $receipt = $this->auth->importOperation(
                $token,
                'catalog-batch-save',
                function (int $actor) use ($json, $confirmation, $reason): array {
                    if (!isset(PresentationCatalog::REASONS[$reason])) {
                        throw new AdminDenied('操作理由を指定してください。', 422);
                    }
                    try {
                        [$input, $hash] = $this->parse($json);
                    } catch (CatalogImportInputError $error) {
                        throw new AdminDenied($error->getMessage(), $error->getCode());
                    }

                    return $this->save($input, $hash, $confirmation, $actor, $reason);
                },
                password: $password,
                targetType: 'catalog_import_batches',
                ownerOnly: true,
            );
            unset($receipt['reason'], $receipt['context']);

            return $receipt;
        } catch (PDOException $error) {
            $cause = $error->getPrevious();
            $code = $error->errorInfo[1] ?? ($cause instanceof PDOException ? ($cause->errorInfo[1] ?? null) : null);
            if (in_array($code, [1062, 1205, 1213], true)) {
                throw new AdminDenied(self::CONFLICT, 409);
            }

            throw $error;
        }
    }

    /**
     * The directory lock serializes catalog receipts, including an as-yet unused UUID.
     *
     * @param array<string,mixed> $input Validated document.
     * @return array<string,mixed>
     */
    private function save(array $input, string $hash, string $confirmation, int $actor, string $reason): array
    {
        $uuid = $input['request_id'];
        $format = $input['format'];
        if ($format === CatalogImportInput::AUT_FORMAT && !empty($input['aut_production'])) {
            (new AutProduction($this->db))->system(lock: true);
        }
        $existing = $this->db->execute(
            'SELECT id,format,created_by,certification_id,LOWER(HEX(payload_hash)) AS payload_hash
             FROM catalog_import_batches WHERE request_uuid=? FOR UPDATE',
            [$uuid],
        )->fetch('assoc');
        if ($existing !== false) {
            if (
                $existing['format'] !== $format || (int)$existing['created_by'] !== $actor
                || !hash_equals($existing['payload_hash'], $hash)
            ) {
                throw new AdminDenied(
                    '同じ受付IDで異なる入力または操作者は登録できません。',
                    409,
                    validationCondition: self::REQUEST_ID_CONFLICT,
                );
            }
            $id = (int)$existing['id'];
            $drafts = $this->db->execute(
                'SELECT id FROM catalog_import_items WHERE batch_id=? ORDER BY id FOR UPDATE',
                [$id],
            )->fetchAll('assoc');

            $draftIds = array_map('intval', array_column($drafts, 'id'));

            $receipt = self::receipt($id, (int)$existing['certification_id'], $uuid, $draftIds);
            if ($format === CatalogImportInput::AUT_FORMAT) {
                $record = $this->db->execute(
                    "SELECT details FROM admin_audit_logs WHERE target_type='catalog_import_batches' AND target_id=?
                     AND admin_id=? AND action='catalog-batch-save' AND result='OK' ORDER BY id LIMIT 1",
                    [$id, $actor],
                )->fetchColumn(0);
                if ($record === false) {
                    throw new AdminDenied('登録済みの受付結果を確認できません。', 409);
                }
                $receipt['aut_production'] = json_decode($record, true, 64, JSON_THROW_ON_ERROR)['aut_production'];
            }

            return $receipt + ['replayed' => true];
        }
        $plan = new CatalogImportPlan($this->db, true);
        [$master, $presentation, $production] = $this->plan($plan, $input);
        $digest = $plan->digest($hash);
        $counts = $plan->result()['counts'];
        if ($counts['errors'] || !hash_equals($this->sign($format, $digest), $confirmation)) {
            throw new AdminDenied(self::CONFLICT, 409);
        }

        $cert = (int)$master->certification()['id'];
        $ids = $master->apply($this->db);
        $cert = $ids[$cert] ?? $cert;
        $id = $this->catalog->createBatch($cert, $actor, $uuid, $format, $hash, $digest);
        $draftIds = $presentation->apply($id, $cert, $ids);
        $aut = $format === CatalogImportInput::AUT_FORMAT
            ? ['aut_production' => $production->apply($this->db, $ids, $actor)] : [];

        $context = [
            'certification_id' => $cert, 'request_id' => $uuid, 'payload_hash' => $hash, 'plan_hash' => $digest,
            'new_count' => $counts['new'], 'update_count' => $counts['update'], 'draft_count' => count($draftIds),
        ] + $aut;

        return self::receipt($id, $cert, $uuid, $draftIds) + $aut
            + ['replayed' => false, 'reason' => $reason, 'context' => $context];
    }

    /**
     * @param list<int> $drafts Stable IDs of the saved drafts, including any subsequently decided drafts.
     * @return array<string,mixed>
     */
    private static function receipt(int $id, int $cert, string $uuid, array $drafts): array
    {
        return ['id' => $id, 'certification_id' => $cert, 'request_id' => $uuid, 'draft_ids' => $drafts];
    }

    /**
     * @param array<string,mixed> $input Validated document.
     * @return array{\App\Service\Admin\CatalogImportMaster,\App\Service\Admin\CatalogImportPresentation,
     *     \App\Service\Admin\CatalogImportProduction}
     */
    private function plan(CatalogImportPlan $plan, array $input): array
    {
        $master = new CatalogImportMaster($plan, $input);
        $master->build();
        $presentation = new CatalogImportPresentation($this->catalog, $plan, $master);
        $presentation->build($input);
        $production = new CatalogImportProduction($plan, $master);
        $production->build($input);

        return [$master, $presentation, $production];
    }

    /** @return array{array<string,mixed>,string} */
    private function parse(string $json): array
    {
        $document = CatalogImportInput::parse($json);
        $document->request_id = strtolower($document->request_id);
        $encoded = json_encode(self::canonical($document), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return [json_decode($encoded, true, 64, JSON_THROW_ON_ERROR), hash('sha256', $encoded)];
    }

    /** Preserve ordered arrays and normalize object key order for equivalent retransmissions. */
    private static function canonical(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $fields = get_object_vars($value);
            ksort($fields, SORT_STRING);

            return (object)array_map(self::canonical(...), $fields);
        }

        return is_array($value) ? array_map(self::canonical(...), $value) : $value;
    }

    /** Issue an opaque confirmation that can only be minted by the server. */
    private function sign(string $format, string $digest): string
    {
        return hash_hmac('sha256', $format . ':' . $digest, Security::getSalt());
    }
}
