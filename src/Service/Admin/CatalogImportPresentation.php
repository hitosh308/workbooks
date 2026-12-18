<?php
declare(strict_types=1);

namespace App\Service\Admin;

use App\Service\MaterialCanonicalUrl;

final class CatalogImportPresentation
{
    /**
     * @var list<array{string,string,?string,array<string,mixed>,array<string,mixed>,?array<string,mixed>}>
     */
    private array $drafts = [];

    /**
     * @var array<string,array{string,array<string,mixed>}>
     */
    private array $materials = [];

    /** Plan display changes on the same snapshot as the catalog masters. */
    public function __construct(
        private readonly PresentationCatalog $catalog,
        private readonly CatalogImportPlan $plan,
        private readonly CatalogImportMaster $master,
    ) {
    }

    /** @param array<string,mixed> $input Validated document. */
    public function build(array $input): void
    {
        if (isset($input['profile'])) {
            $this->item('profile', '/profile', $input['certification_code'], $input['profile']);
        }
        $sections = ['exam_profiles' => 'metrics', 'occurrences' => 'schedule', 'materials' => 'materials'];
        foreach ($sections as $section => $kind) {
            foreach ($input[$section] ?? [] as $i => $fields) {
                $this->item($kind, "/$section/$i", $fields['exam_version_code'] ?? $fields['code'], $fields);
            }
        }
        $this->materialConflicts();
    }

    /** @param array<string,mixed> $fields Validated display fields. */
    private function item(string $kind, string $path, string $identity, array $fields): void
    {
        try {
            $code = $fields['code'] ?? null;
            $cert = $this->master->certification();
            $exam = isset($fields['exam_version_code']) ? $this->master->exam($fields['exam_version_code']) : null;
            unset($fields['code'], $fields['exam_version_code']);
            $group = null;
            $scopes = $editionPaths = [];
            if ($kind === 'materials') {
                [$exam, $fields, $group, $scopes, $editionPaths] = $this->material($path, $cert, $code ?? '', $fields);
            }
            $scope = self::scope($cert, $exam);
            $value = $this->catalog->plan(
                $kind,
                $scope,
                $code,
                $fields,
                lock: $this->plan->lock,
                materialGroup: $group,
                catalogScopes: $scopes,
            );
            $this->plan->observe($value['planHash']);
            $this->describe($kind, $path, $identity, $value, $editionPaths);
            if ($kind === 'materials') {
                $this->materials[$path] = [$identity, $value];
            }
            // A changed association can require a draft even when the master fields are identical.
            if ($value['classification'] !== 'UNCHANGED') {
                $this->drafts[] = [$kind, $path, $code, $scope, $fields, $group];
            }
        } catch (AdminDenied $error) {
            $this->plan->error($path, $kind, $identity, $error->getMessage());
        }
    }

    /**
     * Resolve a material's anchor and supplied additional edition patches.
     *
     * @param array<string,mixed> $cert Candidate certification row.
     * @param array<string,mixed> $fields Validated display fields.
     * @return array{array<string,mixed>,array<string,mixed>,array<string,mixed>,
     *     array<int,array{cert:array<string,mixed>,exam:?array<string,mixed>}>,array<int,string>}
     */
    private function material(string $path, array $cert, string $code, array $fields): array
    {
        $editions = $scopes = $paths = [];
        foreach ($fields['editions'] ?? [] as $i => $edition) {
            try {
                $exam = $this->master->exam($edition['exam_version_code']);
                $id = (int)$exam['id'];
                unset($edition['exam_version_code']);
                $editions[$id] = $edition;
                $scopes[$id] = self::scope($cert, $exam);
                $paths[$id] = "$path/editions/$i";
            } catch (AdminDenied $error) {
                $this->plan->error(
                    "$path/editions/$i",
                    'material_edition',
                    $edition['exam_version_code'],
                    $error->getMessage(),
                );
            }
        }
        $anchor = array_key_first($scopes);
        if ($anchor === null) {
            $matches = $this->plan->rows(
                'SELECT e.code FROM materials m JOIN material_exam_versions l ON l.material_id=m.id
                 JOIN exam_versions e ON e.id=l.exam_version_id WHERE m.code=? AND e.certification_id=?
                 ORDER BY e.id LIMIT 1',
                [$code, $cert['id']],
            );
            if (!$matches) {
                throw new AdminDenied('対象資格の教材に関連する試験版を少なくとも1件指定してください。', 422);
            }
            $exam = $this->master->exam($matches[0]['code']);
            $anchor = (int)$exam['id'];
            $editions[$anchor] = [];
            $scopes[$anchor] = self::scope($cert, $exam);
        }
        if (array_key_exists('type', $fields)) {
            $fields['material_type'] = $fields['type'];
        }
        if (array_key_exists('image_code', $fields) && $fields['image_code'] === null) {
            $fields['clear_legacy_image'] = 1;
        }
        $group = ['editions' => array_diff_key($editions, [$anchor => true]), 'offers' => $fields['offers'] ?? []];
        $fields += $editions[$anchor];
        unset($fields['type'], $fields['editions'], $fields['offers']);

        return [$scopes[$anchor]['exam'] ?? [], $fields, $group, $scopes, $paths];
    }

    /**
     * @param array<string,mixed> $value Existing presentation planner result.
     * @param array<int,string> $editionPaths Array entry keyed by temporary or persisted edition ID.
     */
    private function describe(string $kind, string $path, string $identity, array $value, array $editionPaths): void
    {
        $scope = $value['scope'];
        $material = $kind === 'materials';
        $fields = $value['payload']['fields'];
        $changes = $value['changes'];
        $warnings = $value['warnings'];
        $impact = array_values(array_map(self::materialImpact(...), $value['impact']));
        if (!$material) {
            $impact = [self::displayScope($scope)];
        }
        if (
            $material && $value['classification'] === 'UPDATE' && ($changes || $value['offerChanges'])
            && count($impact) > 1
        ) {
            $warnings[] = '共用する資格・試験版にも承認後の変更が反映されます。';
        }
        if ($material) {
            unset($fields['sort_order'], $fields['learning_purpose']);
            $fields['type'] = $fields['material_type'];
            unset($fields['material_type']);
            if (isset($changes['material_type'])) {
                $changes['type'] = $changes['material_type'];
                unset($changes['material_type']);
            }
        }
        $new = $value['targetId'] === null;
        // Keep seller and edition changes on their own JSON paths and count each planned row once.
        $before = $new ? null : array_map(static fn(array $diff): mixed => $diff[0], $changes);
        $after = $new ? $fields + ['status' => 'DRAFT']
            : array_map(static fn(array $diff): mixed => $diff[1], $changes);
        $name = $fields['title'] ?? $scope['exam']['name'] ?? $scope['cert']['name'];
        $code = $kind === 'schedule' ? $scope['exam']['code'] . '/' . $identity : $identity;
        $holds = $value['holds'];
        if ($value['classification'] !== 'UNCHANGED') {
            $holds[] = '公開には表示情報の下書きの承認が必要です。';
            if ($scope['cert']['status'] !== 'PUBLISHED' || ($scope['exam']['status'] ?? 'PUBLISHED') !== 'PUBLISHED') {
                $holds[] = '対象資格・試験版の公開までは、その画面に表示されません。';
            }
        }
        if ($value['requiresRepublish']) {
            $holds[] = '公開停止中の情報の再公開には明示確認が必要です。';
        }
        $this->plan->detail($path, $kind, $code, $name, 'DRAFT', $before, $after, $impact, $warnings, $holds);
        foreach ($editionPaths as $id => $pointer) {
            $row = $value['editions'][$id];
            $target = self::materialImpact($row['scope']);
            $this->plan->detail(
                $pointer,
                'material_edition',
                $identity . '/' . $target['exam_version_code'],
                $target['exam_version_name'],
                'DRAFT',
                $row['before'],
                $row['after'],
                [$target],
                holds: $row['changed'] ? ['公開には教材明細の承認が必要です。'] : [],
            );
        }
        foreach ($value['offerDetails'] as $i => $row) {
            $before = $row['before'];
            $after = $row['after'];
            $after['status'] = $before['status'] ?? 'DRAFT';
            $this->plan->detail(
                "$path/offers/$i",
                'material_offer',
                $after['affiliate_url'],
                $after['provider'],
                'DRAFT',
                $before,
                $after,
                $impact,
                holds: $row['changed'] ? $holds : [],
            );
        }
    }

    /** Compare normalized provider IDs and seller URLs across material drafts in the same document. */
    private function materialConflicts(): void
    {
        $providers = $urls = $offers = [];
        foreach ($this->materials as $path => [$code, $value]) {
            $data = $value['data'];
            if ($data['provider_item_key'] !== null) {
                $key = $data['material_type'] . ':' . $data['provider_item_key'];
                if (isset($providers[$key])) {
                    $this->plan->error($path, 'materials', $code, '同じ配信元IDを別の教材コードで登録できません。');
                }
                $providers[$key] = true;
            }
            $urls[$path] = [$code, $data['canonical_url']];
            foreach ($value['offerDetails'] as $i => $offer) {
                if ($offer['changed']) {
                    $offers[$path]["$path/offers/$i"] = $offer['after']['affiliate_url'];
                }
            }
        }
        foreach ($urls as $path => [$code, $canonical]) {
            if ($canonical === null) {
                continue;
            }
            foreach ($offers as $offerPath => $links) {
                foreach ($links as $url) {
                    if ($offerPath !== $path && MaterialCanonicalUrl::matchesOffer($canonical, $url)) {
                        $this->plan->error($path, 'materials', $code, '別の教材で指定された販売先URLは正規URLに使えません。');
                        continue 3;
                    }
                }
            }
        }
        $this->checkRegisteredCanonicalUrls($offers);
    }

    /** @param array<string,array<string,string>> $offers Updated affiliate URLs keyed by the input paths. */
    private function checkRegisteredCanonicalUrls(array $offers): void
    {
        $origins = [];
        foreach ($offers as $links) {
            foreach ($links as $path => $url) {
                $origin = 'https://' . strtolower(rtrim((string)parse_url($url, PHP_URL_HOST), '.'));
                $origins[$origin][$path] = $url;
            }
        }
        if (!$origins) {
            return;
        }
        $params = implode(',', array_fill(0, count($origins), '?'));
        $rows = $this->plan->rows(
            "SELECT code,canonical_url,TRIM(TRAILING '.' FROM SUBSTRING_INDEX(canonical_url,'/',3)) AS origin
             FROM materials WHERE TRIM(TRAILING '.' FROM SUBSTRING_INDEX(canonical_url,'/',3)) IN ($params)
             ORDER BY id",
            array_keys($origins),
        );
        foreach ($rows as $row) {
            foreach ($origins[strtolower($row['origin'])] ?? [] as $path => $url) {
                $ownerPath = substr($path, 0, (int)strrpos($path, '/offers/'));
                if (
                    $row['code'] !== $this->materials[$ownerPath][0]
                    && MaterialCanonicalUrl::matchesOffer($row['canonical_url'], $url)
                ) {
                    $this->plan->error($path, 'material_offer', $url, '登録済み教材 ' . $row['code'] . ' の正規URLです。');
                }
            }
        }
    }

    /**
     * Persist drafts with real edition IDs and the post-master snapshot expected by individual approval.
     *
     * @param array<int,int> $ids Allocated master IDs.
     * @return list<int>
     */
    public function apply(int $batch, int $cert, array $ids): array
    {
        $draftIds = [];
        foreach ($this->drafts as [$kind, , $code, $scope, $fields, $group]) {
            $id = (int)($scope['exam']['id'] ?? 0);
            $anchor = $this->catalog->scope($kind, $cert, $ids[$id] ?? $id, true);
            if ($group !== null) {
                $real = [];
                foreach ($group['editions'] as $editionId => $values) {
                    $real[$ids[$editionId] ?? $editionId] = $values;
                }
                $group['editions'] = $real;
            }
            $plan = $this->catalog->plan(
                $kind,
                $anchor,
                $code,
                $fields,
                lock: true,
                materialGroup: $group,
                catalogScopes: [],
            );
            $draftIds[] = $this->catalog->insertDraft($batch, $plan);
        }

        return $draftIds;
    }

    /**
     * @param array<string,mixed> $cert Candidate certification.
     * @param array<string,mixed>|null $exam Candidate edition.
     * @return array{cert:array<string,mixed>,exam:?array<string,mixed>}
     */
    private static function scope(array $cert, ?array $exam): array
    {
        $keys = array_flip(['id', 'code', 'name', 'status']);
        $examKeys = $keys + ['valid_from' => true, 'valid_to' => true];

        return [
            'cert' => array_intersect_key($cert, $keys),
            'exam' => $exam === null ? null : array_intersect_key($exam, $examKeys),
        ];
    }

    /**
     * @param array<string,mixed> $scope Presentation planner scope.
     * @return array<string,mixed>
     */
    private static function displayScope(array $scope): array
    {
        return ['certification_code' => $scope['cert']['code'], 'certification_name' => $scope['cert']['name'],
            'certification_status' => $scope['cert']['status'], 'exam_version_code' => $scope['exam']['code'] ?? null,
            'exam_version_name' => $scope['exam']['name'] ?? null,
            'exam_version_status' => $scope['exam']['status'] ?? null,
        ];
    }

    /**
     * @param array<string,mixed> $row Edition sharing snapshot.
     * @return array<string,mixed>
     */
    private static function materialImpact(array $row): array
    {
        return ['certification_code' => $row['cert_code'], 'certification_name' => $row['cert_name'],
            'certification_status' => $row['cert_status'], 'exam_version_code' => $row['exam_code'],
            'exam_version_name' => $row['exam_name'], 'exam_version_status' => $row['exam_status']];
    }
}
