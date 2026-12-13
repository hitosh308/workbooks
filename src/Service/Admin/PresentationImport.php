<?php
declare(strict_types=1);

namespace App\Service\Admin;

use App\Service\Content\AutContentArchive;
use Cake\Database\Connection;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

final class PresentationImport
{
    public const MAX_BYTES = 1048576;
    public const PRESENTATION = 'certification-presentation-1';
    public const MATERIALS = 'certification-materials-1';

    /** Use the same connection as the shared catalog planner and writer. */
    public function __construct(private readonly Connection $db, private readonly PresentationCatalog $catalog)
    {
    }

    /**
     * Decode a bounded document using the existing duplicate-key scanner, then enforce the external schema.
     *
     * @return array<string,mixed>
     */
    public static function parse(string $json): array
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new AdminDenied('JSONは1 MiBまでです。', 413);
        }
        try {
            $document = AutContentArchive::decode($json);
        } catch (AdminDenied $error) {
            throw new AdminDenied(str_replace('完成ZIP', '一括登録', $error->getMessage()), $error->getCode());
        }
        $format = $document->format ?? null;
        if (!in_array($format, [self::PRESENTATION, self::MATERIALS], true)) {
            throw new AdminDenied('一括登録の書式識別子を確認してください。', 422);
        }
        $schema = json_decode((string)file_get_contents(ROOT . '/resources/catalog/' . $format . '.schema.json'));
        $error = (new Validator())->setMaxErrors(12)->validate($document, $schema)->error();
        if ($error !== null) {
            $paths = array_keys((new ErrorFormatter())->format($error));
            throw new AdminDenied('JSON Schemaに一致しません（' . mb_substr(implode('、', $paths), 0, 300) . '）。', 422);
        }
        $input = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        $count = (int)isset($input['profile']) + count($input['exam_profiles'] ?? [])
            + count($input['occurrences'] ?? []) + count($input['materials'] ?? []);
        if ($count > 100) {
            throw new AdminDenied('一括登録の明細は合計100件までです。', 413);
        }
        $input['request_id'] = strtolower($input['request_id']);

        return $input;
    }

    /** Browser form submissions may normalize physical newlines in the same JSON source. */
    public static function payloadHash(string $json): string
    {
        return hash('sha256', str_replace(["\r\n", "\r"], "\n", $json));
    }

    /**
     * Resolve a certification and plan each record against the catalog, without making changes.
     *
     * @param array<string,mixed> $input Validated document.
     * @return array<string,mixed>
     */
    public function plan(array $input, string $payloadHash, bool $lock = false): array
    {
        $certId = $this->certificationId($input['certification_code']);
        $root = $this->catalog->scope('profile', $certId, 0, $lock);
        $versions = $this->db->execute(
            'SELECT id,code FROM exam_versions WHERE certification_id=? ORDER BY id' . ($lock ? ' FOR UPDATE' : ''),
            [$certId],
        )->fetchAll('assoc');
        $versionIds = array_column($versions, 'id', 'code');
        $rows = [];
        if (isset($input['profile'])) {
            $rows[] = ['profile', 'profile', $input['profile']];
        }
        $sections = ['exam_profiles' => 'metrics', 'occurrences' => 'schedule', 'materials' => 'materials'];
        foreach ($sections as $section => $kind) {
            foreach ($input[$section] ?? [] as $i => $fields) {
                $rows[] = [$kind, $section . '[' . $i . ']', $fields];
            }
        }
        $plans = $errors = $keys = $providerItems = [];
        foreach ($rows as [$kind, $path, $fields]) {
            try {
                $code = $fields['code'] ?? null;
                $versionCode = $fields['exam_version_code'] ?? $fields['editions'][0]['exam_version_code'] ?? null;
                $exam = $versionCode === null ? 0 : $this->editionId($versionIds, $versionCode);
                unset($fields['exam_version_code'], $fields['code']);
                $group = null;
                if ($kind === 'materials') {
                    $editions = [];
                    foreach ($fields['editions'] as $edition) {
                        $id = $this->editionId($versionIds, $edition['exam_version_code']);
                        if (isset($editions[$id])) {
                            throw new AdminDenied('同じ教材内に試験版コードが重複しています。', 422);
                        }
                        unset($edition['exam_version_code']);
                        $editions[$id] = $edition;
                    }
                    $fields['material_type'] = $fields['type'];
                    if (array_key_exists('image_code', $fields) && $fields['image_code'] === null) {
                        $fields['clear_legacy_image'] = 1;
                    }
                    $group = [
                        'editions' => array_diff_key($editions, [$exam => true]), 'offers' => $fields['offers'] ?? [],
                    ];
                    $fields += $editions[$exam];
                    unset($fields['type'], $fields['editions'], $fields['offers']);
                }
                $scope = $kind === 'profile' ? $root : $this->catalog->scope($kind, $certId, $exam, $lock);
                $plan = $this->catalog->plan($kind, $scope, $code, $fields, lock: $lock, materialGroup: $group);
                $key = $kind === 'materials' ? 'materials:' . $code : $plan['key'];
                if (isset($keys[$key])) {
                    throw new AdminDenied('同じ登録対象が入力内に重複しています。', 422);
                }
                if (isset($plan['data']['provider_item_key'])) {
                    $providerKey = $plan['data']['material_type'] . ':' . $plan['data']['provider_item_key'];
                    if (isset($providerItems[$providerKey])) {
                        throw new AdminDenied('同じ講座または動画が複数の教材コードで指定されています。', 422);
                    }
                    $providerItems[$providerKey] = true;
                }
                $keys[$key] = true;
                $plans[] = $plan;
            } catch (AdminDenied $error) {
                if ($lock) {
                    throw new AdminDenied($path . ' · ' . $error->getMessage(), $error->getCode());
                }
                $errors[] = $path . ' · ' . $error->getMessage();
            }
        }
        $planHash = PresentationCatalog::digest([$payloadHash, array_column($plans, 'planHash')]);

        return ['cert' => $root['cert'], 'format' => $input['format'], 'requestId' => $input['request_id']]
            + compact('plans', 'errors', 'planHash');
    }

    /**
     * Return the same batch on a replay before planning against the newer catalog state.
     *
     * @param array<string,mixed> $input Validated document.
     * @return array<string,mixed>
     */
    public function save(array $input, int $actor, string $payloadHash, string $planHash, string $reason): array
    {
        $uuid = $input['request_id'];
        $existing = $this->db->execute(
            'SELECT id,created_by,LOWER(HEX(payload_hash)) AS payload_hash
             FROM catalog_import_batches WHERE request_uuid=? FOR UPDATE',
            [$uuid],
        )->fetch('assoc');
        if ($existing !== false) {
            if ((int)$existing['created_by'] !== $actor || !hash_equals($existing['payload_hash'], $payloadHash)) {
                throw new AdminDenied('同じ受付IDで異なる入力は登録できません。', 409);
            }

            return ['id' => (int)$existing['id'], 'replayed' => true];
        }
        $preview = $this->plan($input, $payloadHash, true);
        $cert = (int)$preview['cert']['id'];
        if (!hash_equals($preview['planHash'], $planHash)) {
            throw new AdminDenied('登録内容または公開状態が変更されました。Dry Runからやり直してください。', 409);
        }
        $batch = $this->catalog->createBatch($cert, $actor, $uuid, $input['format'], $payloadHash, $planHash);
        $versions = [];
        foreach ($preview['plans'] as $plan) {
            $this->catalog->insertDraft($batch, $plan);
            $versions = [...$versions, ...array_column($plan['impact'], 'exam_version_id')];
            $versions[] = $plan['payload']['exam_version_id'];
        }

        return ['id' => $batch, 'reason' => $reason, 'context' => [
            'certification_id' => $cert, 'request_id' => $uuid, 'payload_hash' => $payloadHash,
            'plan_hash' => $planHash, 'item_count' => count($preview['plans']),
            'affected_exam_versions' => implode(',', array_unique(array_filter($versions))),
        ]];
    }

    /** Resolve the exact certification code without modifying the master. */
    private function certificationId(string $code): int
    {
        $id = $this->db->execute('SELECT id FROM certifications WHERE code=?', [$code])->fetchColumn(0);
        if ($id === false) {
            throw new AdminDenied('対象資格コードが見つかりません。', 422);
        }

        return (int)$id;
    }

    /** @param array<string,mixed> $versionIds All editions of the selected certification. */
    private function editionId(array $versionIds, string $code): int
    {
        if (!isset($versionIds[$code])) {
            throw new AdminDenied('試験版コードが対象資格に所属していません。', 422);
        }

        return (int)$versionIds[$code];
    }
}
