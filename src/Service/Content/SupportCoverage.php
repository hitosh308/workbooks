<?php
declare(strict_types=1);

namespace App\Service\Content;

use Cake\Database\Connection;

/**
 * Count identities within each scope using the transaction owned by SupportSnapshot.
 *
 * @phpstan-type Counts array{
 *   logical_questions:int,versions:int,inclusions:int,active_inclusions:int,published_active_inclusions:int,
 *   questions_by_status:array<string,int>,versions_by_status:array<string,int>,inclusions_by_status:array<string,int>
 * }
 * @phpstan-type Group array{
 *   scope:array<string,mixed>,questions:array<string,string>,versions:array<string,string>,
 *   inclusions:array<string,string>,published:array<string,true>
 * }
 */
final class SupportCoverage
{
    // Dimension rows include empty masters and configured domain/knowledge assignments.
    private const SCOPES = [
        'certifications' => ['certification'],
        'exam_versions' => ['certification', 'exam'],
        'exam_domains' => ['certification', 'exam', 'domain'],
        'knowledge_items' => ['knowledge'],
        'exam_knowledge' => ['certification', 'exam', 'knowledge'],
        'domain_knowledge' => ['certification', 'exam', 'domain', 'knowledge'],
    ];

    /**
     * @var array<string,Group>
     */
    private array $groups = [];

    /** @return array<string,mixed>&array{totals:Counts} */
    public static function collect(Connection $db): array
    {
        $coverage = new self();
        $coverage->record('totals', [], []);
        $coverage->masters($db);
        $questions = $coverage->inventory($db);
        $coverage->inclusions($db);

        $result = array_fill_keys(array_keys(self::SCOPES), []);
        ksort($coverage->groups, SORT_STRING);
        foreach ($coverage->groups as $key => $group) {
            if ($key === 'totals') {
                continue;
            }
            [$scope] = explode(':', $key, 2);
            $result[$scope][] = $group['scope'] + $coverage->counts($group);
        }

        return [
            'format' => 'coverage-1',
            'totals' => $coverage->counts($coverage->groups['totals']),
            'question_states' => $questions,
        ] + $result;
    }

    /** Use only management codes and workflow statuses in the output. */
    private function masters(Connection $db): void
    {
        $queries = [
            'certifications' => 'SELECT code AS certification,status FROM certifications',
            'exam_versions' => 'SELECT c.code AS certification,e.code AS exam,e.status FROM exam_versions e
                JOIN certifications c ON c.id=e.certification_id',
            'exam_domains' => 'SELECT c.code AS certification,e.code AS exam,d.code AS domain,d.status
                FROM exam_domains d JOIN exam_versions e ON e.id=d.exam_version_id
                JOIN certifications c ON c.id=e.certification_id',
            'knowledge_items' => 'SELECT code AS knowledge,status FROM knowledge_items',
            'domain_knowledge' => 'SELECT c.code AS certification,e.code AS exam,d.code AS domain,k.code AS knowledge
                FROM exam_domain_knowledge_items r JOIN exam_domains d ON d.id=r.exam_domain_id
                JOIN exam_versions e ON e.id=d.exam_version_id JOIN certifications c ON c.id=e.certification_id
                JOIN knowledge_items k ON k.id=r.knowledge_item_id',
        ];
        foreach ($queries as $scope => $sql) {
            $rows = $db->execute($sql);
            while ($row = $rows->fetch('assoc')) {
                $this->record($scope, $row, []);
                if ($scope === 'domain_knowledge') {
                    $this->record('exam_knowledge', $row, []);
                }
            }
        }
    }

    /**
     * Include unassigned versions and logical questions without any version in the inventory.
     *
     * @return list<array<string,mixed>> Publication flags by management code and version.
     */
    private function inventory(Connection $db): array
    {
        $rows = $db->execute('SELECT q.id AS question_id,q.code AS question,q.status AS question_status,
            v.id AS version_id,v.status AS version_status,v.version_no,v.content_hidden,
            (v.score_invalidated_at IS NOT NULL) AS invalidated,
            c.code AS certification,k.code AS knowledge
            FROM questions q JOIN certifications c ON c.id=q.certification_id
            LEFT JOIN question_versions v ON v.question_id=q.id
            LEFT JOIN knowledge_items k ON k.id=v.knowledge_item_id ORDER BY q.id,v.version_no');
        $questions = [];
        while ($row = $rows->fetch('assoc')) {
            $code = 'q' . $row['question_id'];
            $questions[$code] ??= [
                'certification' => $row['certification'],
                'question' => $row['question'],
                'status' => $row['question_status'],
                'versions' => [],
            ];
            if ($row['version_id'] !== null) {
                $questions[$code]['versions'][] = [
                    'version_no' => (int)$row['version_no'],
                    'content_hidden' => (bool)$row['content_hidden'],
                    'score_invalidated' => (bool)$row['invalidated'],
                ];
            }
            $this->record('totals', [], $row);
            $this->record('certifications', $row, $row);
            if ($row['knowledge'] !== null) {
                $this->record('knowledge_items', $row, $row);
            }
        }

        return array_values($questions);
    }

    /** A link to several domains still denotes one inclusion outside the domain scopes. */
    private function inclusions(Connection $db): void
    {
        $rows = $db->execute("SELECT c.code AS certification,e.code AS exam,d.code AS domain,k.code AS knowledge,
            q.id AS question_id,q.status AS question_status,v.id AS version_id,v.status AS version_status,
            r.id AS inclusion_id,r.status AS inclusion_status,d.status AS domain_status,
            (r.status='ACTIVE' AND c.status='PUBLISHED' AND e.status='PUBLISHED'
                AND q.certification_id=c.id AND q.status='PUBLISHED' AND v.status='PUBLISHED'
                AND v.content_hidden=0 AND v.score_invalidated_at IS NULL) AS published_active
            FROM exam_questions r JOIN exam_versions e ON e.id=r.exam_version_id
            JOIN certifications c ON c.id=e.certification_id JOIN questions q ON q.id=r.question_id
            JOIN question_versions v ON v.id=r.question_version_id JOIN knowledge_items k ON k.id=v.knowledge_item_id
            LEFT JOIN exam_question_domains l ON l.exam_question_id=r.id
            LEFT JOIN exam_domains d ON d.id=l.exam_domain_id AND d.exam_version_id=e.id");
        while ($row = $rows->fetch('assoc')) {
            $public = (bool)$row['published_active'];
            $this->record('totals', [], $row, $public, false);
            $this->record('certifications', $row, $row, $public, false);
            $this->record('knowledge_items', $row, $row, $public, false);
            $this->record('exam_versions', $row, $row, $public);
            $this->record('exam_knowledge', $row, $row, $public);
            if ($row['domain'] !== null) {
                $domainPublic = $public && $row['domain_status'] === 'PUBLISHED';
                $this->record('exam_domains', $row, $row, $domainPublic);
                $this->record('domain_knowledge', $row, $row, $domainPublic);
            }
        }
    }

    /**
     * Keep sets keyed by physical identity until counting so duplicates across domains or exams do not inflate inventory.
     *
     * @param array<string,mixed> $codes Scope codes and optional master status.
     * @param array<string,mixed> $row Question, version and inclusion identities and statuses.
     */
    private function record(string $scope, array $codes, array $row, bool $public = false, bool $inventory = true): void
    {
        $identity = array_intersect_key($codes, array_flip(self::SCOPES[$scope] ?? []));
        ksort($identity, SORT_STRING);
        $key = $scope === 'totals' ? 'totals' : $scope . ':' . json_encode($identity, JSON_THROW_ON_ERROR);
        $this->groups[$key] ??= [
            'scope' => $identity, 'questions' => [], 'versions' => [], 'inclusions' => [], 'published' => [],
        ];
        $group =& $this->groups[$key];
        if (isset($codes['status'])) {
            $group['scope']['status'] = $codes['status'];
        }
        if ($inventory && isset($row['question_id'])) {
            $group['questions']['q' . $row['question_id']] = (string)$row['question_status'];
        }
        if ($inventory && isset($row['version_id'])) {
            $group['versions']['v' . $row['version_id']] = (string)$row['version_status'];
        }
        if (isset($row['inclusion_id'])) {
            $inclusion = 'i' . $row['inclusion_id'];
            $group['inclusions'][$inclusion] = (string)$row['inclusion_status'];
            if ($public) {
                $group['published'][$inclusion] = true;
            }
        }
    }

    /**
     * @param Group $group Stored identity sets.
     * @return Counts
     */
    private function counts(array $group): array
    {
        $questionStatuses = array_count_values($group['questions']);
        $versionStatuses = array_count_values($group['versions']);
        $inclusionStatuses = array_count_values($group['inclusions']);
        ksort($questionStatuses, SORT_STRING);
        ksort($versionStatuses, SORT_STRING);
        ksort($inclusionStatuses, SORT_STRING);

        return [
            'logical_questions' => count($group['questions']),
            'versions' => count($group['versions']),
            'inclusions' => count($group['inclusions']),
            'active_inclusions' => $inclusionStatuses['ACTIVE'] ?? 0,
            'published_active_inclusions' => count($group['published']),
            'questions_by_status' => $questionStatuses,
            'versions_by_status' => $versionStatuses,
            'inclusions_by_status' => $inclusionStatuses,
        ];
    }
}
