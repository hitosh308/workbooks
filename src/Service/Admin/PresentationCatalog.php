<?php
declare(strict_types=1);

namespace App\Service\Admin;

use App\Service\MaterialCanonicalUrl;
use App\Service\MaterialImages;
use App\Service\Materials;
use Cake\Database\Connection;
use Cake\Utility\Text;
use DateTimeImmutable;
use DateTimeZone;

final class PresentationCatalog
{
    public const REASONS = ContentChanges::REASONS + ['rights' => '許諾・掲載条件の変更'];
    public const KINDS = [
        'profile' => ['PROFILE', '資格紹介情報', 'certification_profiles', 'certification_id'],
        'metrics' => ['EXAM_PROFILE', '試験版別の指標', 'exam_version_profiles', 'exam_version_id'],
        'schedule' => ['OCCURRENCE', '試験日程', 'exam_occurrences', 'id'],
        'materials' => ['MATERIAL', '教材・販売先', 'materials', 'id'],
        'images' => [null, '教材画像', 'material_images', 'id'],
    ];

    /** Use the existing S046 and S047 writer connection. */
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Resolve the owning certification and exact edition. Call with the writer lock for changes.
     *
     * @return array{cert:array<string,mixed>,exam:?array<string,mixed>}
     */
    public function scope(string $kind, int $cert, int $exam, bool $lock = false): array
    {
        if (!isset(self::KINDS[$kind]) || ($kind === 'profile') !== ($exam === 0)) {
            throw new AdminDenied('管理対象を確認してください。', 404);
        }
        $c = $this->row('SELECT id,code,name,status FROM certifications WHERE id=?', [$cert], $lock);
        $e = $exam === 0 ? null : $this->row(
            'SELECT id,code,name,status,valid_from,valid_to FROM exam_versions WHERE certification_id=? AND id=?',
            [$cert, $exam],
            $lock,
        );
        if ($c === null || ($exam !== 0 && $e === null)) {
            throw new AdminDenied('対象資格と試験版の所属を確認してください。', 404);
        }

        return ['cert' => $c, 'exam' => $e];
    }

    /** @return array<string,mixed>|null Registered values for a qualification or one exact edition. */
    public function registeredProfile(string $kind, int $cert, int $exam): ?array
    {
        return $this->snapshot($kind, $this->scope($kind, $cert, $exam), null)['row'];
    }

    /** @return list<array<string,mixed>> Registered entries for an already verified scope. */
    public function records(string $kind, int $exam): array
    {
        return array_values(match ($kind) {
            'schedule' => $this->db->execute('SELECT code,title,status,kind,rolling,
                    exam_starts_at,exam_starts_precision,exam_ends_exclusive_at,exam_ends_precision,
                    apply_starts_at,apply_starts_precision,apply_deadline_exclusive_at,apply_deadline_precision
                FROM exam_occurrences WHERE exam_version_id=?
                ORDER BY exam_starts_at,code', [$exam])->fetchAll('assoc'),
            'materials' => $this->db->execute('SELECT m.code,m.title,m.status,m.material_type FROM materials m
                JOIN material_exam_versions a ON a.material_id=m.id WHERE a.exam_version_id=?
                ORDER BY a.sort_order,m.code', [$exam])->fetchAll('assoc'),
            'images' => $this->db->execute('SELECT code,alt_text AS title,status FROM material_images
                ORDER BY id DESC LIMIT 100')->fetchAll('assoc'),
            default => [],
        });
    }

    /**
     * Read the current records and drafts within the selected screen.
     *
     * @param array{cert:array<string,mixed>,exam:?array<string,mixed>} $scope Management scope.
     * @return array<string,mixed>
     */
    public function screen(string $kind, array $scope, ?string $code, int $draftId, int $copy): array
    {
        $cert = (int)$scope['cert']['id'];
        $exam = (int)($scope['exam']['id'] ?? 0);
        $state = $this->snapshot($kind, $scope, $code);
        $draft = $draftId === 0 ? null : $this->draft($kind, $scope, $draftId);
        if ($draft !== null) {
            $code = $draft['payload']['code'];
            $state = $this->snapshot($kind, $scope, $code);
        }

        $fields = $draft['payload']['fields'] ?? $this->inputFor($kind, $state);
        $selectedImage = match (true) {
            $kind === 'images' => $state['row'],
            $kind === 'materials' && !empty($fields['image_code']) => $this->image($fields['image_code']),
            default => null,
        };
        $previewImage = $selectedImage !== null && $this->imagePath($selectedImage) !== null ? $selectedImage : null;
        $source = null;
        if ($copy !== 0) {
            if ($kind !== 'metrics' || $copy === $exam || $draft !== null) {
                throw new AdminDenied('複製元と複製先の試験版を確認してください。', 422);
            }
            $source = $this->copySource($cert, $copy);
            $fields = $source['fields'];
        }
        $records = $this->records($kind, $exam);
        $drafts = $kind === 'images' ? [] : $this->db->execute(
            "SELECT i.id,i.revision,i.item_key,JSON_UNQUOTE(JSON_EXTRACT(i.draft_payload,'$.code')) AS code,
                    JSON_VALUE(i.draft_payload,'$.exam_version_id' RETURNING UNSIGNED) AS editor_exam
             FROM catalog_import_items i JOIN catalog_import_batches b ON b.id=i.batch_id
             WHERE b.certification_id=? AND i.kind=? AND i.status='DRAFT'
                 AND (JSON_VALUE(i.draft_payload,'$.exam_version_id' RETURNING UNSIGNED)=?
                    OR JSON_CONTAINS(JSON_KEYS(JSON_EXTRACT(i.draft_payload,'$.material_group.editions')),
                        JSON_QUOTE(CAST(? AS CHAR))))
             ORDER BY i.id DESC LIMIT 100",
            [$cert, self::KINDS[$kind][0], $exam, $exam],
        )->fetchAll('assoc');
        $copyOptions = $kind === 'metrics' ? $this->db->execute(
            "SELECT e.id,e.name,e.code FROM exam_versions e JOIN exam_version_profiles p ON p.exam_version_id=e.id
             WHERE e.certification_id=? AND e.id<>? AND p.status='PUBLISHED' ORDER BY e.id",
            [$cert, $exam],
        )->fetchAll('assoc') : [];

        $group = $draft['payload']['material_group'] ?? null;
        $groupEditions = [];
        foreach ($group['editions'] ?? [] as $id => $edition) {
            $groupEditions[$id] = $edition + $this->scope('materials', $cert, $id)['exam'];
        }

        return compact('code', 'fields', 'state', 'records', 'drafts', 'draft', 'source', 'copyOptions') + [
            'groupEditions' => $groupEditions, 'groupOffers' => $group['offers'] ?? [],
            'previewImage' => $previewImage,
            'revision' => self::revision($state, $draft),
            'requestId' => Text::uuid(),
            'offer' => $draft['payload']['offer_input'] ?? [],
        ];
    }

    /**
     * Build the same dry-run plan for a form or a future import. This method performs only reads.
     *
     * @param array{cert:array<string,mixed>,exam:?array<string,mixed>} $scope Management scope.
     * @param array<string,mixed> $fields Candidate fields. Omitted keys preserve current values.
     * @param array<string,mixed>|null $offer Optional additional/changed offer.
     * @param array<string,mixed>|null $materialGroup Additional edition and offer inputs.
     * @param array<int,array{cert:array<string,mixed>,exam:?array<string,mixed>}>|null $catalogScopes
     *   Completed scopes for a catalog patch, including editions planned in the same file.
     * @return array<string,mixed>
     */
    public function plan(
        string $kind,
        array $scope,
        ?string $code,
        array $fields,
        ?array $offer = null,
        int $draftId = 0,
        int $copy = 0,
        bool $confirmed = false,
        bool $lock = false,
        ?string $revision = null,
        ?string $sourceHash = null,
        ?array $materialGroup = null,
        ?array $catalogScopes = null,
    ): array {
        if ($kind === 'images' || (in_array($kind, ['schedule', 'materials'], true) && $code === null)) {
            throw new AdminDenied('登録する対象コードを入力してください。', 422);
        }
        $state = $this->snapshot($kind, $scope, $code, $lock);
        $draft = $draftId === 0 ? null : $this->draft($kind, $scope, $draftId, $lock);
        $savedGroup = $draft['payload']['material_group'] ?? null;
        $group = $this->mergeMaterialGroup($savedGroup, $materialGroup);
        if ($group !== null) {
            ksort($group['editions'], SORT_NUMERIC);
        }
        $editionScopes = [];
        foreach (array_keys($group['editions'] ?? []) as $editionId) {
            $id = (int)$editionId;
            $editionScopes[$id] = $catalogScopes[$id]
                ?? $this->scope('materials', (int)$scope['cert']['id'], $id, $lock);
        }
        $baseHash = $group === null ? $state['base_hash'] : self::digest([$state['base_hash'], $editionScopes]);
        if (
            ($revision !== null && !hash_equals(self::revision($state, $draft), $revision))
            || ($draft !== null && ($draft['payload']['code'] !== $code || $draft['base_hash'] !== $baseHash))
        ) {
            throw new AdminDenied('登録済み情報または下書きが変更されています。対象を開き直してください。', 409);
        }
        $before = $this->inputFor($kind, $state);
        $previous = $draft['payload']['fields'] ?? $before;
        $copiedFrom = $draft['payload']['copied_from'] ?? null;
        if ($copiedFrom !== null) {
            $source = $this->copySource((int)$scope['cert']['id'], (int)$copiedFrom['exam_version_id'], $lock);
            if (!hash_equals($copiedFrom['hash'], $source['hash'])) {
                throw new AdminDenied('複製元の指標が変更されました。適用先への妥当性を再確認してください。', 409);
            }
        }
        if ($copy !== 0) {
            if ($kind !== 'metrics' || $copy === (int)($scope['exam']['id'] ?? 0) || $draft !== null || !$confirmed) {
                throw new AdminDenied('複製する情報が適用先の試験版にも妥当か確認してください。', 422);
            }
            $source = $this->copySource((int)$scope['cert']['id'], $copy, $lock);
            if ($sourceHash !== null && !hash_equals($source['hash'], $sourceHash)) {
                throw new AdminDenied('複製元が変更されました。適用先への妥当性を再確認してください。', 409);
            }
            $previous = $source['fields'];
            $copiedFrom = ['exam_version_id' => $copy, 'hash' => $source['hash']];
        }
        $input = $fields + $previous;
        $data = match ($kind) {
            'profile' => PresentationInput::profile($input),
            'metrics' => PresentationInput::metrics($input),
            'schedule' => PresentationInput::occurrence($input, $scope['exam'] ?? []),
            'materials' => PresentationInput::material($input) + [
                'sort_order' => PresentationInput::integer($input['sort_order'] ?? 0, 0, 4294967295, '表示順') ?? 0,
                'learning_purpose' => PresentationInput::text($input['learning_purpose'] ?? null, 255, '学習目的') ?? '',
            ],
            default => throw new AdminDenied('対象を確認してください。', 404),
        };
        if ($kind === 'materials' && empty($state['row']['image_asset_id'])) {
            $data['clear_legacy_image'] = 0;
        }
        if ($catalogScopes !== null && $state['row'] === null) {
            $this->requireCatalogCreationFields($kind, $data, $fields);
        }
        $values = $kind === 'schedule' ? PresentationInput::occurrenceForInput($data) : $data;
        if (array_diff_key($fields, $values)) {
            throw new AdminDenied('管理項目を確認してください。', 422);
        }
        $holds = $offerChanges = $offerDetails = $eligibleOffers = $offers = $editions = $warnings = [];
        $impact = $state['impact'];
        $image = null;
        if ($kind === 'materials') {
            $offerInputs = $group['offers'] ?? [];
            if ($offer !== null) {
                $offerInputs[] = $offer;
            }
            [$holds, $offers, $image, $offerChanges, $eligibleOffers, $offerDetails] =
                $this->materialPlan($code ?? '', $data, $offerInputs, $state, $lock, $catalogScopes !== null);
            $editions = $this->editionPlan($scope, $editionScopes, $group['editions'] ?? [], $data, $state);
            if ($catalogScopes !== null) {
                $submitted = [(int)($scope['exam']['id'] ?? 0) => $fields] + ($group['editions'] ?? []);
                foreach ($editions as $id => $edition) {
                    if ($edition['before'] === null && !isset($submitted[$id]['sort_order'])) {
                        throw new AdminDenied('新規の教材と試験版の関連には表示順が必要です。', 422);
                    }
                }
            }
            $currentImpact = array_column($impact, null, 'exam_version_id');
            $impact = array_values($currentImpact + array_column($editions, 'scope', 'id'));
            if ($group !== null) {
                $group['editions'] = array_map(
                    static fn(array $row): array => $row['after'],
                    array_slice($editions, 1, null, true),
                );
                $draftOffers = $catalogScopes === null ? $offers : array_filter(
                    $offers,
                    static fn(int $i): bool => $offerDetails[$i]['changed'],
                    ARRAY_FILTER_USE_KEY,
                );
                $group['offers'] = array_values(array_map(self::offerForInput(...), $draftOffers));
                $offer = null;
            }
            if ($data['isbn'] !== '') {
                $matches = $this->db->execute(
                    "SELECT code FROM materials WHERE isbn=? AND COALESCE(edition,'')=? AND code<>?
                     ORDER BY code LIMIT 20" . ($lock && $catalogScopes !== null ? ' FOR UPDATE' : ''),
                    [$data['isbn'], $data['edition'], $code],
                )->fetchAll('assoc');
                if ($matches) {
                    $warnings[] = 'ISBN・書籍の版が一致する登録済み教材コード · ' . implode('、', array_column($matches, 'code'));
                }
            }
        } elseif ($offer !== null || $group !== null) {
            throw new AdminDenied('販売先は教材にのみ登録できます。', 422);
        }
        if ($kind === 'profile' && $data['category'] === null && $state['row'] === null) {
            $holds[] = '資格区分は未確認です。';
        }
        if (
            $kind === 'metrics' && $state['row'] === null
            && !array_filter($data, static fn($value) => $value !== null)
        ) {
            $holds[] = '指標は未確認です。';
        }

        $exam = (int)($scope['exam']['id'] ?? 0);
        $key = implode(':', [self::KINDS[$kind][0], (string)$exam]) . ($code === null ? '' : ':' . $code);
        $payload = [
            'exam_version_id' => $exam, 'code' => $code, 'fields' => $values,
            'offer_input' => $offer, 'copied_from' => $copiedFrom,
        ];
        if ($group !== null) {
            $payload['material_group'] = $group;
        }
        $changes = [];
        foreach ($values as $field => $value) {
            if ($kind === 'materials' && in_array($field, ['sort_order', 'learning_purpose'], true)) {
                continue;
            }
            $old = $before[$field] ?? null;
            $same = self::compareValue($old) === self::compareValue($value);
            if ($catalogScopes !== null && $field === 'pass_rate_pct' && $old !== null && $value !== null) {
                $same = (float)$old === (float)$value;
            }
            if (!$same) {
                $changes[$field] = [$before[$field] ?? null, $value];
            }
        }

        $requiresRepublish = ($state['row']['status'] ?? null) === 'SUSPENDED'
            || in_array('SUSPENDED', array_column(array_column($offerChanges, 'before'), 'status'), true);
        $status = $state['row']['status'] ?? null;
        $editionChanged = in_array(true, array_column($editions, 'changed'), true);
        $classification = match (true) {
            $state['row'] === null => 'NEW',
            (bool)$changes || (bool)$offerChanges || $editionChanged
                || ($catalogScopes === null && ($status !== 'PUBLISHED' || ($image['status'] ?? null) === 'DRAFT'))
                => 'UPDATE',
            default => 'UNCHANGED',
        };
        $missing = $this->missing($kind, $data);
        $offerData = $offers[0] ?? null;
        $adScreens = $eligibleOffers;
        foreach ($offers as $candidate) {
            if ($candidate['checked_at'] !== null) {
                $adScreens[] = $candidate['approved_screens'];
            }
        }
        $adScreens = array_intersect(Materials::SCREENS, array_merge([], ...array_values($adScreens)));

        $planHash = self::digest([$key, $baseHash, $payload, $offers, $eligibleOffers, $image, $holds, $warnings]);

        return compact(
            'kind',
            'key',
            'payload',
            'baseHash',
            'data',
            'holds',
            'changes',
            'offerData',
            'image',
            'draft',
            'editions',
            'offers',
            'adScreens',
            'offerChanges',
            'offerDetails',
            'impact',
            'scope',
            'classification',
            'requiresRepublish',
            'missing',
            'warnings',
        ) + [
            'planHash' => $planHash,
            'targetId' => $state['row'][self::KINDS[$kind][3]] ?? null,
        ];
    }

    /**
     * @param array<string,mixed> $data Validated completed presentation fields.
     * @param array<string,mixed> $fields Supplied keys.
     */
    private function requireCatalogCreationFields(string $kind, array $data, array $fields): void
    {
        $missing = match ($kind) {
            'profile' => $data['category'] === null,
            'metrics' => array_filter($data, static fn(mixed $value): bool => $value !== null) === [],
            'materials' => !isset($fields['canonical_url'], $fields['source_url']),
            default => false,
        };
        if ($missing) {
            throw new AdminDenied('新規登録の必須項目と対応する根拠を入力してください。', 422);
        }
    }

    /**
     * Keep saved associations and candidate links unless the editor supplies an explicit change.
     *
     * @param array<string,mixed>|null $saved Stored grouped draft.
     * @param array<string,mixed>|null $edit Initial group or scoped form changes.
     * @return array<string,mixed>|null
     */
    private function mergeMaterialGroup(?array $saved, ?array $edit): ?array
    {
        if ($saved === null || $edit === null) {
            return $saved ?? $edit;
        }
        foreach (['editions', 'offers'] as $type) {
            if (array_diff_key($edit[$type], $saved[$type])) {
                throw new AdminDenied('下書きの試験版または販売先を確認してください。', 422);
            }
            foreach ($edit[$type] as $id => $values) {
                if (!is_array($values)) {
                    throw new AdminDenied('下書きの試験版または販売先を確認してください。', 422);
                }
                if ($type === 'offers' && ($values['remove'] ?? null) === '1') {
                    unset($saved['offers'][$id]);
                    continue;
                }
                unset($values['remove']);
                $saved[$type][$id] = $values + $saved[$type][$id];
            }
        }
        $saved['offers'] = array_values($saved['offers']);

        return $saved;
    }

    /**
     * Build the per-edition diff, retaining the published association fields the candidate omits.
     *
     * @param array<string,mixed> $anchor Primary edit screen scope.
     * @param array<int,array<string,mixed>> $scopes Additional edition scopes.
     * @param array<int,array<string,mixed>> $editions Additional edition input.
     * @param array<string,mixed> $data Normalized primary fields.
     * @param array<string,mixed> $state Current snapshot.
     * @return array<int,array<string,mixed>>
     */
    private function editionPlan(array $anchor, array $scopes, array $editions, array $data, array $state): array
    {
        $primary = (int)$anchor['exam']['id'];
        $scopes = [$primary => $anchor] + $scopes;
        $keys = ['sort_order' => true, 'learning_purpose' => true];
        $editions = [$primary => array_intersect_key($data, $keys)] + $editions;
        $current = array_column($state['impact'], null, 'exam_version_id');
        $plans = [];
        foreach ($editions as $id => $values) {
            $scope = $scopes[$id];
            $original = $current[$id] ?? null;
            if (array_diff_key($values, $keys)) {
                throw new AdminDenied('対応試験版の入力項目を確認してください。', 422);
            }
            $before = $original === null ? null : [
                'sort_order' => (int)$original['sort_order'],
                'learning_purpose' => $original['learning_purpose'] === '' ? null : $original['learning_purpose'],
            ];
            $values += $before ?? [];
            $after = [
                'sort_order' => PresentationInput::integer($values['sort_order'] ?? 0, 0, 4294967295, '表示順') ?? 0,
                'learning_purpose' => PresentationInput::text($values['learning_purpose'] ?? null, 255, '学習目的'),
            ];
            $scope = [
                'exam_version_id' => $id, 'exam_code' => $scope['exam']['code'], 'exam_name' => $scope['exam']['name'],
                'exam_status' => $scope['exam']['status'], 'cert_id' => $scope['cert']['id'],
                'cert_code' => $scope['cert']['code'], 'cert_name' => $scope['cert']['name'],
                'cert_status' => $scope['cert']['status'],
            ];
            $plans[$id] = compact('id', 'scope', 'before', 'after') + ['changed' => $before !== $after];
        }

        return $plans;
    }

    /**
     * @param array<string,mixed> $data Normalized candidate fields.
     * @return list<string>
     */
    private function missing(string $kind, array $data): array
    {
        $labels = match ($kind) {
            'profile' => ['category' => '資格区分', 'category_conditions' => '適用条件'],
            'metrics' => ['difficulty_level' => '難易度', 'study_hours_min' => '勉強時間',
                'pass_rate_pct' => '合格率', 'fee_jpy' => '受験料'],
            'schedule' => ['title' => '開催回名', 'exam_starts_at' => '試験開始', 'exam_ends_exclusive_at' => '試験終了',
                'apply_starts_at' => '申込開始', 'apply_deadline_exclusive_at' => '申込期限'],
            'materials' => ['image_code' => '教材画像', 'description' => '紹介文', 'learning_purpose' => '学習目的']
                + (in_array($data['material_type'], ['UDEMY', 'YOUTUBE'], true)
                    ? ['presenter_name' => '講師名・チャンネル名', 'duration_seconds' => '動画時間']
                    : ['publisher' => '出版社', 'edition' => '書籍の版', 'isbn' => 'ISBN']),
            default => [],
        };

        return array_values(array_filter(
            $labels,
            static fn(string $field): bool => $data[$field] === null || $data[$field] === '',
            ARRAY_FILTER_USE_KEY,
        ));
    }

    /**
     * Find a saved UUID before planning a retry against values that may since have changed.
     *
     * @return array{id:int,replayed:true}|null
     */
    public function replay(int $cert, int $actor, string $uuid, string $payloadHash): ?array
    {
        $row = $this->row(
            'SELECT b.certification_id,b.created_by,LOWER(HEX(b.payload_hash)) AS payload_hash,i.id
             FROM catalog_import_batches b JOIN catalog_import_items i ON i.batch_id=b.id
             WHERE b.request_uuid=?',
            [$uuid],
            true,
        );
        if ($row === null) {
            return null;
        }
        if (
            (int)$row['certification_id'] !== $cert || (int)$row['created_by'] !== $actor
            || !hash_equals($row['payload_hash'], $payloadHash)
        ) {
            throw new AdminDenied('同じ受付IDで異なる操作はできません。', 409);
        }

        return ['id' => (int)$row['id'], 'replayed' => true];
    }

    /**
     * Write only to the catalog draft tables. The authenticated writer owns the transaction.
     *
     * @param array<string,mixed> $plan Validated current plan.
     * @return array<string,mixed>
     */
    public function save(array $plan, int $cert, int $actor, string $uuid, string $payloadHash, string $reason): array
    {
        $draft = $plan['draft'];
        if ($draft === null) {
            $format = $plan['kind'] === 'materials' ? 'certification-materials-1' : 'certification-presentation-1';
            $batch = $this->createBatch($cert, $actor, $uuid, $format, $payloadHash, $plan['planHash']);
            $id = $this->insertDraft($batch, $plan);
            $revision = 1;
        } else {
            $id = (int)$draft['id'];
            $revision = (int)$draft['revision'] + 1;
            $encoded = json_encode($plan['payload'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $this->db->execute('UPDATE catalog_import_items SET draft_payload=?,revision=?,modified=UTC_TIMESTAMP(6)
                WHERE id=?', [$encoded, $revision, $id]);
        }

        return ['id' => $id, 'reason' => $reason, 'context' => [
            'certification_id' => $cert, 'exam_version_id' => $plan['payload']['exam_version_id'],
            'request_id' => $uuid, 'revision' => $revision, 'base_hash' => $plan['baseHash'],
            'plan_hash' => $plan['planHash'], 'affected_exam_versions' => $this->impactIds($plan['impact']),
        ]];
    }

    /** Create a batch under the authenticated writer transaction, before inserting its planned items. */
    public function createBatch(
        int $cert,
        int $actor,
        string $uuid,
        string $format,
        string $payloadHash,
        string $planHash,
    ): int {
        return (int)$this->db->execute(
            'INSERT INTO catalog_import_batches (request_uuid,certification_id,format,payload_hash,plan_hash,
             created_by,created) VALUES (?,?,?,UNHEX(?),UNHEX(?),?,UTC_TIMESTAMP(6))',
            [$uuid, $cert, $format, $payloadHash, $planHash, $actor],
        )->lastInsertId();
    }

    /**
     * Save a planned item in the same transaction as its batch.
     *
     * @param array<string,mixed> $plan Validated current plan from this service.
     */
    public function insertDraft(int $batch, array $plan): int
    {
        $encoded = json_encode($plan['payload'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return (int)$this->db->execute(
            "INSERT INTO catalog_import_items (batch_id,item_key,kind,draft_payload,base_hash,status,modified)
             VALUES (?,?,?,?,UNHEX(?),'DRAFT',UTC_TIMESTAMP(6))",
            [$batch, $plan['key'], self::KINDS[$plan['kind']][0], $encoded, $plan['baseHash']],
        )->lastInsertId();
    }

    /**
     * Stop an already registered item. Never apply submitted candidate fields during a stop.
     *
     * @param array{cert:array<string,mixed>,exam:?array<string,mixed>} $scope Management scope.
     * @return array<string,mixed>
     */
    public function stop(string $kind, array $scope, ?string $code, string $revision, string $reason): array
    {
        $state = $this->snapshot($kind, $scope, $code, true);
        $row = $state['row'];
        if (!hash_equals(self::revision($state, null), $revision) || !$row || $row['status'] === 'SUSPENDED') {
            throw new AdminDenied('停止する情報の現状を確認してください。', 409);
        }
        if ($kind === 'materials' && $state['edition'] === null) {
            throw new AdminDenied('この試験版に対応する教材を確認してください。', 404);
        }
        [, , $table, $key] = self::KINDS[$kind];
        $id = (int)$row[$key];
        $this->db->execute("UPDATE $table SET status='SUSPENDED',modified=UTC_TIMESTAMP(6) WHERE $key=?", [$id]);

        return ['id' => $id, 'reason' => $reason, 'context' => [
            'certification_id' => (int)$scope['cert']['id'], 'exam_version_id' => (int)($scope['exam']['id'] ?? 0),
            'base_hash' => $state['base_hash'], 'affected_exam_versions' => $this->impactIds($state['impact']),
        ]];
    }

    /**
     * Stop a saved offer without changing its original URL or HTML.
     *
     * @param array{cert:array<string,mixed>,exam:?array<string,mixed>} $scope Management scope.
     * @return array<string,mixed>
     */
    public function stopOffer(array $scope, ?string $code, int $id, string $revision, string $reason): array
    {
        $state = $this->snapshot('materials', $scope, $code, true);
        $offer = array_column($state['links'], null, 'id')[$id] ?? null;
        if (
            !hash_equals(self::revision($state, null), $revision)
            || $state['edition'] === null || $offer === null || $offer['status'] === 'SUSPENDED'
        ) {
            throw new AdminDenied('停止する販売先の所属と現状を確認してください。', 409);
        }
        $this->db->execute("UPDATE material_links SET status='SUSPENDED',modified=UTC_TIMESTAMP(6) WHERE id=?", [$id]);

        return ['id' => $id, 'reason' => $reason, 'context' => [
            'certification_id' => (int)$scope['cert']['id'], 'exam_version_id' => (int)($scope['exam']['id'] ?? 0),
            'base_hash' => $state['base_hash'], 'affected_exam_versions' => $this->impactIds($state['impact']),
        ]];
    }

    /**
     * Fetch metadata for an authenticated image preview.
     *
     * @return array<string,mixed>|null
     */
    public function image(string $code, bool $lock = false): ?array
    {
        return $this->row('SELECT id,code,status,alt_text,rights_notes,modified,storage_path,
            LOWER(HEX(content_hash)) AS digest,mime_type,file_size FROM material_images WHERE code=?', [$code], $lock);
    }

    /**
     * Include the full material, every offer and shared association in the conflict snapshot.
     *
     * @param array{cert:array<string,mixed>,exam:?array<string,mixed>} $scope Management scope.
     * @return array<string,mixed>
     */
    private function snapshot(string $kind, array $scope, ?string $code, bool $lock = false): array
    {
        $cert = $scope['cert']['id'];
        $exam = $scope['exam']['id'] ?? 0;
        $row = match ($kind) {
            'profile' => $this->row('SELECT * FROM certification_profiles WHERE certification_id=?', [$cert], $lock),
            'metrics' => $this->row('SELECT * FROM exam_version_profiles WHERE exam_version_id=?', [$exam], $lock),
            'schedule' => $code === null ? null : $this->row(
                'SELECT * FROM exam_occurrences WHERE exam_version_id=? AND code=?',
                [$exam, $code],
                $lock,
            ),
            'materials' => $code === null ? null : $this->row(
                'SELECT m.*,i.code AS image_code,i.status AS image_status,i.modified AS image_modified
                 FROM materials m LEFT JOIN material_images i ON i.id=m.material_image_id WHERE m.code=?',
                [$code],
                $lock,
            ),
            'images' => $code === null ? null : $this->image($code, $lock),
            default => throw new AdminDenied('対象を確認してください。', 404),
        };
        if ($row !== null && isset($row['code']) && $row['code'] !== $code) {
            throw new AdminDenied('登録済みのコード表記を確認してください。', 409);
        }
        $impact = $links = [];
        $edition = null;
        if ($row !== null && in_array($kind, ['materials', 'images'], true)) {
            $where = $kind === 'materials' ? 'm.id' : 'm.material_image_id';
            $suffix = $lock ? ' FOR UPDATE' : '';
            $impact = $this->db->execute(
                "SELECT m.id AS material_id,m.code AS material_code,a.exam_version_id,a.sort_order,a.learning_purpose,
                    e.code AS exam_code,e.name AS exam_name,e.status AS exam_status,
                    c.id AS cert_id,c.code AS cert_code,c.name AS cert_name,c.status AS cert_status
                 FROM materials m JOIN material_exam_versions a ON a.material_id=m.id
                 JOIN exam_versions e ON e.id=a.exam_version_id JOIN certifications c ON c.id=e.certification_id
                 WHERE $where=? ORDER BY a.exam_version_id,m.id" . $suffix,
                [$row['id']],
            )->fetchAll('assoc');
            if ($kind === 'materials') {
                $links = $this->db->execute(
                    'SELECT * FROM material_links WHERE material_id=? ORDER BY id' . $suffix,
                    [$row['id']],
                )->fetchAll('assoc');
                $edition = array_column($impact, null, 'exam_version_id')[$exam] ?? null;
            }
        }

        return compact('row', 'impact', 'edition', 'links') + [
            'base_hash' => self::digest([$scope, $kind, $row, $impact, $links]),
        ];
    }

    /**
     * Load a scoped draft through its owning batch and edition.
     *
     * @param array{cert:array<string,mixed>,exam:?array<string,mixed>} $scope Management scope.
     * @return array<string,mixed>
     */
    private function draft(string $kind, array $scope, int $id, bool $lock = false): array
    {
        $row = $this->row(
            'SELECT i.id,i.revision,i.status,i.draft_payload,LOWER(HEX(i.base_hash)) AS base_hash
             FROM catalog_import_items i JOIN catalog_import_batches b ON b.id=i.batch_id
             WHERE i.id=? AND b.certification_id=? AND i.kind=?',
            [$id, $scope['cert']['id'], self::KINDS[$kind][0]],
            $lock,
        );
        $payload = $row === null ? null : json_decode($row['draft_payload'], true, 32, JSON_THROW_ON_ERROR);
        if (
            !is_array($payload) || ($payload['exam_version_id'] ?? null) !== (int)($scope['exam']['id'] ?? 0)
            || !is_array($payload['fields'] ?? null) || !array_key_exists('code', $payload)
            || $row['status'] !== 'DRAFT'
        ) {
            throw new AdminDenied('この画面で編集できる下書きを確認してください。', 404);
        }

        return $row + ['payload' => $payload];
    }

    /**
     * Load indicator values only from another published introduction in the same certification.
     *
     * @return array<string,mixed>
     */
    private function copySource(int $cert, int $exam, bool $lock = false): array
    {
        $row = $this->row("SELECT p.*,e.name,e.code FROM exam_version_profiles p
            JOIN exam_versions e ON e.id=p.exam_version_id
            WHERE e.certification_id=? AND e.id=? AND p.status='PUBLISHED'", [$cert, $exam], $lock);
        if ($row === null) {
            throw new AdminDenied('複製元の登録済み指標を確認してください。', 404);
        }

        $fields = PresentationInput::metrics($row);

        return ['id' => $exam, 'name' => $row['name'], 'code' => $row['code'], 'fields' => $fields,
            'hash' => self::digest($fields)];
    }

    /**
     * Check external identifiers, the authorized image and the candidate offer without publishing.
     *
     * @param array<string,mixed> $data Normalized material.
     * @param list<array<string,mixed>> $offerInputs Candidate offer forms.
     * @param array<string,mixed> $state Current material and associations.
     * @return array{list<string>,list<array<string,mixed>>,?array<string,mixed>,list<array<string,mixed>>,
     *     array<int,list<string>>,list<array<string,mixed>>}
     */
    private function materialPlan(
        string $code,
        array $data,
        array $offerInputs,
        array $state,
        bool $lock,
        bool $catalogPatch,
    ): array {
        $holds = [];
        $canonical = $data['canonical_url'];
        if ($canonical === null || $data['source_url'] === null || $data['checked_on'] === null) {
            $holds[] = '公開には正規URL・情報出典・確認日が必要です。';
        }
        $video = in_array($data['material_type'], ['UDEMY', 'YOUTUBE'], true);
        if ($video && $data['provider_item_key'] === null) {
            $holds[] = '公開には配信元IDが必要です。';
        }
        if ($data['provider_item_key'] !== null) {
            $used = $this->row(
                'SELECT code FROM materials WHERE material_type=? AND provider_item_key=?',
                [$data['material_type'], $data['provider_item_key']],
                $lock,
            );
            if ($used !== null && $used['code'] !== $code) {
                throw new AdminDenied('同じ講座または動画が別の教材コードで登録されています。', 409);
            }
        }
        $image = null;
        if ($data['image_code'] !== null) {
            $image = $this->image($data['image_code'], $lock);
            if (!$image || $image['status'] === 'SUSPENDED' || $this->imagePath($image) === null) {
                throw new AdminDenied('使用できる許諾確認済みの教材画像を確認してください。', 422);
            }
        }
        if ($data['material_type'] === 'YOUTUBE') {
            if ($offerInputs || $state['links']) {
                throw new AdminDenied('YouTubeの無料動画には広告・案件リンクを設定できません。', 422);
            }

            return [$holds, [], $image, [], [], []];
        }
        if ($canonical !== null && MaterialCanonicalUrl::registeredOffers($this->db, [$canonical])) {
            throw new AdminDenied('正規URLには登録済みのアフィリエイトURLを使用できません。', 422);
        }
        if (count($offerInputs) > 20) {
            throw new AdminDenied('一つの教材に指定できる販売先は20件までです。', 422);
        }

        $current = array_column($state['links'], null, 'id');
        $byUrl = [];
        foreach ($current as $id => $link) {
            $byUrl[$link['affiliate_url']][] = $id;
        }
        $offers = $selectedIds = $selectedUrls = $changes = $eligibleOffers = $details = [];
        foreach ($offerInputs as $input) {
            if (!isset($input['id']) && isset($input['previous_url'])) {
                $ids = is_string($input['previous_url']) ? ($byUrl[$input['previous_url']] ?? []) : [];
                if (count($ids) !== 1) {
                    throw new AdminDenied('差し替え前のURLと販売先を一意に確認してください。', 409);
                }
                $input['id'] = $ids[0];
                if ($catalogPatch && !isset($input['affiliate_url']) && !isset($input['affiliate_html'])) {
                    $saved = $current[$input['id']];
                    if ($saved['provider'] !== $input['provider']) {
                        throw new AdminDenied('販売先の変更には候補URLまたは公式HTMLが必要です。', 422);
                    }
                    $input += $saved['affiliate_html'] === null ? ['affiliate_url' => $saved['affiliate_url']]
                        : ['affiliate_html' => $saved['affiliate_html']];
                }
            }
            $candidate = PresentationInput::offer($input);
            $url = $candidate['affiliate_url'];
            if ($canonical !== null && MaterialCanonicalUrl::matchesOffer($canonical, $url)) {
                throw new AdminDenied('正規URLとアフィリエイトURLを区別してください。', 422);
            }
            $id = $candidate['id'];
            $matching = $byUrl[$url] ?? [];
            if ($id === 0 && count($matching) === 1 && $current[$matching[0]]['provider'] === $candidate['provider']) {
                $id = $candidate['id'] = $matching[0];
                $candidate['previous_url'] = $url;
            }
            $previous = $current[$id] ?? null;
            if ($id !== 0 && ($previous === null || $previous['affiliate_url'] !== $candidate['previous_url'])) {
                throw new AdminDenied('差し替え前のアフィリエイトURLと販売先を確認してください。', 409);
            }
            if (isset($selectedUrls[$url]) || isset($selectedIds[$id]) || array_diff($matching, [$id])) {
                throw new AdminDenied('同じ販売先またはアフィリエイトURLを重複して登録できません。', 422);
            }
            $selectedUrls[$url] = true;
            if ($id !== 0) {
                $selectedIds[$id] = true;
            }
            $before = $previous === null ? null : [
                'provider' => $previous['provider'], 'affiliate_url' => $previous['affiliate_url'],
                'affiliate_html' => $previous['affiliate_html'], 'sort_order' => (int)$previous['sort_order'],
                'checked_at' => self::offerDate($previous['checked_at']), 'status' => $previous['status'],
            ];
            if ($before !== null) {
                foreach (['checked_at', 'sort_order'] as $field) {
                    if (!array_key_exists($field, $input)) {
                        $candidate[$field] = $before[$field];
                    }
                }
            }
            $candidate['approved_screens'] = Materials::approvedScreens(
                $candidate['provider'],
                $url,
                $code,
                $candidate['affiliate_html'],
            );
            $after = [
                'provider' => $candidate['provider'], 'affiliate_url' => $url,
                'affiliate_html' => $candidate['affiliate_html'], 'sort_order' => $candidate['sort_order'],
                'checked_at' => $candidate['checked_at'], 'status' => 'PUBLISHED',
            ];
            $comparison = $catalogPatch ? array_diff_key($after, ['status' => true]) : $after;
            $changed = $before === null || array_intersect_key($before, $comparison) !== $comparison;
            $details[] = ['before' => $before, 'after' => $after, 'changed' => $changed];
            if (!$catalogPatch || $changed) {
                if (!$candidate['approved_screens'] || $candidate['checked_at'] === null) {
                    $holds[] = '販売先 ' . $candidate['provider'] . ' の案件掲載承認またはリンク確認日が未確認です。';
                }
            }
            if ($changed) {
                $unchangedCheck = $previous !== null && $before['checked_at'] === $after['checked_at'];
                $changes[] = compact('before', 'after') + [
                    'id' => $id, 'existing_checked_at' => $unchangedCheck ? $previous['checked_at'] : null,
                ];
            }
            $offers[] = $candidate;
        }
        foreach (array_diff_key($current, $selectedIds) as $id => $link) {
            if ($link['status'] === 'PUBLISHED' && $link['checked_at'] !== null) {
                $eligibleOffers[$id] = Materials::approvedScreens(
                    $link['provider'],
                    $link['affiliate_url'],
                    $code,
                    $link['affiliate_html'],
                );
            }
        }

        return [array_values(array_unique($holds)), $offers, $image, $changes, $eligibleOffers, $details];
    }

    /**
     * @param array<string,mixed> $offer Validated seller.
     * @return array<string,mixed>
     */
    private static function offerForInput(array $offer): array
    {
        unset($offer['approved_screens']);
        if ($offer['affiliate_html'] !== null) {
            $offer['affiliate_url'] = null;
        }

        return $offer;
    }

    /** Display the local date of a stored UTC confirmation timestamp. */
    public static function offerDate(?string $value): ?string
    {
        return $value === null ? null : (new DateTimeImmutable($value, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d');
    }

    /**
     * Resolve and verify an image before an authenticated preview.
     *
     * @param array<string,mixed> $image Saved material image metadata.
     */
    public function imagePath(array $image): ?string
    {
        if (
            $image['status'] === 'SUSPENDED'
            || trim($image['rights_notes']) === '' || trim($image['alt_text']) === ''
        ) {
            return null;
        }

        return MaterialImages::verifiedPath(
            MaterialImages::root(),
            $image['code'],
            $image['storage_path'],
            $image['mime_type'],
            hex2bin($image['digest']) ?: '',
            (int)$image['file_size'],
        );
    }

    /**
     * Translate stored values into the editor contract while keeping immutable keys out of the form.
     *
     * @param array<string,mixed> $state Current row and association.
     * @return array<string,mixed>
     */
    private function inputFor(string $kind, array $state): array
    {
        $row = $state['row'] ?? [];

        return match ($kind) {
            'profile' => PresentationInput::profile($row),
            'metrics' => PresentationInput::metrics($row),
            'schedule' => PresentationInput::occurrenceForInput($row),
            'materials' => array_intersect_key($row, array_flip([
                'material_type', 'title', 'canonical_url', 'source_url', 'checked_on', 'description', 'publisher',
                'edition', 'isbn', 'presenter_name', 'duration_seconds', 'provider_item_key', 'image_code',
            ])) + [
                    'sort_order' => $state['edition']['sort_order'] ?? 0,
                    'learning_purpose' => $state['edition']['learning_purpose'] ?? '',
                    'clear_legacy_image' => 0,
                ],
            default => [],
        };
    }

    /**
     * A form revision binds the stored snapshot to the observed draft revision.
     *
     * @param array<string,mixed> $state Current published snapshot.
     * @param array<string,mixed>|null $draft Edit target.
     */
    private static function revision(array $state, ?array $draft): string
    {
        return self::digest([$state['base_hash'], $draft['id'] ?? null, $draft['revision'] ?? null]);
    }

    /** Hash normalized JSON using the same contract for previews and writes. */
    public static function digest(mixed $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Normalize numeric form fields for comparison with driver-returned decimal strings. */
    private static function compareValue(mixed $value): mixed
    {
        return is_int($value) ? (string)$value : ($value === '' ? null : $value);
    }

    /** @param array<int,array<string,mixed>> $impact Related editions. */
    private function impactIds(array $impact): string
    {
        return implode(',', array_unique(array_column($impact, 'exam_version_id')));
    }

    /**
     * Read a single row with an optional writer lock.
     *
     * @param array<int,mixed> $params SQL parameters.
     * @return array<string,mixed>|null
     */
    private function row(string $sql, array $params, bool $lock): ?array
    {
        return $this->db->execute($sql . ($lock ? ' FOR UPDATE' : ''), $params)->fetch('assoc') ?: null;
    }
}
