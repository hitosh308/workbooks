<?php
declare(strict_types=1);

namespace App\Service\Admin;

use App\Service\PublicQuestions;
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

    /** Use the same connection as the administrator session. */
    public function __construct(private Connection $db, private LocatorInterface $tables)
    {
    }

    /**
     * Search administered objects, including unpublished content.
     *
     * @return list<array<string,mixed>>
     */
    public function search(string $screen, string $text, int $offset): array
    {
        if (!isset(self::SCREENS[$screen])) {
            throw new AdminDenied('管理画面を確認してください。', 404);
        }
        $sql = match ($screen) {
            'certifications' => 'SELECT c.id,c.id AS cert,c.name,c.code,c.status,
                (SELECT COUNT(*) FROM exam_versions e WHERE e.certification_id=c.id) AS exams,
                (SELECT COUNT(DISTINCT i.question_id) FROM exam_versions e JOIN exam_questions i
                 ON i.exam_version_id=e.id
                 JOIN questions q ON q.id=i.question_id AND q.certification_id=c.id
                 WHERE e.certification_id=c.id AND i.status=\'ACTIVE\') AS included FROM certifications c',
            'exam-versions' => 'SELECT e.id,c.id AS cert,e.name,e.code,e.status,c.name AS certification,
                e.test_enabled,e.default_test_count,c.default_exam_version_id,
                (SELECT COUNT(*) FROM exam_questions i JOIN questions q ON q.id=i.question_id
                 WHERE i.exam_version_id=e.id AND q.certification_id=c.id AND i.status=\'ACTIVE\') AS included
                FROM exam_versions e JOIN certifications c ON c.id=e.certification_id',
            'questions' => 'SELECT q.id,c.id AS cert,q.code,q.status,c.name AS certification,
                (SELECT COUNT(*) FROM question_versions v WHERE v.question_id=q.id) AS versions
                FROM questions q JOIN certifications c ON c.id=q.certification_id',
        };
        $field = match ($screen) {
            'certifications' => 'CONCAT_WS(\' \',c.code,c.name,c.status)',
            'exam-versions' => 'CONCAT_WS(\' \',e.code,e.name,c.name,e.status)',
            'questions' => 'CONCAT_WS(\' \',q.code,c.name,q.status)',
        };
        $where = "LOCATE(?, $field)>0";
        $params = [$text];
        if ($screen === 'questions') {
            $where .= " OR EXISTS (SELECT 1 FROM question_versions v WHERE v.question_id=q.id
                AND LOCATE(?,CONCAT_WS(' ',v.management_title,v.body,v.status))>0)";
            $params[] = $text;
        }
        $rows = $this->db->execute("$sql WHERE $where ORDER BY id LIMIT 51 OFFSET $offset", $params)->fetchAll('assoc');
        if ($screen === 'exam-versions') {
            $counts = (new PublicQuestions($this->tables))->counts(array_map('intval', array_column($rows, 'id')));
            foreach ($rows as &$row) {
                $row['available'] = $counts[$row['id']] ?? 0;
            }
        }

        return array_values($rows);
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
            $data['domains'] = $read('SELECT d.name,d.code,d.status,k.name AS knowledge FROM exam_domains d
                LEFT JOIN exam_domain_knowledge_items map ON map.exam_domain_id=d.id
                LEFT JOIN knowledge_items k ON k.id=map.knowledge_item_id
                WHERE d.exam_version_id=? ORDER BY d.sort_order,d.id,k.id', [$id]);
            $data['sources'] = $read('SELECT s.title,s.url,r.reference_location,r.purpose,d.name AS domain
                FROM exam_version_sources r JOIN sources s ON s.id=r.source_id LEFT JOIN exam_domains d
                ON d.exam_version_id=r.exam_version_id AND d.id=r.exam_domain_id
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
