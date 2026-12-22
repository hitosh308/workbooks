<?php
declare(strict_types=1);

namespace App\Service\Admin;

use App\Service\Question\QuestionMarkdown;
use App\Service\SearchText;
use Cake\Database\Connection;

final class CatalogImportMaster
{
    private const FIELDS = [
        'certifications' => ['name', 'description', 'organization', 'official_url'],
        'exam_versions' => ['name', 'valid_from', 'valid_to', 'test_enabled', 'default_test_count'],
        'exam_domains' => ['name', 'sort_order'],
        'knowledge_items' => ['name', 'description'],
        'sources' => [
            'title', 'source_type', 'publisher', 'url', 'edition', 'published_at', ...SourcePublicLink::FIELDS,
        ],
    ];
    private const DEFAULTS = [
        'certifications' => ['description' => null, 'organization' => null, 'official_url' => null,
            'default_exam_version_id' => null],
        'exam_versions' => [
            'valid_from' => null, 'valid_to' => null, 'test_enabled' => false, 'default_test_count' => 20,
        ],
        'exam_domains' => ['sort_order' => 0, 'parent_id' => null],
        'knowledge_items' => ['description' => null],
        'sources' => ['edition' => null, 'published_at' => null, 'checked_at' => null, 'notes' => null,
            'public_url' => null, 'link_conditions' => null, 'link_basis' => null],
    ];
    private const NUMBERS = ['sort_order', 'default_test_count'];

    /**
     * @var array<string,array<string,array<string,mixed>|null>>
     */
    private array $loaded = [];

    /**
     * @var array<string,array<int,array<string,mixed>>>
     */
    private array $entities = [];

    /**
     * @var list<array{string,int,array<string,mixed>,bool}>
     */
    private array $writes = [];

    /**
     * @var array<string,true>
     */
    private array $references = [];

    /**
     * @var array<string,true>
     */
    private array $newKnowledgeLinks = [];

    /**
     * @var array<int,array<int,list<array<string,mixed>>>>
     */
    private array $newSourceLinks = [];

    private int $nextId = 0;
    private int $cert = 0;

    /** @param array<string,mixed> $input Validated catalog document. */
    public function __construct(private readonly CatalogImportPlan $plan, private readonly array $input)
    {
    }

    /** Plan entities first so any reference can point forward within the input. */
    public function build(): void
    {
        $code = $this->input['certification_code'];
        $existing = $this->find('certifications', ['code' => $code]);
        if ($existing === null || isset($this->input['certification'])) {
            $this->stage('certifications', '/certification', $code, $this->input['certification'] ?? []);
        }
        $this->cert = (int)($this->find('certifications', ['code' => $code])['id'] ?? 0);
        foreach ($this->input['categories'] ?? [] as $i => $definition) {
            $path = "/categories/$i";
            $code = $definition['code'];
            try {
                $row = $this->category($code, $definition);
                $values = [
                    'name' => $row['name'], 'parent_id' => $row['parent_id'], 'sort_order' => (int)$row['sort_order'],
                ];
                $this->plan->detail($path, 'categories', $code, $row['name'], 'MASTER', $values, $values);
            } catch (AdminDenied $error) {
                $this->plan->error($path, 'categories', $code, $error->getMessage());
            }
        }
        foreach (['exam_versions', 'exam_domains', 'knowledge_items', 'sources'] as $table) {
            foreach ($this->input[$table] ?? [] as $i => $fields) {
                $key = $fields['code'] ?? $fields['exam_version_code'];
                $this->stage($table, "/$table/$i", $key, $fields);
            }
        }
        $this->parents();
        foreach ($this->entities as $table => $entities) {
            foreach ($entities as $entity) {
                try {
                    $this->describe($table, $entity);
                } catch (AdminDenied $error) {
                    $this->plan->error($entity['path'], $table, $entity['after']['code'], $error->getMessage());
                }
            }
        }
        $this->relations();
        $this->defaultExam();
    }

    /**
     * Find an edition in the input certification, including planned inserts.
     *
     * @return array<string,mixed>
     */
    public function exam(string $code): array
    {
        return $this->required('exam_versions', ['certification_id' => $this->cert, 'code' => $code]);
    }

    /** @return array<string,mixed> */
    public function certification(): array
    {
        return $this->required('certifications', ['code' => $this->input['certification_code']]);
    }

    /** Resolve an allocation against both persisted and staged domain/knowledge links. */
    public function productionKnowledge(int $exam, string $domainCode, string $knowledgeCode): void
    {
        $domain = $this->required('exam_domains', ['exam_version_id' => $exam, 'code' => $domainCode]);
        $knowledge = $this->required('knowledge_items', ['code' => $knowledgeCode]);
        $this->checkProductionMaster($domain, $domainCode);
        $this->checkProductionMaster($knowledge, $knowledgeCode);
        $key = ['exam_domain_id' => (int)$domain['id'], 'knowledge_item_id' => (int)$knowledge['id']];
        if (
            !isset($this->newKnowledgeLinks[serialize($key)])
            && $this->find('exam_domain_knowledge_items', $key) === null
        ) {
            throw new AdminDenied('対象分野に知識項目が関連付けられていません。', 422);
        }
    }

    /** Check evidence by exact scope and location. An official source can be linked anywhere in the edition. */
    public function productionSource(
        int $exam,
        string $code,
        ?string $domainCode = null,
        ?string $location = null,
    ): void {
        $source = $this->required('sources', ['code' => $code]);
        $this->checkProductionMaster($source, $code);
        $domain = $domainCode === null ? null :
            (int)$this->required('exam_domains', ['exam_version_id' => $exam, 'code' => $domainCode])['id'];
        $sourceId = (int)$source['id'];
        $sql = 'SELECT * FROM exam_version_sources WHERE exam_version_id=? AND source_id=?';
        $params = [$exam, $sourceId];
        if ($location !== null) {
            $sql .= ' AND exam_domain_id <=> ? AND BINARY reference_location=?';
            array_push($params, $domain, $location);
        } elseif ($source['source_type'] !== 'OFFICIAL') {
            throw new AdminDenied('公式問題の根拠には公式資料を指定してください。', 422);
        }
        foreach ($this->newSourceLinks[$exam][$sourceId] ?? [] as $link) {
            if (
                $location === null
                || ($link['exam_domain_id'] === $domain && $link['reference_location'] === $location)
            ) {
                return;
            }
        }
        if (!$this->plan->rows($sql . ' ORDER BY id LIMIT 1', $params)) {
            throw new AdminDenied('対象試験版・分野に根拠資料または参照箇所が登録されていません。', 422);
        }
    }

    /** @param array<string,mixed> $row Resolved input or existing master. */
    public function checkProductionMaster(array $row, string $code): void
    {
        if ($row['code'] !== $code || !in_array($row['status'], ['DRAFT', 'PUBLISHED'], true)) {
            throw new AdminDenied('参照先の正式コード・状態を確認してください。', 422);
        }
    }

    /**
     * All table and column names derive from this class's mappings.
     *
     * @param array<string,mixed> $key Lookup fields.
     * @return array<string,mixed>|null
     */
    private function find(string $table, array $key): ?array
    {
        $id = serialize($key);
        if (!array_key_exists($id, $this->loaded[$table] ?? [])) {
            $where = implode(' AND ', array_map(static fn(string $field): string => "$field <=> ?", array_keys($key)));
            $rows = $this->plan->rows("SELECT * FROM $table WHERE $where LIMIT 2", array_values($key));
            if (count($rows) > 1) {
                throw new AdminDenied('既存の明細を一意に照合できません。', 422);
            }
            $this->loaded[$table][$id] = $rows[0] ?? null;
        }
        $row = $this->loaded[$table][$id];

        return $this->entities[$table][$row['id'] ?? 0]['after'] ?? $row;
    }

    /**
     * @param array<string,mixed> $key Lookup fields.
     * @return array<string,mixed>
     */
    private function required(string $table, array $key): array
    {
        return $this->find($table, $key) ??
            throw new AdminDenied('参照先が見つかりません。正式コードと所属を確認してください。', 422);
    }

    /**
     * @param array<string,mixed> $definition Optional input fields to verify.
     * @return array<string,mixed>
     */
    private function category(string $code, array $definition = []): array
    {
        return CategoryReference::resolve(
            $code,
            fn(string $key) => $this->find('categories', ['code' => $key]),
            $definition,
        );
    }

    /** @param array<string,mixed> $fields Validated input fields. */
    private function stage(string $table, string $path, string $code, array $fields): void
    {
        try {
            $key = match ($table) {
                'exam_versions' => ['certification_id' => (int)$this->certification()['id']],
                'exam_domains' => ['exam_version_id' => (int)$this->exam($fields['exam_version_code'])['id']],
                default => [],
            };
            $key += ['code' => $code];
            $before = $this->find($table, $key);
            foreach ($table === 'sources' ? ['title', 'source_type', 'publisher', 'url'] : ['name'] as $field) {
                if ($before === null && !isset($fields[$field])) {
                    throw new AdminDenied("新規登録には $field が必要です。", 422);
                }
            }
            $values = array_intersect_key($fields, array_flip(self::FIELDS[$table]));
            foreach (['url', 'official_url'] as $field) {
                if (isset($values[$field]) && !QuestionMarkdown::isAllowedLink($values[$field])) {
                    throw new AdminDenied('資料・公式URLを確認してください。', 422);
                }
            }
            $id = $before === null ? --$this->nextId : (int)$before['id'];
            $after = $values + ($before ?? ($key + self::DEFAULTS[$table] + ['status' => 'DRAFT', 'id' => $id]));
            if ($table === 'exam_versions') {
                PresentationInput::examPeriod($after['valid_from'], $after['valid_to']);
            }
            if ($table === 'sources') {
                SourcePublicLink::validate($values, $before ?? []);
            }
            $this->entities[$table][$id] = compact('path', 'key', 'fields', 'before', 'after');
            $this->loaded[$table][serialize($key)] = $after;
        } catch (AdminDenied $error) {
            $this->plan->error($path, $table, $code, $error->getMessage());
        }
    }

    /** Resolve parent edges before checking the final graph. */
    private function parents(): void
    {
        foreach ($this->entities['exam_domains'] ?? [] as $id => $entity) {
            if (!array_key_exists('parent', $entity['fields'])) {
                continue;
            }
            try {
                $parent = $entity['fields']['parent'];
                $key = array_replace($entity['key'], ['code' => $parent]);
                $this->entities['exam_domains'][$id]['after']['parent_id'] =
                    $parent === null ? null : (int)$this->required('exam_domains', $key)['id'];
            } catch (AdminDenied $error) {
                $this->plan->error($entity['path'], 'exam_domains', $entity['after']['code'], $error->getMessage());
                unset($this->entities['exam_domains'][$id]);
            }
        }
    }

    /** @param array<string,mixed> $entity Staged master row. */
    private function describe(string $table, array $entity): void
    {
        ['after' => $after, 'before' => $before, 'path' => $path, 'fields' => $fields] = $entity;
        $id = (int)$after['id'];
        $values = array_intersect_key($after, array_flip(self::FIELDS[$table]));
        if ($table === 'exam_domains') {
            $this->checkParents($table, $after);
            $values['parent_id'] = $after['parent_id'];
        }
        $changed = $before === null ? $values : array_filter(
            $values,
            fn(mixed $value, string $field): bool => $this->normalized($field, $value)
                !== $this->normalized($field, $before[$field]),
            ARRAY_FILTER_USE_BOTH,
        );
        $impact = $warnings = $holds = [];
        $protected = false;
        if (
            $table === 'exam_versions' && $before !== null && array_intersect_key($changed, [
            'valid_from' => true, 'valid_to' => true,
            ])
        ) {
            $this->checkPublishedDates($id, $after);
        }
        if ($before !== null && $changed) {
            $impact = $this->impact($table, $id);
            $protected = $table === 'sources' && $impact
                && array_diff_key($changed, array_flip(SourcePublicLink::FIELDS)) !== [];
            if ($impact) {
                $warnings[] = '登録済みの資格・試験版への影響を確認してください。';
            }
            if ($before['status'] === 'PUBLISHED') {
                $warnings[] = '公開中のマスターを更新します。';
            }
        }
        if ($before === null) {
            $holds[] = '初期状態は下書きです。公開には既存の承認操作が必要です。';
            $this->writes[] = [$table, $id, array_diff_key($after, ['id' => true, 'parent_id' => true]), true];
        } elseif ($changed && !$protected) {
            $this->writes[] = [$table, $id, array_diff_key($changed, ['parent_id' => true]), false];
        }
        // Parent edges are written after both endpoints exist. The completed graph has already been checked.
        if (array_key_exists('parent_id', $changed) && ($before !== null || $changed['parent_id'] !== null)) {
            $this->writes[] = [$table, $id, ['parent_id' => $changed['parent_id']], false];
        }
        $display = $before === null ? $after : $values;
        $hidden = ['id' => true, 'certification_id' => true, 'exam_version_id' => true];
        $display = array_diff_key($display, $hidden);
        $this->plan->detail(
            $path,
            $table,
            isset($fields['exam_version_code'], $fields['code'])
                ? $fields['exam_version_code'] . '/' . $after['code'] : $after['code'],
            $after['name'] ?? $after['title'],
            'MASTER',
            $before === null ? null : $this->display($table, array_intersect_key($before, $display)),
            $this->display($table, $display),
            $impact,
            $warnings,
            $holds,
        );
        if ($protected) {
            $this->plan->error($path, $table, $after['code'], '参照中の資料を改訂する場合は新しい資料コードが必要です。');
        }
    }

    /** @param array<string,mixed> $row Final master row. */
    private function checkParents(string $table, array $row): void
    {
        $seen = [$row['id'] => true];
        $published = $row['status'] === 'PUBLISHED';
        $parent = $row['parent_id'];
        while ($parent !== null) {
            if (isset($seen[$parent])) {
                throw new AdminDenied('親子関係が循環しています。', 422);
            }
            $seen[$parent] = true;
            $ancestor = $this->entities[$table][$parent]['after'] ?? $this->required($table, ['id' => $parent]);
            if ($published && $ancestor['status'] !== 'PUBLISHED') {
                throw new AdminDenied('公開済み明細の親は公開済みである必要があります。', 422);
            }
            $parent = $ancestor['parent_id'];
        }
    }

    /** @param array<string,mixed> $after Completed edition. */
    private function checkPublishedDates(int $id, array $after): void
    {
        $rows = $this->plan->rows(
            "SELECT code,exam_starts_at,exam_ends_exclusive_at FROM exam_occurrences
             WHERE exam_version_id=? AND status='PUBLISHED' ORDER BY id",
            [$id],
        );
        foreach ($rows as $row) {
            $fits = PresentationInput::occurrenceFitsVersion(
                $row['exam_starts_at'],
                $row['exam_ends_exclusive_at'],
                $after,
            );
            if (!$fits) {
                throw new AdminDenied('公開中の試験日程が新しい適用期間の外になります（' . $row['code'] . '）。', 422);
            }
        }
    }

    /** @return list<array<string,mixed>> */
    private function impact(string $table, int $id): array
    {
        $edition = 'SELECT c.code AS certification_code,c.name AS certification_name,c.status AS certification_status,
            e.code AS exam_version_code,e.name AS exam_version_name,e.status AS exam_version_status';
        $scope = ' JOIN exam_versions e ON e.id=%s JOIN certifications c ON c.id=e.certification_id';
        $order = ' ORDER BY c.code,e.code';
        $domain = ' JOIN exam_domains d ON d.id=l.exam_domain_id' . sprintf($scope, 'd.exam_version_id');
        $inclusions = ' JOIN exam_questions q ON q.question_version_id=v.id' . sprintf($scope, 'q.exam_version_id');

        return match ($table) {
            'knowledge_items' => array_values(array_unique([
                ...$this->plan->rows("$edition FROM exam_domain_knowledge_items l$domain
                    WHERE l.knowledge_item_id=?$order", [$id]),
                ...$this->plan->rows("$edition FROM question_versions v$inclusions
                    WHERE v.knowledge_item_id=?$order", [$id]),
            ], SORT_REGULAR)),
            'sources' => [
                ...$this->plan->rows("$edition FROM exam_version_sources l" . sprintf($scope, 'l.exam_version_id')
                    . " WHERE l.source_id=?$order", [$id]),
                ...$this->plan->rows("$edition FROM question_version_sources l
                    JOIN question_versions v ON v.id=l.question_version_id
                    JOIN questions q ON q.id=v.question_id JOIN certifications c ON c.id=q.certification_id
                    LEFT JOIN exam_questions a ON a.question_version_id=v.id
                    LEFT JOIN exam_versions e ON e.id=a.exam_version_id WHERE l.source_id=?$order", [$id]),
            ],
            'certifications', 'exam_versions', 'exam_domains' => $this->plan->rows(
                "$edition FROM exam_versions e JOIN certifications c ON c.id=e.certification_id "
                . match ($table) {
                    'certifications' => 'WHERE c.id=?',
                    'exam_versions' => 'WHERE e.id=?',
                    'exam_domains' => 'JOIN exam_domains d ON d.exam_version_id=e.id WHERE d.id=?',
                } . $order,
                [$id],
            ),
            default => [],
        };
    }

    /**
     * @param array<string,mixed> $values Values without private or housekeeping fields.
     * @return array<string,mixed>
     */
    private function display(string $table, array $values): array
    {
        if (array_key_exists('parent_id', $values)) {
            $id = $values['parent_id'];
            $values['parent'] = $id === null ? null :
                ($this->entities[$table][$id]['after'] ?? $this->required($table, ['id' => $id]))['code'];
            unset($values['parent_id']);
        }
        if (array_key_exists('default_exam_version_id', $values)) {
            // Only new certifications include the default pointer in this row's details.
            $values['default_exam_version_code'] = null;
            unset($values['default_exam_version_id']);
        }
        foreach ($values as $field => $value) {
            $values[$field] = $this->normalized($field, $value);
        }

        return $values;
    }

    /** Normalize only DB numeric types so nullable values and literal text remain distinct. */
    private function normalized(string $field, mixed $value): mixed
    {
        return match (true) {
            $field === 'test_enabled' => (bool)$value,
            in_array($field, self::NUMBERS, true) => (int)$value,
            $field === 'parent_id' && $value !== null => (int)$value,
            default => $value,
        };
    }

    /** Add only explicitly supplied associations and preserve existing rows and verification metadata. */
    private function relations(): void
    {
        foreach ($this->entities as $entities) {
            foreach ($entities as ['path' => $path, 'fields' => $fields, 'after' => $row]) {
                $id = (int)$row['id'];
                $owner = null;
                foreach (['categories', 'aliases', 'knowledge', 'sources'] as $group) {
                    foreach ($fields[$group] ?? [] as $i => $item) {
                        $pointer = "$path/$group/$i";
                        try {
                            $owner ??= $this->relationOwner($row, $fields['exam_version_code'] ?? null);
                            $this->relation($pointer, $group, $id, $row, $item, $owner);
                        } catch (AdminDenied $error) {
                            $this->plan->error($pointer, $group, $item['code'] ?? $item, $error->getMessage());
                        }
                    }
                }
            }
        }
    }

    /**
     * Resolve owning codes and statuses from the same master snapshot as the relation.
     *
     * @param array<string,mixed> $row Owning row, including any staged changes.
     * @return array<string,mixed>
     */
    private function relationOwner(array $row, ?string $examCode): array
    {
        $owner = [];
        $domain = isset($row['exam_version_id']) ? $row : null;
        $exam = $examCode === null ? null : ($domain === null ? $row : $this->exam($examCode));
        $masters = ['certification' => $this->certification(), 'exam_version' => $exam, 'exam_domain' => $domain];
        foreach ($masters as $key => $master) {
            if ($master !== null) {
                foreach (['code', 'name', 'status'] as $field) {
                    $owner[$key . '_' . $field] = $master[$field];
                }
            }
        }

        return $owner;
    }

    /**
     * @param array<string,mixed> $row Owning row.
     * @param array{code:string,purpose:string,reference_location:string}|string $item Association.
     * @param array<string,mixed> $owner Owning codes, names and statuses.
     */
    private function relation(string $path, string $group, int $id, array $row, array|string $item, array $owner): void
    {
        $target = match ($group) {
            'categories' => is_string($item) ? $this->category($item) : [],
            'knowledge' => $this->required('knowledge_items', ['code' => $item]),
            'sources' => is_array($item) ? $this->required('sources', ['code' => $item['code']]) : [],
            default => [],
        };
        [$table, $key, $values, $display] = is_array($item) ? [
            'exam_version_sources', ['exam_version_id' => (int)($row['exam_version_id'] ?? $id),
                'exam_domain_id' => isset($row['exam_version_id']) ? $id : null,
                'source_id' => (int)$target['id'],
                'purpose' => $item['purpose'], 'reference_location' => $item['reference_location']], [], $item,
        ] : match ($group) {
            'categories' => ['certification_categories',
                ['certification_id' => $id, 'category_id' => (int)$target['id']], [], ['category_code' => $item]],
            'aliases' => ['certification_aliases', ['certification_id' => $id,
                'normalized_alias' => SearchText::normalize($item)], ['alias' => $item], []],
            'knowledge' => ['exam_domain_knowledge_items',
                ['exam_domain_id' => $id, 'knowledge_item_id' => (int)$target['id']], [], ['knowledge_code' => $item]],
            default => throw new AdminDenied('関連情報の種別を確認してください。', 422),
        };
        $old = $this->find($table, $key);
        if (is_array($item) && $old !== null && $old['reference_location'] !== $item['reference_location']) {
            throw new AdminDenied('参照箇所が既存の資料関連と重複しています。', 422);
        }
        $updatedAlias = isset($values['alias']) && $old !== null && $old['alias'] !== $values['alias'];
        if ($old === null) {
            if (is_array($item)) {
                $this->reserveReference($key, $item['reference_location']);
                $display += ['verification_notes' => null, 'verified_at' => null];
            } elseif ($group === 'knowledge') {
                $this->newKnowledgeLinks[serialize($key)] = true;
            }
            if (isset($key['exam_version_id'], $key['source_id'])) {
                $this->newSourceLinks[$key['exam_version_id']][$key['source_id']][] = $key;
            }
            $this->writes[] = [$table, 0, $key + $values, true];
        } elseif ($updatedAlias) {
            $this->writes[] = [$table, (int)$old['id'], $values, false];
        }
        $changed = $old === null || $updatedAlias;
        $uses = $changed ? $this->relationUses($group, $owner, $target['status'] ?? null, $old === null) : [];
        $warn = $changed && ($row['status'] === 'PUBLISHED' || $uses);
        $this->plan->detail(
            $path,
            $table,
            is_array($item) ? $item['code'] : $item,
            $target['name'] ?? $target['title'] ?? $values['alias'] ?? null,
            'MASTER',
            $old === null ? null : $display + array_intersect_key($old, $values),
            $display + $values,
            impact: $uses ? [$owner + ['uses' => $uses]] : [],
            warnings: $warn ? ['関連情報は確定時にマスターへ直接反映されます。'] : [],
            relationOwner: $owner,
        );
    }

    /**
     * Identify catalog surfaces and review evidence that use the changed relationship.
     *
     * @param array<string,mixed> $owner Owning codes, names and statuses.
     * @return list<string>
     */
    private function relationUses(string $group, array $owner, ?string $targetStatus, bool $new): array
    {
        $certStatus = $owner['certification_status'];
        if ($group === 'categories' || $group === 'aliases') {
            if (
                !in_array($certStatus, ['PUBLISHED', 'SUSPENDED'], true)
                || ($group === 'categories' && $targetStatus !== 'PUBLISHED')
            ) {
                return [];
            }
            $uses = ['CERTIFICATION_DETAIL'];
            if ($certStatus === 'PUBLISHED') {
                $uses[] = 'CERTIFICATION_LISTING';
                if ($group === 'categories') {
                    array_push($uses, 'CATEGORY_FILTER', 'RELATED_CERTIFICATIONS');
                } elseif ($new) {
                    $uses[] = 'CERTIFICATION_SEARCH';
                }
            }

            return $uses;
        }
        if (
            $certStatus !== 'PUBLISHED' || $owner['exam_version_status'] !== 'PUBLISHED'
            || ($owner['exam_domain_status'] ?? 'PUBLISHED') !== 'PUBLISHED'
        ) {
            return [];
        }

        return [isset($owner['exam_domain_status']) ? 'DOMAIN_REVIEW_EVIDENCE' : 'EXAM_REVIEW_EVIDENCE'];
    }

    /**
     * Apply the existing reference-location collation to new links before any row exists to compare.
     *
     * @param array<string,mixed> $key Relational identity columns.
     */
    private function reserveReference(array $key, string $location): void
    {
        $weights = $this->plan->rows(
            'SELECT HEX(WEIGHT_STRING(CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_ai_ci)) AS weight',
            [$location],
        );
        $key['reference_location'] = $weights[0]['weight'];
        $identity = serialize($key);
        if (isset($this->references[$identity])) {
            throw new AdminDenied('同じ資料関連を重複して指定できません。', 422);
        }
        $this->references[$identity] = true;
    }

    /** Default editions use the same published scope as the existing management operation. */
    private function defaultExam(): void
    {
        $code = $this->input['default_exam_version_code'] ?? null;
        if ($code === null) {
            return;
        }
        $path = '/default_exam_version_code';
        try {
            $cert = $this->certification();
            $exam = $this->exam($code);
            if ($cert['status'] !== 'PUBLISHED' || $exam['status'] !== 'PUBLISHED') {
                throw new AdminDenied('公開済み資格に所属する公開済み試験版を指定してください。', 422);
            }
            $previous = $cert['default_exam_version_id'];
            $before = $previous === null ? null : $this->required('exam_versions', [
                'certification_id' => $this->cert, 'id' => $previous,
            ])['code'];
            if ($before !== $code) {
                $values = ['default_exam_version_id' => (int)$exam['id']];
                $this->writes[] = ['certifications', $this->cert, $values, false];
            }
            $this->plan->detail(
                $path,
                'default_exam_version',
                $code,
                $exam['name'],
                'MASTER',
                ['default_exam_version_code' => $before],
                ['default_exam_version_code' => $code],
                $this->impact('exam_versions', (int)$exam['id']),
            );
        } catch (AdminDenied $error) {
            $this->plan->error($path, 'default_exam_version', $code, $error->getMessage());
        }
    }

    /**
     * Apply the validated master writes, then parent edges, with database-generated IDs.
     *
     * @return array<int,int> Temporary IDs and their persisted replacements.
     */
    public function apply(Connection $db): array
    {
        $ids = [];
        $edges = [];
        foreach ($this->writes as [$table, $id, $data, $insert]) {
            if (array_key_exists('parent_id', $data)) {
                $edges[] = [$table, $id, $data['parent_id']];
                continue;
            }
            if (!$data) {
                continue;
            }
            foreach ($data as $field => $value) {
                if (str_ends_with($field, '_id') && is_int($value) && $value < 0) {
                    $data[$field] = $ids[$value];
                } elseif (is_bool($value)) {
                    $data[$field] = (int)$value;
                }
            }
            if (!in_array($table, ['certification_categories', 'exam_domain_knowledge_items'], true)) {
                $data['modified'] = gmdate('Y-m-d H:i:s');
                if ($insert) {
                    $data['created'] = $data['modified'];
                }
            }
            if ($insert) {
                $statement = $db->insert($table, $data);
                if ($id < 0) {
                    $ids[$id] = (int)$statement->lastInsertId();
                }
            } else {
                $db->update($table, $data, ['id' => $id]);
            }
        }
        foreach ($edges as [$table, $id, $parent]) {
            $db->update($table, ['parent_id' => $ids[$parent] ?? $parent, 'modified' => gmdate('Y-m-d H:i:s')], [
                'id' => $ids[$id] ?? $id,
            ]);
        }

        return $ids;
    }
}
