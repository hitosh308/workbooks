<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use App\Service\Admin\CategoryReference;
use App\Service\Question\Question;
use App\Service\Question\QuestionGroups;
use App\Service\Question\QuestionMarkdown;
use App\Service\Question\QuestionMedia;
use App\Service\SearchText;
use Cake\Database\Connection;

/** Resolve code references against the database and earlier planned rows without writing during validation. */
final class ImportPlan
{
    /**
     * @var array<string,array<string,array<string,mixed>|null>>
     */
    private array $cache = [];
    /**
     * @var list<array<mixed>>
     */
    private array $observations = [];
    /**
     * @var list<array{string,array<string,mixed>,int,bool,bool}>
     */
    private array $operations = [];
    /**
     * @var list<int>
     */
    private array $drafts = [];
    /**
     * @var array<string,string>
     */
    private array $locals = [];
    /**
     * @var array<string,array<string,bool>>
     */
    private array $seen = [];
    /**
     * @var array<string,array<int,array<string,mixed>>> Latest planned parent rows by internal or temporary ID.
     */
    private array $hierarchy = [];
    private int $temporary = 0;
    /**
     * @var list<array<string,mixed>>
     */
    public array $diff = [];
    /**
     * @var list<array<string,string>>
     */
    public array $issues = [];
    /**
     * @var array<string,int>
     */
    public array $counts = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'warnings' => 0, 'errors' => 0];
    /**
     * @var list<array<string,mixed>>
     */
    private array $changes = [];
    /**
     * @var array<string,int> Management code/version to planned version ID.
     */
    private array $targets = [];
    /**
     * @var array<string,bool> Verified package or stored image codes for this validation pass.
     */
    private array $checkedImages = [];
    /**
     * @var array<string,array<string,array{code:string,digest:string,exact:string}>> Existing and planned versions by body and target.
     */
    private array $versionsByBody = [];
    private string $path = '';
    /**
     * @var array<int,list<int>> Inclusions in this package, keyed by question version.
     */
    private array $inclusions = [];
    /**
     * @var array<int,true> Question versions assigned to a group in this package.
     */
    private array $grouped = [];
    /**
     * @var array<int,string> Shared material digests by planned question version.
     */
    private array $materialDigests = [];
    /**
     * @var array<int,array{path:string,body:string,code:string,target:string,digest:string}>
     */
    private array $pendingMatches = [];

    private const REGISTRATION_INSERTS = [
        'questions', 'question_versions', 'question_choices', 'question_version_sources',
        'exam_questions', 'exam_question_domains',
    ];
    private const GROUP_INSERTS = ['question_group_versions', 'question_group_members', 'question_group_media'];

    /** Build the same plan under locks for validation and commit. */
    public function __construct(
        private Connection $db,
        private ImportPackage $package,
        private bool $draftRegistration = false,
        private bool $allowNewImages = false,
        private bool $allowNewGroups = false,
    ) {
        if (isset($package->data['question_groups'])) {
            $this->counts['question_groups'] = count($package->data['question_groups']);
            $this->counts['group_members'] = $package->data['manifest']['expected_counts']['group_members'];
        }
        $this->loadMatchingBodies(array_column($package->data['questions'] ?? [], 'body'));
        foreach (ImportPackage::SECTIONS as $table) {
            foreach ($package->data[$table] ?? [] as $i => $input) {
                $this->path = "$table/$i";
                try {
                    $this->changes = [];
                    $before = count($this->operations);
                    [$key, $new] = $this->plan($table, $input);
                    $identity = $table === 'question_groups' ? strtolower($key) : $key;
                    if (isset($this->seen[$table][$identity])) {
                        $this->invalid('パッケージ内で対象が重複しています。');
                    }
                    $this->seen[$table][$identity] = true;
                    $action = count($this->operations) === $before ? 'skipped' : ($new ? 'created' : 'updated');
                    $this->counts[$action]++;
                    $this->diff[] = ['path' => $this->path, 'target' => $key, 'action' => $action,
                        'changes' => $this->changes];
                } catch (AdminDenied $e) {
                    $this->issue('ERROR', $e->getMessage());
                    break 2;
                }
            }
        }
        if (!$this->counts['errors']) {
            foreach ($this->pendingMatches as $id => $match) {
                $this->path = $match['path'];
                try {
                    $this->checkQuestionMatches(
                        $match['body'],
                        $match['code'],
                        $match['target'],
                        $match['digest'],
                        $this->materialDigests[$id] ?? null,
                    );
                } catch (AdminDenied $e) {
                    $this->issue('ERROR', $e->getMessage());
                    break;
                }
            }
        }
    }

    /** Read the formal code assigned to a local ID by this plan. */
    public function questionCode(string $id): string
    {
        return $this->locals[$id] ?? $id;
    }

    /** Derive the persisted code of a newly registered local question. */
    public static function codeForLocalQuestion(string $packageId, string $localId): string
    {
        return 'Q-' . substr(hash('sha256', $packageId . '/' . $localId), 0, 32);
    }

    /** Fingerprint the resolved rows and intended changes. */
    public function revision(): string
    {
        return hash('sha256', serialize([$this->observations, $this->diff]));
    }

    /** Record a bounded issue against the current input row. */
    private function issue(string $severity, string $message): void
    {
        $this->counts[$severity === 'ERROR' ? 'errors' : 'warnings']++;
        $this->issues[] = ['severity' => $severity, 'path' => $this->path, 'code' => 'CONTENT', 'message' => $message];
    }

    /** Stop planning at the first inconsistent target. */
    private function invalid(string $message): never
    {
        throw new AdminDenied($message, 422);
    }

    /**
     * Lock one unambiguous existing row or return an earlier planned row.
     *
     * @param array<string,mixed> $keys Lookup columns.
     * @return array<string,mixed>|null
     */
    private function lookup(string $table, array $keys): ?array
    {
        $key = serialize($keys);
        if (!array_key_exists($key, $this->cache[$table] ?? [])) {
            $where = implode(' AND ', array_map(static fn($k) => "$k <=> ?", array_keys($keys)));
            $rows = $this->db->execute("SELECT * FROM $table WHERE $where LIMIT 2 FOR UPDATE", array_values($keys))
                ->fetchAll('assoc');
            if (count($rows) > 1) {
                $this->invalid('対象を一意に識別できません。');
            }
            $this->observations[] = [$table, $keys, $rows];
            $this->cache[$table][$key] = $rows[0] ?? null;
        }

        return $this->cache[$table][$key];
    }

    /**
     * Resolve a required code reference.
     *
     * @param array<string,mixed> $keys Lookup columns.
     */
    private function id(string $table, array $keys): int
    {
        $row = $this->lookup($table, $keys);
        if (!$row) {
            $this->invalid('参照先がありません（' . $table . '）。');
        }

        return (int)$row['id'];
    }

    /**
     * All column and table names come from the server-side mapping.
     *
     * @param array<string,mixed> $keys Lookup columns.
     * @param array<string,mixed> $values Content fields.
     * @param array<string,mixed> $defaults Creation defaults.
     */
    private function save(
        string $table,
        array $keys,
        array $values,
        bool $update = false,
        array $defaults = [],
        bool $timestamps = true,
        bool $identity = true,
    ): int {
        $row = $this->lookup($table, $keys);
        if ($row) {
            $changed = array_filter($values, static fn($v, $k) => ($v === null) !== ($row[$k] === null)
                || (string)$v !== (string)$row[$k], ARRAY_FILTER_USE_BOTH);
            if ($changed && $this->draftRegistration) {
                $this->invalid('自動登録では既存行を変更できません。');
            }
            if ($changed && !$update) {
                $this->invalid('既存の内容と異なります。明示更新または新版を指定してください。');
            }
            if ($changed) {
                foreach ($changed as $field => $value) {
                    if ($field === 'storage_path' || str_ends_with($field, '_id')) {
                        $this->changes[] = ['field' => $field === 'parent_id' ? 'parent' : '参照先'];
                    } else {
                        $this->changes[] = ['field' => $field,
                            'from' => $field === 'content_hash' && is_string($row[$field])
                                ? bin2hex($row[$field]) : $row[$field],
                            'to' => $field === 'content_hash' ? bin2hex($value) : $value];
                    }
                }
                $this->operations[] = [$table, $changed, (int)$row['id'], true, $timestamps];
                $this->cache[$table][serialize($keys)] = $changed + $row;
            }

            return (int)($row['id'] ?? 0);
        }
        $newImage = $this->allowNewImages
            && (($table === 'media_assets' && ($values['mime_type'] ?? null) === 'image/png')
                || $table === 'question_version_media');
        $newGroup = $this->allowNewGroups && in_array($table, self::GROUP_INSERTS, true);
        if (
            $this->draftRegistration && !$newImage && !$newGroup
            && !in_array($table, self::REGISTRATION_INSERTS, true)
        ) {
            $this->invalid('参照するマスターまたは関連の事前整備が必要です。');
        }
        $id = $identity ? --$this->temporary : 0;
        $data = $keys + $values + $defaults;
        $this->operations[] = [$table, $data, $id, false, $timestamps];
        $this->cache[$table][serialize($keys)] = $data + ['id' => $id];

        return $id;
    }

    /**
     * Plan a complete immutable group after resolving the ordinary questions, inclusions and media.
     *
     * @param array<string,mixed> $in Validated group definition.
     * @return array{string,bool}
     */
    private function questionGroup(array $in, int $cert, int $exam): array
    {
        if ($this->draftRegistration && !$this->allowNewGroups) {
            $this->invalid('大問を登録できる環境・契約を確認してください。');
        }
        $number = $in['version_no'];
        $key = ['exam_version_id' => $exam, 'code' => $in['code'], 'version_no' => $number];
        $old = $this->lookup('question_group_versions', $key);
        if ($number > 1) {
            $prior = $this->lookup('question_group_versions', array_replace($key, ['version_no' => $number - 1]));
            if (!$prior || $prior['code'] !== $in['code']) {
                $this->invalid('同じ大問コードで連続する直前版が必要です。');
            }
        }
        $members = $seen = $summary = [];
        foreach ($in['members'] as $index => $member) {
            $position = $index + 1;
            $code = $this->questionCode($member['question']);
            $q = $this->lookup('questions', ['code' => $code]);
            if (!$q || (int)$q['certification_id'] !== $cert || $member['position'] !== $position) {
                $this->invalid('小問の資格と連続する出題順を確認してください。');
            }
            $qid = (int)$q['id'];
            $version = $this->lookup('question_versions', [
                'question_id' => $qid, 'version_no' => $member['version_no'],
            ]);
            if (!$version || isset($seen[$qid]) || isset($this->grouped[(int)$version['id']])) {
                $this->invalid('小問版の参照または大問への重複所属を確認してください。');
            }
            $vid = (int)$version['id'];
            $inclusion = $this->id('exam_questions', [
                'exam_version_id' => $exam, 'question_id' => $qid, 'question_version_id' => $vid,
            ]);
            if (!$old && ($vid >= 0 || ($this->inclusions[$vid] ?? []) !== [$inclusion])) {
                $this->invalid('新しい小問版と対象試験版の収録を同じパッケージに登録してください。');
            }
            if (
                ($in['change_type'] ?? null) === 'SCORING' && $version['predecessor_version_id'] !== null
                && $version['change_type'] !== 'SCORING'
            ) {
                $this->invalid('採点に影響する共通資料の改訂では既存小問も採点影響版として登録してください。');
            }
            $members[] = [
                'position' => $position, 'question_id' => $qid, 'question_version_id' => $vid,
                'exam_question_id' => $inclusion,
            ];
            $seen[$qid] = $this->grouped[$vid] = true;
            $summary[] = $position . ' ' . $code . '/' . $member['version_no'];
        }
        $assets = $images = $mediaRows = [];
        foreach ($in['media'] as $code) {
            $asset = $this->lookup('media_assets', ['code' => $code]);
            if (
                !$asset || $asset['media_type'] !== 'IMAGE' || $asset['status'] === 'SUSPENDED'
                || trim((string)$asset['alt_text']) === '' || trim((string)$asset['rights_notes']) === ''
                || (!isset($this->checkedImages[$code]) && QuestionMedia::imagePath(
                    $asset['storage_path'],
                    $asset['mime_type'],
                    $asset['content_hash'],
                ) === null)
            ) {
                $this->invalid('共通資料の画像・権利・代替テキストを確認してください。');
            }
            $assets[] = (int)$asset['id'];
            $mediaRows[] = $asset;
            $images[$code] = ['url' => '/img/questions/preview.png', 'alt' => $asset['alt_text']];
        }
        $parser = new QuestionMarkdown($images);
        if (
            $parser->render($in['body'])['violations']
            || array_diff($in['media'], $parser->mediaCodes($in['body']))
        ) {
            $this->invalid('共通資料のMarkdownと画像の関連付けを確認してください。');
        }
        $group = $this->save('question_group_versions', $key, [
            'body' => $in['body'], 'member_count' => count($members), 'change_type' => $in['change_type'] ?? null,
        ], false, ['status' => 'DRAFT']);
        if ($old) {
            $storedMembers = array_map(static fn(array $row): array => array_map(
                'intval',
                array_intersect_key($row, array_flip([
                    'position', 'question_id', 'question_version_id', 'exam_question_id',
                ])),
            ), QuestionGroups::members($this->db, $group, true));
            $storedAssets = array_map('intval', array_column(QuestionGroups::media($this->db, $group, true), 'id'));
            if (
                ImportPackage::digest($storedMembers) !== ImportPackage::digest($members)
                || array_diff($storedAssets, $assets) || array_diff($assets, $storedAssets)
            ) {
                $this->invalid('登録済みの大問構成・媒体を変更できません。新版を指定してください。');
            }
            $this->observations[] = [$storedMembers, $storedAssets];
        } else {
            $material = QuestionContent::materialDigest($in['body'], $mediaRows);
            foreach ($members as $member) {
                $this->materialDigests[$member['question_version_id']] = $material;
                $key = ['question_group_version_id' => $group] + $member;
                $this->link('question_group_members', $key);
            }
            foreach ($assets as $asset) {
                $this->link('question_group_media', [
                    'question_group_version_id' => $group, 'media_asset_id' => $asset,
                ]);
            }
        }
        $this->changes[] = ['field' => '小問（順序・版）', 'to' => implode('、', $summary)];
        $this->changes[] = ['field' => '共通資料の画像', 'to' => implode('、', $in['media'])];

        return [implode('/', [$in['certification'], $in['exam'], $in['code'], $number]), !$old];
    }

    /**
     * Map one validated input record onto its catalog rows.
     *
     * @param array<string,mixed> $in Validated input record.
     * @return array{string,bool}
     */
    private function plan(string $table, array $in): array
    {
        if ($table === 'categories') {
            $this->category($in['code'], $in);

            return [$in['code'], false];
        }
        $update = $in['update'] ?? false;
        $code = $in['code'] ?? '';
        $key = ['code' => $code];
        $cert = isset($in['certification']) ? $this->id('certifications', ['code' => $in['certification']]) : null;
        $exam = isset($in['exam'])
            ? $this->id('exam_versions', ['certification_id' => $cert, 'code' => $in['exam']]) : null;
        $draft = ['status' => 'DRAFT'];
        $values = array_intersect_key($in, array_flip(['name', 'description', 'organization', 'official_url', 'title',
            'source_type', 'publisher', 'url', 'edition', 'sort_order', 'valid_from', 'valid_to', 'published_at']));
        foreach (['url', 'official_url'] as $field) {
            if (isset($values[$field]) && !QuestionMarkdown::isAllowedLink($values[$field])) {
                $this->invalid('資料・公式URLを確認してください。');
            }
        }
        if ($table === 'exam_versions') {
            $key = ['certification_id' => $cert] + $key;
        } elseif ($table === 'exam_domains') {
            $key = ['exam_version_id' => $exam] + $key;
        }
        if (isset($in['parent'])) {
            $parentKey = ['code' => $in['parent']];
            if ($table === 'exam_domains') {
                $parentKey = ['exam_version_id' => $exam] + $parentKey;
            }
            $parent = $this->lookup($table, $parentKey);
            if (!$parent) {
                $this->invalid('親を先に定義してください。');
            }
            $values['parent_id'] = $parent['id'];
            $visited = [];
            while ($parent) {
                if ($parent['code'] === $code || isset($visited[$parent['id']])) {
                    $this->invalid('親子関係が循環しています。');
                }
                $visited[$parent['id']] = true;
                $parent = empty($parent['parent_id']) ? null : $this->byId($table, (int)$parent['parent_id']);
            }
        }
        if ($table === 'question_groups') {
            return $this->questionGroup($in, (int)$cert, (int)$exam);
        }
        if ($table === 'questions') {
            return $this->question($in, $cert ?? throw new AdminDenied('資格コードが必要です。', 422));
        }
        if ($table === 'exam_questions') {
            $qcode = $this->locals[$in['question']] ?? $in['question'];
            $q = $this->lookup('questions', ['code' => $qcode]);
            if (!$q || (int)$q['certification_id'] !== $cert) {
                $this->invalid('収録先の資格と問題が一致しません。');
            }
            $v = $this->id('question_versions', ['question_id' => (int)$q['id'], 'version_no' => $in['version_no']]);
            $key = ['exam_version_id' => $exam, 'question_id' => (int)$q['id'], 'question_version_id' => $v];
            $old = $this->lookup($table, $key);
            $group = $v > 0 ? QuestionGroups::forVersion($this->db, $v, true) : null;
            if ($group !== null && (!$old || (int)$old['id'] !== (int)$group['exam_question_id'] || $update)) {
                $this->invalid('大問に固定された収録先・分野・登録順は変更できません。');
            }
            $id = $this->save($table, $key, $values, $update, $draft);
            $this->inclusions[$v][] = $id;
            foreach ($in['domains'] as $domain) {
                $d = $this->id('exam_domains', ['exam_version_id' => $exam, 'code' => $domain]);
                $link = ['exam_question_id' => $id, 'exam_domain_id' => $d];
                $this->link('exam_question_domains', $link, $old, $update);
            }

            return [implode('/', [$in['certification'], $in['exam'], $qcode, $in['version_no']]), !$old];
        }
        $old = $this->lookup($table, $key);
        if ($table === 'exam_versions') {
            $from = $in['valid_from'] ?? $old['valid_from'] ?? null;
            $to = $in['valid_to'] ?? $old['valid_to'] ?? null;
            if ($from !== null && $to !== null && $from > $to) {
                $this->invalid('試験版の適用開始日と終了日を確認してください。');
            }
        }
        if ($table === 'certifications' && $code === 'search') {
            $this->invalid('資格コード search は予約されています。');
        }
        if ($table === 'media_assets' && isset($in['file'])) {
            $bytes = $this->package->images[$in['file']];
            $digest = hash('sha256', $bytes, true);
            $hash = bin2hex($digest);
            $ext = pathinfo($in['file'], PATHINFO_EXTENSION);
            $storage = "images/import-$hash.$ext";
            if (
                $old && $old['content_hash'] === $digest
                && QuestionMedia::imagePath($old['storage_path'], $old['mime_type'], $old['content_hash']) !== null
            ) {
                $storage = $old['storage_path'];
            }
            $mime = match ($ext) {
                'png' => 'image/png', 'webp' => 'image/webp', default => 'image/jpeg',
            };
            $values += ['media_type' => 'IMAGE', 'content_hash' => $digest, 'storage_path' => $storage,
                'file_size' => strlen($bytes), 'mime_type' => $mime, 'rights_notes' => $in['rights_notes'],
                'alt_text' => $in['alt_text']];
            $this->checkedImages[$code] = true;
        }
        if ($table === 'media_assets' && isset($in['external_provider'])) {
            if (
                !(new QuestionMarkdown())->videoUrl(
                    $in['external_provider'],
                    $in['external_media_id'],
                    getenv('QUESTION_YOUTUBE_ENABLED') === '1',
                )
            ) {
                $this->invalid('動画の提供元・ID・利用設定を確認してください。');
            }
            $values += ['media_type' => 'VIDEO', 'external_provider' => $in['external_provider'],
                'external_media_id' => $in['external_media_id'], 'rights_notes' => $in['rights_notes']];
        }
        if ($table === 'media_assets' && $old && $old['media_type'] !== $values['media_type']) {
            $this->invalid('媒体種別を変更する場合は新しいコードが必要です。');
        }
        // Referenced source editions and media are part of review evidence. Use a new code for a replacement.
        if ($old && $update && in_array($table, ['sources', 'media_assets'], true)) {
            [$links, $fk] = $table === 'sources' ? ['question_version_sources', 'source_id']
                : ['question_version_media', 'media_asset_id'];
            $linked = $this->db->execute("SELECT 1 FROM $links WHERE $fk=? LIMIT 1 FOR UPDATE", [$old['id']])->fetch();
            if ($table === 'media_assets' && !$linked) {
                $linked = $this->db->execute(
                    'SELECT 1 FROM question_group_media WHERE media_asset_id=? LIMIT 1 FOR UPDATE',
                    [$old['id']],
                )->fetch();
            }
            if ($table === 'sources' && !$linked) {
                $linked = $this->db->execute(
                    'SELECT 1 FROM exam_version_sources WHERE source_id=? LIMIT 1 FOR UPDATE',
                    [$old['id']],
                )->fetch();
            }
            $update = !$linked;
        }
        $id = $this->save($table, $key, $values, $update, $draft);
        if ($table === 'exam_domains') {
            $this->hierarchy[$table][$id] = $values + $key + ['id' => $id] + ($old ?? []);
        }
        foreach ($in['categories'] ?? [] as $category) {
            $this->link('certification_categories', ['certification_id' => $id,
                'category_id' => (int)$this->category($category)['id']], $old, $update);
        }
        foreach ($in['aliases'] ?? [] as $alias) {
            $keys = ['certification_id' => $id, 'normalized_alias' => SearchText::normalize($alias)];
            $this->requireUpdate('certification_aliases', $keys, $old, $update);
            $this->save('certification_aliases', $keys, ['alias' => $alias], $update);
        }
        foreach ($in['knowledge'] ?? [] as $knowledge) {
            $this->link('exam_domain_knowledge_items', ['exam_domain_id' => $id,
                'knowledge_item_id' => $this->id('knowledge_items', ['code' => $knowledge])], $old, $update);
        }
        foreach ($in['sources'] ?? [] as $ref) {
            $keys = ['exam_version_id' => $exam ?? $id, 'exam_domain_id' => $exam === null ? null : $id,
                'source_id' => $this->id('sources', ['code' => $ref['code']]), 'purpose' => $ref['purpose'],
                'reference_location' => $ref['reference_location']];
            $this->requireUpdate('exam_version_sources', $keys, $old, $update);
            $this->save('exam_version_sources', $keys, []);
        }

        $parts = [$in['certification'] ?? null, $in['exam'] ?? null, $code];

        return [implode('/', array_filter($parts, static fn($part) => $part !== null)), !$old];
    }

    /**
     * @param array<string,mixed> $definition Optional input fields to verify.
     * @return array<string,mixed>
     */
    private function category(string $code, array $definition = []): array
    {
        return CategoryReference::resolve(
            $code,
            fn(string $key) => $this->lookup('categories', ['code' => $key]),
            $definition,
        );
    }

    /**
     * Follow a parent in the combined persisted and planned hierarchy.
     *
     * @return array<string,mixed>|null
     */
    private function byId(string $table, int $id): ?array
    {
        return $this->hierarchy[$table][$id] ?? $this->lookup($table, ['id' => $id]);
    }

    /**
     * Require explicit consent to add links to existing records.
     *
     * @param array<string,mixed> $keys Lookup columns.
     * @param array<string,mixed>|null $owner Existing relationship owner.
     */
    private function requireUpdate(string $table, array $keys, ?array $owner, bool $update): void
    {
        if ($owner && !$update && !$this->lookup($table, $keys)) {
            $this->invalid('既存の関連を追加するには明示更新が必要です。');
        }
    }

    /**
     * Append a relationship once.
     *
     * @param array<string,mixed> $keys Lookup columns.
     * @param array<string,mixed>|null $owner Existing relationship owner.
     */
    private function link(string $table, array $keys, ?array $owner = null, bool $update = false): void
    {
        $this->requireUpdate($table, $keys, $owner, $update);
        $this->save($table, $keys, [], false, [], false, false);
    }

    /**
     * Load same-body candidates once for the package. All versions participate, including legacy approval hashes.
     *
     * @param list<string> $bodies Submitted Markdown bodies.
     */
    private function loadMatchingBodies(array $bodies): void
    {
        if (!$bodies) {
            return;
        }
        $bodies = array_values(array_unique($bodies));
        $marks = implode(',', array_fill(0, count($bodies), '?'));
        $rows = $this->db->execute("SELECT v.id, v.body, q.code, v.version_no
            FROM question_versions v JOIN questions q ON q.id=v.question_id
            WHERE CAST(v.body AS BINARY) IN ($marks) ORDER BY v.id FOR SHARE", $bodies)->fetchAll('assoc');
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $digest = QuestionContent::registrationDigest(QuestionContent::read($this->db, $id, true));
            $material = QuestionContent::storedMaterialDigest($this->db, $id, true);
            $target = $row['code'] . '/' . $row['version_no'];
            $this->versionsByBody[$row['body']][$target] = [
                'code' => $row['code'],
                'digest' => $digest,
                'exact' => QuestionContent::exactDuplicateDigest($digest, $material),
            ];
        }
    }

    /** Compare other problem identities and retain the candidates the administrator must see before committing. */
    private function checkQuestionMatches(
        string $body,
        string $code,
        string $target,
        string $digest,
        ?string $material = null,
    ): void {
        $exact = QuestionContent::exactDuplicateDigest($digest, $material);
        $matches = [];
        foreach ($this->versionsByBody[$body] ?? [] as $otherTarget => $candidate) {
            if ($candidate['code'] === $code) {
                continue;
            }
            if ($candidate['exact'] === $exact) {
                $this->invalid('別の問題 ' . $otherTarget . ' と登録内容が完全に重複しています。');
            }
            $matches[$otherTarget] = $candidate['exact'];
        }
        if ($matches) {
            $this->observations[] = ['matching_questions', $target, ImportPackage::digest($matches)];
            $this->issue('WARN', '別の問題と本文が一致しています。類似候補 ' . count($matches)
                . '版。候補例 ' . array_key_first($matches) . ' を確認してください。');
        }
        $this->versionsByBody[$body][$target] = ['code' => $code, 'digest' => $digest, 'exact' => $exact];
    }

    /**
     * Validate a version and schedule its dependencies.
     *
     * @param array<string,mixed> $in Validated input record.
     * @return array{string,bool}
     */
    private function question(array $in, int $cert): array
    {
        $local = $in['local_id'] ?? null;
        $code = $in['code'] ?? self::codeForLocalQuestion(
            $this->package->data['manifest']['package_id'],
            (string)$local,
        );
        $q = $this->lookup('questions', ['code' => $code]);
        if ($local !== null) {
            if ($q || isset($this->locals[$local]) || $this->lookup('questions', ['code' => $local])) {
                $this->invalid('新規問題の一時IDまたは採番コードが重複しています。');
            }
            $this->locals[$local] = $code;
        } elseif (!$q) {
            $this->invalid('新規問題にはlocal_idを指定してください。');
        }
        $qid = $this->save('questions', ['code' => $code], ['certification_id' => $cert], false, ['status' => 'DRAFT']);
        $keys = ['question_id' => $qid, 'version_no' => $in['version_no']];
        $target = "$code/" . $in['version_no'];
        if (isset($this->targets[$target])) {
            $this->invalid('パッケージ内で同じ問題版が重複しています。');
        }
        $existing = $this->lookup('question_versions', $keys);
        $knowledge = $this->id('knowledge_items', ['code' => $in['knowledge']]);
        $choices = $in['choices'];
        $correct = count(array_filter(array_column($choices, 'is_correct')));
        if (
            count(array_unique(array_column($choices, 'code'))) !== count($choices)
            || !Question::validSelection($in['question_type'], $correct, $in['required_selection_count'])
        ) {
            $this->invalid('選択肢コード・選択数・正解集合が一致しません。');
        }
        $media = [];
        $images = $videos = [];
        foreach ($in['media'] as $mediaCode) {
            $asset = $this->lookup('media_assets', ['code' => $mediaCode]);
            if (!$asset || trim($asset['rights_notes']) === '' || $asset['status'] === 'SUSPENDED') {
                $this->invalid('参照媒体・権利情報を確認してください。');
            }
            if ($asset['media_type'] === 'IMAGE' && trim((string)$asset['alt_text']) !== '') {
                if (!isset($this->checkedImages[$mediaCode])) {
                    $file = QuestionMedia::imagePath(
                        $asset['storage_path'],
                        $asset['mime_type'],
                        $asset['content_hash'],
                    );
                    if ($file === null) {
                        $this->invalid('参照画像の実ファイルまたはハッシュが一致しません。');
                    }
                    $this->checkedImages[$mediaCode] = true;
                }
                // The validation HTML is discarded. Use a URL accepted by the shared Markdown renderer.
                $images[$mediaCode] = ['url' => '/img/questions/preview.png', 'alt' => $asset['alt_text']];
            } elseif (
                $asset['media_type'] === 'VIDEO' && (new QuestionMarkdown())->videoUrl(
                    (string)$asset['external_provider'],
                    (string)$asset['external_media_id'],
                    getenv('QUESTION_YOUTUBE_ENABLED') === '1',
                ) !== null
            ) {
                $videos[] = $mediaCode;
            } else {
                $this->invalid('媒体の実形式・代替テキスト・動画提供元を確認してください。');
            }
            $media[] = (int)$asset['id'];
        }
        $prompt = [$in['body'], ...array_column($choices, 'body')];
        $feedback = [$in['explanation'], ...array_column($choices, 'explanation')];
        foreach ([[$prompt, []], [$feedback, $videos]] as [$fields, $allowedVideos]) {
            $parser = new QuestionMarkdown($images, $allowedVideos);
            foreach ($fields as $field) {
                if ($parser->render($field)['violations']) {
                    $this->invalid('許可されていないMarkdownまたは媒体です。');
                }
            }
        }
        $sourceRows = [];
        foreach ($in['sources'] as $ref) {
            $sourceRows[] = ['source_id' => $this->id('sources', ['code' => $ref['code']]),
                'reference_location' => $ref['reference_location'], 'purpose' => $ref['purpose']];
        }
        if (!$sourceRows) {
            $this->issue('WARN', '根拠資料が未登録です。公開前に確認してください。');
        }
        $digest = QuestionContent::registrationDigest($in);
        if ($existing) {
            if ($this->draftRegistration) {
                $this->invalid('登録済みの問題版は自動登録に使用できません。');
            }
            foreach (['change_type', 'change_reason'] as $field) {
                if (isset($in[$field]) && $in[$field] !== $existing[$field]) {
                    $this->invalid('同じ問題版の修正区分・理由を変更できません。');
                }
            }
            if ($digest !== ($this->versionsByBody[$in['body']][$target]['digest'] ?? null)) {
                $this->invalid('同じ問題版に異なる内容を登録できません。');
            }

            $this->targets[$target] = (int)$existing['id'];

            return [$target, false];
        }
        $number = $in['version_no'];
        if (
            $q && $this->db->execute(
                'SELECT id FROM question_versions WHERE question_id=? AND version_no>? LIMIT 1 FOR UPDATE',
                [$qid, $number],
            )->fetch()
        ) {
            $this->invalid('既存の最新版より後の版を指定してください。');
        }
        $prior = ['question_id' => $qid, 'version_no' => $number - 1];
        $predecessor = $number > 1 ? $this->id('question_versions', $prior) : null;
        if (
            $q && $this->draftRegistration
            && (!in_array($q['status'], ['DRAFT', 'PUBLISHED'], true) || $predecessor === null || $predecessor < 1)
        ) {
            $this->invalid('有効な既存問題と登録済み直前版が必要です。');
        }
        if ($q && (!($in['update'] ?? false) || !$predecessor || !isset($in['change_type'], $in['change_reason']))) {
            $this->invalid('新版は明示更新・直前版・修正区分・理由が必要です。');
        }
        $body = $in['body'];
        if (!isset($this->package->data['question_groups'])) {
            $this->checkQuestionMatches($body, $code, $target, $digest);
        }
        $values = array_intersect_key($in, array_flip(['body', 'explanation', 'difficulty', 'question_type',
            'required_selection_count', 'change_type', 'change_reason']));
        $id = $this->save('question_versions', $keys, $values + ['knowledge_item_id' => $knowledge,
            'shuffle_enabled' => (int)$in['shuffle_enabled'], 'predecessor_version_id' => $predecessor,
            'content_hash' => str_repeat("\0", 32), 'status' => 'DRAFT']);
        foreach ($choices as $index => $choice) {
            $choice['is_correct'] = (int)$choice['is_correct'];
            $this->save(
                'question_choices',
                ['question_version_id' => $id, 'code' => $choice['code']],
                $choice + ['sort_order' => $index + 1],
            );
        }
        foreach ($sourceRows as $row) {
            $this->save('question_version_sources', ['question_version_id' => $id] + $row, []);
        }
        foreach ($media as $assetId) {
            $this->link('question_version_media', ['question_version_id' => $id, 'media_asset_id' => $assetId]);
        }
        $this->drafts[] = $id;
        $this->targets[$target] = $id;
        if (isset($this->package->data['question_groups'])) {
            // Compare once the plan has resolved each new small question to its shared material.
            $this->pendingMatches[$id] = ['path' => $this->path] + compact('body', 'code', 'target', 'digest');
        }

        return [$target, true];
    }

    /**
     * Apply the revalidated plan and freeze each affected question version for later review.
     *
     * @return array<string,string> Management code/version to stored SHA-256.
     */
    public function apply(): array
    {
        if ($this->counts['errors']) {
            $this->invalid('検証エラーがあります。');
        }
        $ids = [];
        foreach ($this->operations as [$table, $values, $id, $update, $timestamps]) {
            foreach ($values as $field => &$value) {
                if (str_ends_with($field, '_id') && is_int($value) && $value < 0) {
                    $value = $ids[$value];
                }
            }
            unset($value);
            if ($timestamps) {
                $values['modified'] = gmdate('Y-m-d H:i:s');
                if (!$update) {
                    $values['created'] = $values['modified'];
                }
            }
            if ($update) {
                $this->db->update($table, $values, ['id' => $id]);
            } else {
                $this->db->insert($table, $values);
                if ($id < 0) {
                    $ids[$id] = (int)$this->db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
                }
            }
        }
        foreach ($this->drafts as $id) {
            QuestionContent::refresh($this->db, $ids[$id]);
        }
        $hashes = [];
        foreach ($this->targets as $target => $id) {
            $hashes[$target] = (string)$this->db->execute(
                'SELECT LOWER(HEX(content_hash)) FROM question_versions WHERE id=? FOR SHARE',
                [$ids[$id] ?? $id],
            )->fetchColumn(0);
        }

        return $hashes;
    }
}
