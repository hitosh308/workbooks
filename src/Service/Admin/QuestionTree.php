<?php
declare(strict_types=1);

namespace App\Service\Admin;

use App\Service\Question\QuestionGroups;
use App\Service\Question\QuestionMarkdown;
use Cake\Database\Connection;

final class QuestionTree
{
    public const STATUSES = [
        'DRAFT', 'REVIEWING', 'REJECTED', 'VERIFIED', 'APPROVED', 'PUBLISHED', 'SUSPENDED', 'ARCHIVED',
    ];
    public const UNASSIGNED = 'unassigned';
    private const PAGE_SIZE = 50;

    /** Use the same connection and read snapshot as the administrator session. */
    public function __construct(private Connection $db)
    {
    }

    /** @return array{expanded:int,page:int,exam?:int,examPage?:int} Pages containing the verified folders. */
    public function folderLocation(QuestionScope $scope): array
    {
        $offset = $this->db->execute(
            'SELECT COUNT(*) FROM certifications c JOIN certifications selected ON selected.id=?
             WHERE (c.name,c.id)<(selected.name,selected.id)',
            [$scope->certification],
        )->fetchColumn(0);
        $query = ['expanded' => $scope->certification, 'page' => intdiv((int)$offset, self::PAGE_SIZE) + 1];
        if ($scope->exam !== null) {
            $offset = $this->db->execute(
                'SELECT COUNT(*) FROM exam_versions e JOIN exam_versions selected
                 ON selected.id=? AND selected.certification_id=e.certification_id
                 WHERE e.name>selected.name OR (e.name=selected.name AND e.id<selected.id)',
                [$scope->exam],
            )->fetchColumn(0);
            $query += ['exam' => $scope->exam, 'examPage' => intdiv((int)$offset, self::PAGE_SIZE) + 1];
        }

        return $query;
    }

    /**
     * @param list<string> $statuses Validated latest-version statuses.
     * @return array<string,mixed>
     */
    public function browse(
        string $text,
        array $statuses,
        int $page,
        ?int $certification,
        int $examPage,
        int|string|null $exam,
        int $questionPage,
    ): array {
        $filtered = $text !== '' || $statuses !== [];
        [$groups, $params] = $this->certificationCounts($text, $statuses, $filtered);
        $matches = $filtered
            ? 'COUNT(CASE WHEN matching_questions>0 THEN 1 END) AS matching_certifications,
                COALESCE(SUM(matching_exams),0) AS matching_exams,'
            : 'NULL AS matching_certifications,NULL AS matching_exams,';
        $totals = $this->db->execute(
            "$groups SELECT
                (SELECT COUNT(*) FROM certifications) AS total_certifications,
                (SELECT COUNT(*) FROM exam_versions) AS total_exams,
                $matches COALESCE(SUM(matching_questions),0) AS matching_questions,
                COALESCE(SUM(total_questions),0) AS total_questions
            FROM certification_counts",
            $params,
        )->fetch('assoc');
        if (!$filtered) {
            $totals['matching_certifications'] = $totals['total_certifications'];
            $totals['matching_exams'] = $totals['total_exams'];
        }
        $limit = self::PAGE_SIZE;
        $pageCount = self::pages((int)$totals['matching_certifications']);
        $page = min($page, $pageCount);
        $offset = ($page - 1) * $limit;
        $certifications = [];
        if ((int)$totals['matching_certifications'] > 0) {
            $where = $filtered ? 'WHERE a.matching_questions>0' : '';
            $certifications = $this->db->execute(
                "$groups SELECT c.id,c.name,c.code,c.status,
                    COALESCE(a.total_questions,0) AS total_questions,
                    COALESCE(a.matching_questions,0) AS matching_questions
                FROM certifications c LEFT JOIN certification_counts a ON a.certification_id=c.id
                $where ORDER BY c.name,c.id LIMIT $limit OFFSET $offset",
                $params,
            )->fetchAll('assoc');
        }

        $auto = $filtered && (int)$totals['matching_certifications'] === 1 && $certification === null;
        $selected = $auto
            ? $certifications[0]
            : (array_column($certifications, null, 'id')[$certification ?? 0] ?? null);
        $expanded = $selected === null ? null : (int)$selected['id'];
        $exams = [];
        $questions = [];
        $expandedExam = null;
        $examPageCount = $questionPageCount = 1;
        $duplicatePlacements = false;
        if ($expanded !== null) {
            $exams = $this->exams($text, $statuses, $expanded, $filtered, $auto ? 1 : $examPage);
            $folderCount = (int)($exams[0]['folder_count'] ?? 0);
            $examPageCount = self::pages($folderCount);
            $examPage = $auto ? 1 : min($examPage, $examPageCount);
            $duplicatePlacements = (int)($exams[0]['placement_count'] ?? 0) > (int)$selected['matching_questions'];
            // An exam and its page are meaningful only with an explicit parent in the URL.
            $exam = $auto ? null : $exam;
            if ($filtered && (int)$totals['matching_certifications'] === 1 && $exam === null && $folderCount === 1) {
                $exam = $exams[0]['key'];
                $questionPage = 1;
            }
            $folder = array_column($exams, null, 'key')[$exam ?? 0] ?? null;
            if ($folder !== null) {
                $expandedExam = $folder['key'];
                $questionPageCount = self::pages((int)$folder['matching_questions']);
                $questionPage = min($questionPage, $questionPageCount);
                if ((int)$folder['matching_questions'] > 0) {
                    $questions = $this->questions($text, $statuses, $expanded, $expandedExam, $questionPage);
                }
            }
        }

        return [
            'filtered' => $filtered,
            'totals' => $totals,
            'certifications' => $certifications,
            'page' => $page,
            'pageCount' => $pageCount,
            'expanded' => $expanded,
            'exams' => $exams,
            'examPage' => $expanded === null ? 1 : $examPage,
            'examPageCount' => $examPageCount,
            'duplicatePlacements' => $duplicatePlacements,
            'expandedExam' => $expandedExam,
            'questions' => $questions,
            'questionPage' => $expandedExam === null ? 1 : $questionPage,
            'questionPageCount' => $questionPageCount,
        ];
    }

    /**
     * Count question IDs directly before any search, when every question has exactly one parent qualification.
     *
     * @param list<string> $statuses Validated latest-version statuses.
     * @return array{string,list<int|string>}
     */
    private function certificationCounts(string $text, array $statuses, bool $filtered): array
    {
        if (!$filtered) {
            return ["WITH certification_counts AS (
                SELECT certification_id,COUNT(*) AS total_questions,COUNT(*) AS matching_questions
                FROM questions GROUP BY certification_id
            )", []];
        }
        [$placements, $params] = $this->placements($text, $statuses);
        $groups = "$placements, certification_counts AS (
            SELECT certification_id, COUNT(DISTINCT question_id) AS total_questions,
                COUNT(DISTINCT CASE WHEN matched THEN question_id END) AS matching_questions,
                COUNT(DISTINCT CASE WHEN matched THEN exam_id END) AS matching_exams
            FROM placements GROUP BY certification_id
        )";

        return [$groups, $params];
    }

    /**
     * Distinct question-to-exam placements from all inclusion states. An unmatched left join
     * represents the virtual folder. A keyword matched only by an exam stays scoped to that placement.
     *
     * @param list<string> $statuses Validated latest-version statuses.
     * @return array{string,list<int|string>}
     */
    private function placements(
        string $text,
        array $statuses,
        ?int $certification = null,
        int|string|null $exam = null,
    ): array {
        $keyword = '1';
        $status = '1';
        $scope = [];
        $params = [];
        if ($text !== '') {
            // Preserve the legacy joined fields and historical version search.
            $keyword = "(LOCATE(?,CONCAT_WS(' ',q.code,c.name,q.status))>0 OR LOCATE(?,c.code)>0
                OR LOCATE(?,e.name)>0 OR LOCATE(?,e.code)>0
                OR EXISTS (SELECT 1 FROM question_versions v WHERE v.question_id=q.id
                    AND LOCATE(?,CONCAT_WS(' ',v.management_title,v.body,v.status))>0))";
            $params = array_fill(0, 5, $text);
            if (QuestionGroups::installed($this->db)) {
                $keyword = "($keyword OR EXISTS (SELECT 1 FROM question_group_members gm
                    JOIN question_group_versions gv ON gv.id=gm.question_group_version_id
                    WHERE gm.exam_question_id=i.id AND LOCATE(?,gv.code)>0))";
                $params[] = $text;
            }
        }
        if ($statuses !== []) {
            $placeholders = implode(',', array_fill(0, count($statuses), '?'));
            $status = "(SELECT v.status FROM question_versions v WHERE v.question_id=q.id
                ORDER BY v.version_no DESC LIMIT 1) IN ($placeholders)";
            $params = [...$params, ...$statuses];
        }
        if ($certification !== null) {
            $scope[] = 'q.certification_id=?';
            $params[] = $certification;
        }
        if (is_int($exam)) {
            $scope[] = 'e.id=?';
            $params[] = $exam;
        } elseif ($exam === self::UNASSIGNED) {
            $scope[] = 'e.id IS NULL';
        }
        $where = $scope === [] ? '' : 'WHERE ' . implode(' AND ', $scope);
        $sql = "WITH placements AS (
            SELECT DISTINCT q.id AS question_id,q.certification_id,e.id AS exam_id,
                ($keyword AND $status) AS matched
            FROM questions q JOIN certifications c ON c.id=q.certification_id
            LEFT JOIN (exam_questions i JOIN exam_versions e ON e.id=i.exam_version_id)
                ON i.question_id=q.id AND e.certification_id=q.certification_id
            $where
        )";

        return [$sql, $params];
    }

    /**
     * @param list<string> $statuses Validated latest-version statuses.
     * @return list<array<string,mixed>>
     */
    private function exams(
        string $text,
        array $statuses,
        int $certification,
        bool $filtered,
        int $page,
    ): array {
        [$placements, $params] = $this->placements($text, $statuses, $certification);
        $limit = self::PAGE_SIZE;
        $where = $filtered ? 'AND a.matching_questions>0' : '';
        $rows = $this->db->execute(
            "$placements, exam_counts AS (
                SELECT exam_id,COUNT(*) AS total_questions,COUNT(CASE WHEN matched THEN 1 END) AS matching_questions
                FROM placements GROUP BY exam_id
            ), folders AS (
                SELECT e.id,e.name,e.code,e.status,COALESCE(a.total_questions,0) AS total_questions,
                    COALESCE(a.matching_questions,0) AS matching_questions
                FROM exam_versions e LEFT JOIN exam_counts a ON a.exam_id=e.id
                WHERE e.certification_id=? $where
                UNION ALL
                SELECT NULL,NULL,NULL,NULL,a.total_questions,a.matching_questions
                FROM exam_counts a WHERE a.exam_id IS NULL $where
            ), numbered AS (
                SELECT *,ROW_NUMBER() OVER (ORDER BY id IS NULL,name DESC,id) AS row_no,
                    COUNT(*) OVER () AS folder_count,SUM(matching_questions) OVER () AS placement_count
                FROM folders
            )
            SELECT * FROM numbered
            WHERE CEIL(row_no/$limit)=LEAST(?,CEIL(folder_count/$limit)) ORDER BY row_no",
            [...$params, $certification, $page],
        )->fetchAll('assoc');
        foreach ($rows as &$row) {
            $row['key'] = $row['id'] === null ? self::UNASSIGNED : (int)$row['id'];
            $row['name'] ??= '未収録の問題';
        }

        return array_values($rows);
    }

    /**
     * @param list<string> $statuses Validated latest-version statuses.
     * @return list<array<string,mixed>>
     */
    private function questions(string $text, array $statuses, int $certification, int|string $exam, int $page): array
    {
        [$placements, $params] = $this->placements($text, $statuses, $certification, $exam);
        $limit = self::PAGE_SIZE;
        $offset = ($page - 1) * $limit;
        $rows = $this->db->execute(
            "$placements, question_page AS (
                SELECT q.id,q.code,p.exam_id FROM placements p JOIN questions q ON q.id=p.question_id
                WHERE p.matched ORDER BY q.code,q.id LIMIT $limit OFFSET $offset
            )
            SELECT q.id,q.code,lv.version_no,lv.status,lv.content_hidden,av.version_no AS active_version,
                CASE WHEN lv.content_hidden=0 THEN lv.management_title END AS management_title,
                CASE WHEN lv.content_hidden=0
                    AND NOT COALESCE(REGEXP_LIKE(lv.management_title,'[^[:space:]]'),0)
                    THEN LEFT(lv.body,480) END AS body_excerpt,
                (SELECT COUNT(*) FROM question_versions v WHERE v.question_id=q.id) AS version_count
            FROM question_page q
            LEFT JOIN question_versions lv ON lv.question_id=q.id AND lv.version_no=(
                SELECT MAX(v.version_no) FROM question_versions v WHERE v.question_id=q.id
            )
            LEFT JOIN exam_questions i ON i.exam_version_id=q.exam_id AND i.active_question_id=q.id
            LEFT JOIN question_versions av ON av.id=i.question_version_id
            ORDER BY q.code,q.id",
            $params,
        )->fetchAll('assoc');
        $markdown = null;
        foreach ($rows as &$row) {
            $title = trim(preg_replace('/^\s+|\s+$/u', '', $row['management_title'] ?? '') ?? '');
            if ($title === '' && $row['body_excerpt'] !== null) {
                $markdown ??= new QuestionMarkdown();
                $html = $markdown->render($row['body_excerpt'])['html'];
                $title = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');
                $title = mb_strimwidth($title, 0, 150, '…');
            }
            $row['title'] = $title !== '' ? $title : ($row['content_hidden'] ? '本文非表示' : null);
        }

        return array_values($rows);
    }

    /** Return at least one page, including for an empty folder. */
    private static function pages(int $count): int
    {
        return max(1, (int)ceil($count / self::PAGE_SIZE));
    }
}
