<?php
declare(strict_types=1);

namespace App\Service;

use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;

final class CertificationCatalog
{
    public const UNKNOWN = 'UNKNOWN';
    public const DIFFICULTIES = [1 => '1：入門', 2 => '2：初級', 3 => '3：中級', 4 => '4：上級', 5 => '5：最上級'];

    /**
     * Use the application table locator.
     *
     * @param \Cake\ORM\Locator\LocatorInterface $tables Application table locator.
     */
    public function __construct(private LocatorInterface $tables)
    {
    }

    /**
     * Return published categories indexed by ID.
     *
     * @return array<int, array{id: int, parent_id: int|null, code: string, name: string, icon_key: string|null}>
     */
    public function categories(): array
    {
        $rows = $this->table('Categories')->find()
            ->select(['id', 'parent_id', 'code', 'name', 'icon_key'])
            ->where(['status' => 'PUBLISHED'])
            ->orderBy(['sort_order' => 'ASC', 'id' => 'ASC'])
            ->disableHydration()
            ->all();

        /** @var array<int, array{id: int, parent_id: int|null, code: string, name: string, icon_key: string|null}> $indexed */
        $indexed = array_column(iterator_to_array($rows), null, 'id');

        return $indexed;
    }

    /**
     * Find a root and its descendants while detecting cycles.
     *
     * @param array<int, array{id: int, parent_id: int|null, name: string, code?: string, count?: int}> $tree Category or domain rows by ID.
     * @param int $root Root ID.
     * @return list<int>
     */
    public static function descendants(array $tree, int $root): array
    {
        $children = [];
        foreach ($tree as $node) {
            $children[$node['parent_id']][] = (int)$node['id'];
        }

        $visited = [];
        $pending = [$root];
        while ($pending) {
            $id = array_pop($pending);
            if (!isset($visited[$id])) {
                $visited[$id] = true;
                array_push($pending, ...($children[$id] ?? []));
            }
        }

        return array_keys($visited);
    }

    /**
     * Select only certification fields used by the catalog.
     *
     * @return \Cake\ORM\Query\SelectQuery<array<string, mixed>>
     */
    public function certifications(): SelectQuery
    {
        return $this->table('Certifications')->find()
            ->select(['id', 'code', 'name', 'description', 'organization', 'official_url', 'status',
                'default_exam_version_id'])
            ->disableHydration();
    }

    /**
     * Build the discovery query for published certifications.
     *
     * @param string $keyword Normalized search text.
     * @param list<int> $categoryIds Allowed category IDs.
     * @param bool $rank Whether to calculate relevance order.
     * @param list<string> $qualifications Selected certification types.
     * @param list<string> $difficulties Selected difficulty levels.
     * @return \Cake\ORM\Query\SelectQuery<array<string, mixed>>
     */
    public function listing(
        string $keyword,
        array $categoryIds,
        bool $rank = true,
        array $qualifications = [],
        array $difficulties = [],
    ): SelectQuery {
        $query = $this->certifications()->where(['Certifications.status' => 'PUBLISHED']);
        if ($categoryIds) {
            $members = $this->table('CertificationCategories')->find()
                ->select(['certification_id'])->where(['category_id IN' => $categoryIds]);
            $query->where(['Certifications.id IN' => $members]);
        }
        if ($qualifications) {
            $query->leftJoin(
                ['cp' => 'certification_profiles'],
                "cp.certification_id = Certifications.id AND cp.status = 'PUBLISHED'",
            );
            $this->filterProfile($query, 'cp.category', $qualifications, 'string');
        }
        if ($difficulties) {
            $query->leftJoin(
                ['standard' => 'exam_versions'],
                'standard.id = Certifications.default_exam_version_id'
                . " AND standard.certification_id = Certifications.id AND standard.status = 'PUBLISHED'",
            )->leftJoin(
                ['evp' => 'exam_version_profiles'],
                "evp.exam_version_id = standard.id AND evp.status = 'PUBLISHED'",
            );
            $this->filterProfile($query, 'evp.difficulty_level', $difficulties, 'integer');
        }

        if ($keyword !== '') {
            $name = SearchText::mysqlName();
            $aliases = 'SELECT 1 FROM certification_aliases a WHERE a.certification_id = Certifications.id';
            foreach (array_unique(explode(' ', $keyword)) as $index => $term) {
                $binding = ':term' . $index;
                $query->where("($name LIKE $binding ESCAPE '!' OR EXISTS ($aliases"
                    . " AND a.normalized_alias LIKE {$binding}alias ESCAPE '!'))")
                    ->bind($binding, '%' . SearchText::like($term) . '%', 'string')
                    ->bind($binding . 'alias', '%' . SearchText::like($term) . '%', 'string');
            }

            if ($rank) {
                $query->orderByAsc($query->expr(
                    "CASE WHEN $name = :title_exact THEN 0"
                    . " WHEN EXISTS ($aliases AND a.normalized_alias = :alias_exact) THEN 1"
                    . " WHEN $name LIKE :title_prefix ESCAPE '!'"
                    . " OR EXISTS ($aliases AND a.normalized_alias LIKE :alias_prefix ESCAPE '!') THEN 2 ELSE 3 END",
                ));
                $query->bind(':title_exact', $keyword, 'string')->bind(':alias_exact', $keyword, 'string')
                    ->bind(':title_prefix', SearchText::like($keyword) . '%', 'string')
                    ->bind(':alias_prefix', SearchText::like($keyword) . '%', 'string');
            }
        }

        return $query->orderBy(['Certifications.name' => 'ASC', 'Certifications.code' => 'ASC']);
    }

    /**
     * Include missing or unpublished values only when 未確認 is selected.
     * The profile joins are one-to-one, so the count and page keep one row per certification.
     *
     * @param \Cake\ORM\Query\SelectQuery<array<string, mixed>> $query Listing query.
     * @param string $column Qualified profile column.
     * @param list<string> $values Selected values.
     * @param string $type Database type.
     */
    private function filterProfile(SelectQuery $query, string $column, array $values, string $type): void
    {
        $known = array_values(array_diff($values, [self::UNKNOWN]));
        $conditions = $known ? [$column . ' IN' => $known] : [];
        if (in_array(self::UNKNOWN, $values, true)) {
            $conditions[$column . ' IS'] = null;
        }
        $query->where(['OR' => $conditions], [$column => $type]);
    }

    /**
     * Load category IDs for a batch of certifications.
     *
     * @param list<int> $certificationIds Selected certification IDs.
     * @return array<int, list<int>>
     */
    public function memberships(array $certificationIds): array
    {
        if (!$certificationIds) {
            return [];
        }

        $rows = $this->table('CertificationCategories')->find()
            ->select(['certification_id', 'category_id'])
            ->where(['certification_id IN' => $certificationIds])
            ->disableHydration()
            ->all();
        $result = [];
        foreach ($rows as $row) {
            $result[$row['certification_id']][] = $row['category_id'];
        }

        return $result;
    }

    /**
     * Load public or suspended versions for a batch of certifications.
     *
     * @param list<int> $certificationIds Selected certification IDs.
     * @param bool $includeStopped Whether suspended editions are visible.
     * @return array<int, array{id: int, certification_id: int, code: string, name: string, valid_from: \Cake\I18n\Date|null, valid_to: \Cake\I18n\Date|null, status: string, test_enabled: bool}>
     */
    public function versions(array $certificationIds, bool $includeStopped = false): array
    {
        if (!$certificationIds) {
            return [];
        }

        $rows = $this->table('ExamVersions')->find()
            ->select(['id', 'certification_id', 'code', 'name', 'valid_from', 'valid_to', 'status', 'test_enabled'])
            ->where([
                'certification_id IN' => $certificationIds,
                'status IN' => $includeStopped ? ['PUBLISHED', 'SUSPENDED'] : ['PUBLISHED'],
            ])
            ->orderBy(['valid_from' => 'DESC', 'id' => 'DESC'])
            ->disableHydration()
            ->all();

        /** @var array<int, array{id: int, certification_id: int, code: string, name: string, valid_from: \Cake\I18n\Date|null, valid_to: \Cake\I18n\Date|null, status: string, test_enabled: bool}> $indexed */
        $indexed = array_column(iterator_to_array($rows), null, 'id');

        return $indexed;
    }

    /**
     * Load aliases grouped by certification for the selected page.
     *
     * @param list<int> $certificationIds Selected certification IDs.
     * @return array<int, list<string>>
     */
    public function aliases(array $certificationIds): array
    {
        if (!$certificationIds) {
            return [];
        }

        $rows = $this->table('CertificationAliases')->find()
            ->select(['certification_id', 'alias'])
            ->where(['certification_id IN' => $certificationIds])
            ->orderByAsc('id')->disableHydration()->all();
        $result = [];
        foreach ($rows as $row) {
            $result[$row['certification_id']][] = $row['alias'];
        }

        return $result;
    }

    /**
     * Resolve a catalog table used through CakePHP ORM.
     *
     * @param string $alias CakePHP table alias.
     * @return \Cake\ORM\Table
     */
    private function table(string $alias): Table
    {
        return $this->tables->get($alias, ['allowFallbackClass' => true]);
    }

    /**
     * Count distinct active questions per domain, including descendants.
     *
     * @param int $versionId Exam version ID.
     * @return array<int, array{id: int, parent_id: int|null, name: string, count: int}>
     */
    public function domains(int $versionId): array
    {
        $rows = $this->table('ExamDomains')->find()
            ->select(['id', 'parent_id', 'name'])
            ->where(['exam_version_id' => $versionId, 'status' => 'PUBLISHED'])
            ->orderBy(['sort_order' => 'ASC', 'id' => 'ASC'])
            ->disableHydration()
            ->all();
        /** @var array<int, array{id: int, parent_id: int|null, name: string, count?: int}> $tree */
        $tree = array_column(iterator_to_array($rows), null, 'id');
        $public = new PublicQuestions($this->tables);
        $questions = $public->forVersions([$versionId])
            ->innerJoin(['d' => 'exam_question_domains'], 'd.exam_question_id = ExamQuestions.id')
            ->select([
                'domain_id' => 'd.exam_domain_id', 'question_id' => 'ExamQuestions.question_id',
                'version' => 'ExamQuestions.question_version_id',
            ]);
        $byDomain = [];
        foreach ($public->readyRows($questions) as $row) {
            $byDomain[$row['domain_id']][] = $row['question_id'];
        }

        foreach ($tree as $id => &$domain) {
            $ids = self::descendants($tree, (int)$id);
            $matches = array_intersect_key($byDomain, array_flip($ids));
            $domain['count'] = count(array_unique(array_merge([], ...array_values($matches))));
        }
        unset($domain);

        /** @var array<int, array{id: int, parent_id: int|null, name: string, count: int}> $tree */
        return $tree;
    }
}
