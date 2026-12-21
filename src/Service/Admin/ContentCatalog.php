<?php
declare(strict_types=1);

namespace App\Service\Admin;

use App\Service\PublicQuestions;
use App\Service\Question\QuestionGroups;
use App\Service\Question\QuestionMarkdown;
use App\Service\Question\QuestionMedia;
use Cake\Database\Connection;
use Cake\Http\Response;
use Cake\ORM\Locator\LocatorInterface;

final class ContentCatalog
{
    public const SCREENS = [
        'certifications' => '資格管理', 'exam-versions' => '試験版管理', 'questions' => '問題管理',
    ];
    public const CERTIFICATION_TABS = [
        'basic' => '基本情報', 'exam' => '試験情報', 'materials' => '教材', 'publication' => '公開・承認',
    ];
    public const EXAM_VERSION_TABS = [
        'basic' => '基本情報', 'scope' => '出題範囲', 'practice' => '演習設定', 'publication' => '公開管理',
    ];
    public const EXAM_VERSION_STATUSES = ['DRAFT', 'PUBLISHED', 'SUSPENDED'];
    private const TREE_PAGE_SIZE = 50;

    /** Use the same connection as the administrator session. */
    public function __construct(private Connection $db, private LocatorInterface $tables)
    {
    }

    /**
     * Search administered objects, including unpublished content.
     *
     * @return list<array<string,mixed>>
     */
    public function searchCertifications(string $text, int $offset): array
    {
        $rows = $this->db->execute(
            "SELECT c.id,c.id AS cert,c.name,c.code,c.status,
                (SELECT COUNT(*) FROM exam_versions e WHERE e.certification_id=c.id) AS exams,
                (SELECT COUNT(DISTINCT i.question_id) FROM exam_versions e JOIN exam_questions i
                 ON i.exam_version_id=e.id
                 JOIN questions q ON q.id=i.question_id AND q.certification_id=c.id
                 WHERE e.certification_id=c.id AND i.status='ACTIVE') AS included FROM certifications c
            WHERE LOCATE(?,CONCAT_WS(' ',c.code,c.name,c.status))>0 ORDER BY id LIMIT 51 OFFSET $offset",
            [$text],
        )->fetchAll('assoc');

        return array_values($rows);
    }

    /** @return array<int, array<string,mixed>> Editions for the certification detail selector. */
    public function certificationExams(int $cert): array
    {
        return array_column($this->db->execute(
            'SELECT id,code,name,status,valid_from,valid_to,test_enabled,default_test_count
             FROM exam_versions WHERE certification_id=? ORDER BY valid_from DESC,id DESC',
            [$cert],
        )->fetchAll('assoc'), null, 'id');
    }

    /**
     * Page the matching certifications first, then load only the requested exam-version page.
     *
     * @param string $text Validated keyword.
     * @param int $page Certification page.
     * @param int|null $expanded Explicit certification ID, 0 to close, null to allow automatic expansion.
     * @param int $examPage Exam-version page.
     * @param list<string> $statuses Validated statuses, empty for no restriction.
     * @return array<string,mixed>
     */
    public function examVersionTree(
        string $text,
        int $page,
        ?int $expanded,
        int $examPage,
        array $statuses = [],
    ): array {
        $filtered = $text !== '' || $statuses !== [];
        $certMatch = $text === '' ? '1' : '(LOCATE(?,c.name)>0 OR LOCATE(?,c.code)>0)';
        // Keep the legacy combined search, including phrases that span its fields.
        $examMatch = $text === '' ? '1' : "(
            LOCATE(?,CONCAT_WS(' ',e.code,e.name,c.name,e.status))>0
            OR LOCATE(?,CASE e.status WHEN 'PUBLISHED' THEN '公開中' WHEN 'DRAFT' THEN '下書き 非公開'
                WHEN 'SUSPENDED' THEN '停止中' ELSE '' END)>0
        )";
        $statusMatch = $statuses === [] ? '1' : 'e.status IN (' .
            implode(',', array_fill(0, count($statuses), '?')) . ')';
        $match = "$statusMatch AND ($certMatch OR $examMatch)";
        $keywordParams = $text === '' ? [] : [$text, $text];
        $matchParams = [...$statuses, ...$keywordParams, ...$keywordParams];
        $params = [...$keywordParams, ...$matchParams];
        $grouped = "SELECT c.id,c.name,c.code,c.status,$certMatch AS certification_match,
            COUNT(e.id) AS total_exams,COUNT(CASE WHEN $match THEN e.id END) AS matching_exams
            FROM certifications c LEFT JOIN exam_versions e ON e.certification_id=c.id
            GROUP BY c.id";
        $visible = $statuses === [] ? '(certification_match OR matching_exams>0)' : 'matching_exams>0';
        $totals = $this->db->execute("SELECT COUNT(CASE WHEN $visible THEN 1 END) AS certification_count,
            COALESCE(SUM(matching_exams),0) AS exam_count,COUNT(*) AS total_certifications,
            COALESCE(SUM(total_exams),0) AS total_exams FROM ($grouped) grouped", $params)->fetch('assoc');
        $certificationCount = (int)($totals['certification_count'] ?? 0);
        $examCount = (int)($totals['exam_count'] ?? 0);
        $totalCertifications = (int)($totals['total_certifications'] ?? 0);
        $totalExams = (int)($totals['total_exams'] ?? 0);
        $pageCount = max(1, (int)ceil($certificationCount / self::TREE_PAGE_SIZE));
        $page = min($page, $pageCount);
        $limit = self::TREE_PAGE_SIZE;
        $offset = ($page - 1) * $limit;
        $certifications = $certificationCount === 0 ? [] : $this->db->execute(
            "SELECT id,name,code,status,total_exams,matching_exams FROM ($grouped) grouped
            WHERE $visible ORDER BY name,id LIMIT $limit OFFSET $offset",
            $params,
        )->fetchAll('assoc');

        $selected = array_column($certifications, null, 'id')[$expanded ?? 0] ?? null;
        if ($selected === null && $expanded !== 0 && $filtered && $certificationCount === 1) {
            $selected = $certifications[0];
            $examPage = 1;
        }
        $expanded = $selected === null ? null : (int)$selected['id'];
        $examPageCount = max(1, (int)ceil((int)($selected['matching_exams'] ?? 0) / $limit));
        $examPage = $selected === null ? 1 : min($examPage, $examPageCount);
        $exams = [];
        if ($expanded !== null && (int)$selected['matching_exams'] > 0) {
            $exams = $this->examVersionPage($match, [$expanded, ...$matchParams], ($examPage - 1) * $limit);
        }

        return compact(
            'certifications',
            'certificationCount',
            'examCount',
            'totalCertifications',
            'totalExams',
            'filtered',
            'page',
            'pageCount',
            'expanded',
            'examPage',
            'examPageCount',
            'exams',
        );
    }

    /**
     * @param string $condition Internally constructed match expression.
     * @param list<int|string> $params Certification ID followed by match parameters.
     * @return list<array<string,mixed>>
     */
    private function examVersionPage(string $condition, array $params, int $offset): array
    {
        $limit = self::TREE_PAGE_SIZE;
        $rows = $this->db->execute(
            "SELECT e.id,e.certification_id AS cert,e.name,e.code,e.status,
            e.test_enabled,e.default_test_count,c.default_exam_version_id
            FROM exam_versions e JOIN certifications c ON c.id=e.certification_id
            WHERE e.certification_id=? AND $condition ORDER BY e.name DESC,e.id LIMIT $limit OFFSET $offset",
            $params,
        )->fetchAll('assoc');
        $ids = array_map('intval', array_column($rows, 'id'));
        $counts = $this->examQuestionCounts((int)$params[0], $ids);
        foreach ($rows as &$row) {
            $row += $counts[$row['id']];
        }

        return array_values($rows);
    }

    /**
     * Count active inclusions and questions that pass the existing public practice checks.
     *
     * @param int $cert Certification ID.
     * @param list<int> $ids Exam version IDs belonging to the certification.
     * @return array<int,array{included:int,available:int}>
     */
    public function examQuestionCounts(int $cert, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $included = $this->db->execute(
            "SELECT i.exam_version_id,COUNT(*) AS total
            FROM exam_questions i JOIN questions q ON q.id=i.question_id
            WHERE q.certification_id=? AND i.status='ACTIVE' AND i.exam_version_id IN ($placeholders)
            GROUP BY i.exam_version_id",
            [$cert, ...$ids],
        )->fetchAll('assoc');
        $included = array_column($included, 'total', 'exam_version_id');
        $available = (new PublicQuestions($this->tables))->counts($ids);
        $counts = [];
        foreach ($ids as $id) {
            $counts[$id] = ['included' => (int)($included[$id] ?? 0), 'available' => $available[$id] ?? 0];
        }

        return $counts;
    }

    /**
     * Re-read the complete form context with current InnoDB reads before any write.
     *
     * @return array<string,mixed>
     */
    public function detail(string $screen, int $cert, int $id, bool $lock = false): array
    {
        $suffix = $lock ? ' FOR UPDATE' : '';
        $read = fn(string $sql, array $params): array => $this->db->execute($sql . $suffix, $params)->fetchAll('assoc');
        $certification = $read('SELECT * FROM certifications WHERE id=?', [$cert])[0] ?? null;
        if (!$certification || ($screen === 'certifications' && $cert !== $id)) {
            throw new AdminDenied('対象の資格を確認してください。', 404);
        }
        $data = ['certification' => $certification];
        if ($screen === 'exam-versions') {
            $data['exam'] = $read('SELECT * FROM exam_versions WHERE certification_id=? AND id=?', [$cert, $id])[0]
                ?? throw new AdminDenied('対象の試験版を確認してください。', 404);
            $data['materials'] = array_column($read('SELECT m.*,a.learning_purpose,a.sort_order
                FROM materials m JOIN material_exam_versions a ON a.material_id=m.id
                WHERE a.exam_version_id=? ORDER BY a.sort_order,m.id', [$id]), null, 'id');
            $data['links'] = array_column($read('SELECT l.* FROM material_links l JOIN material_exam_versions a
                ON a.material_id=l.material_id WHERE a.exam_version_id=?
                ORDER BY l.sort_order,l.id', [$id]), null, 'id');
            $data['domains'] = $read('SELECT d.id,d.parent_id,d.name,d.code,d.status,k.name AS knowledge
                FROM exam_domains d
                LEFT JOIN exam_domain_knowledge_items map ON map.exam_domain_id=d.id
                LEFT JOIN knowledge_items k ON k.id=map.knowledge_item_id
                WHERE d.exam_version_id=? ORDER BY d.sort_order,d.id,k.id', [$id]);
            $data['sources'] = $read('SELECT s.title,s.url,r.reference_location,r.purpose,r.exam_domain_id
                FROM exam_version_sources r JOIN sources s ON s.id=r.source_id
                WHERE r.exam_version_id=? ORDER BY r.id', [$id]);
        }
        if ($screen === 'questions') {
            $data['question'] = $read('SELECT * FROM questions WHERE certification_id=? AND id=?', [$cert, $id])[0]
                ?? throw new AdminDenied('対象の問題を確認してください。', 404);
            $data['versions'] = [];
            foreach (
                $read('SELECT *,HEX(content_hash) AS digest FROM question_versions
                WHERE question_id=? ORDER BY version_no DESC', [$id]) as $v
            ) {
                unset($v['content_hash']);
                $version = $v['id'];
                $v['choices'] = $read('SELECT id,code,body,is_correct,explanation,sort_order FROM question_choices
                    WHERE question_version_id=? ORDER BY sort_order', [$version]);
                $v['sources'] = $read('SELECT r.id,r.source_id,s.title,s.url,r.reference_location,r.purpose,
                    r.verification_notes,r.verified_at FROM question_version_sources r
                    JOIN sources s ON s.id=r.source_id
                    WHERE r.question_version_id=? ORDER BY r.id', [$version]);
                $v['group'] = QuestionGroups::forVersion($this->db, (int)$version, $lock);
                $v['media'] = array_column($read('SELECT media_asset_id FROM question_version_media
                    WHERE question_version_id=? ORDER BY media_asset_id', [$version]), 'media_asset_id');
                $data['versions'][$version] = $v;
            }
            $data['inclusions'] = array_column(
                $read('SELECT i.id,i.exam_version_id,i.question_version_id,i.status,
                i.modified,e.name,e.status AS exam_status FROM exam_questions i JOIN exam_versions e
                ON e.id=i.exam_version_id WHERE i.question_id=? AND e.certification_id=? ORDER BY i.id', [$id, $cert]),
                null,
                'id',
            );
        }

        $data['revision'] = hash('sha256', serialize($data));

        return $data;
    }

    /**
     * Resolve registered assets through the same field and rights checks as practice.
     *
     * @param array<string,mixed> $v Question version.
     * @param list<string> $prompt Question and choice bodies.
     * @param list<string> $feedback Explanation fields.
     * @return array{prompt:\App\Service\Question\QuestionMarkdown,feedback:\App\Service\Question\QuestionMarkdown,videos:array<string,string>}
     */
    public function preview(array $v, array $prompt, array $feedback): array
    {
        $media = new QuestionMedia($this->db);
        $assets = $v['content_hidden'] ? [] : $media->visible((int)$v['id'], $prompt, $feedback, true);
        $images = $videos = [];
        foreach ($assets as $code => $asset) {
            $url = '/admin/questions/media/' . $v['id'] . '/' . $code;
            if ($asset['media_type'] === 'IMAGE') {
                $images[$code] = ['url' => $url, 'alt' => (string)$asset['alt_text']];
            } else {
                $videos[$code] = $url;
            }
        }

        return [
            'prompt' => new QuestionMarkdown($images),
            'feedback' => new QuestionMarkdown($images, array_map('strval', array_keys($videos))),
            'videos' => $videos,
        ];
    }

    /** @return array<string,mixed> Authorized group and its current review/presentation state. */
    public function groupPreview(int $id): array
    {
        $group = QuestionGroups::installed($this->db) ? $this->db->execute(
            'SELECT g.*,e.code AS exam,c.code AS certification,c.id AS certification_id FROM question_group_versions g
            JOIN exam_versions e ON e.id=g.exam_version_id
            JOIN certifications c ON c.id=e.certification_id WHERE g.id=?',
            [$id],
        )->fetch('assoc') : false;
        if (!$group) {
            throw new AdminDenied('大問版が見つかりません。', 404);
        }
        $members = QuestionGroups::members($this->db, $id);
        $assets = QuestionGroups::media($this->db, $id);
        $markdown = new QuestionMarkdown();
        foreach ($members as &$member) {
            $version = (int)$member['question_version_id'];
            $v = $this->db->execute(
                'SELECT id,body,explanation,content_hidden FROM question_versions WHERE id=?',
                [$version],
            )->fetch('assoc');
            if (!$v || $v['content_hidden']) {
                continue;
            }
            $choices = $this->db->execute('SELECT body,is_correct,explanation FROM question_choices
                WHERE question_version_id=? ORDER BY sort_order', [$version])->fetchAll('assoc');
            $member['question'] = $v + ['choices' => $choices];
            $member['preview'] = $this->preview(
                $v,
                [$v['body'], ...array_column($choices, 'body')],
                [$v['explanation'], ...array_column($choices, 'explanation')],
            );
            $markdown = $member['preview']['prompt'];
        }
        unset($member);

        return compact('group', 'members', 'assets', 'markdown');
    }

    /** Serve a preview asset only when referenced in this version and currently visible. */
    public function media(int $version, string $code, Response $response): Response
    {
        $v = $this->db->execute(
            'SELECT body,explanation FROM question_versions WHERE id=? AND content_hidden=0',
            [$version],
        )->fetch('assoc');
        if (!$v) {
            throw new AdminDenied('媒体を表示できません。', 404);
        }
        $choices = $this->db->execute(
            'SELECT body,explanation FROM question_choices WHERE question_version_id=?',
            [$version],
        )->fetchAll('assoc');
        $media = new QuestionMedia($this->db);
        $assets = $media->visible(
            $version,
            [$v['body'], ...array_column($choices, 'body')],
            [$v['explanation'], ...array_column($choices, 'explanation')],
            true,
        );
        if (!isset($assets[$code])) {
            throw new AdminDenied('媒体を表示できません。', 404);
        }

        return $media->respond($response, $assets[$code]);
    }

    /**
     * Bind the action, subject and all related versions to what was displayed.
     *
     * @param array<string,mixed> $detail Screen snapshot.
     */
    public static function revision(array $detail, string $action, int $target, int $exam): string
    {
        return hash('sha256', serialize([$detail['revision'], $action, $target, $exam]));
    }
}
