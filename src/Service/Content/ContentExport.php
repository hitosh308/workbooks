<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Question\QuestionGroups;
use Cake\Database\Connection;
use Laminas\Diactoros\Stream;
use LengthException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/** Produce a content-authoring snapshot using only allowlisted projections and management codes. */
final class ContentExport
{
    private const QUERIES = [
        'categories' => 'SELECT c.code,c.name,p.code AS parent,c.sort_order
            FROM categories c
            LEFT JOIN categories p ON p.id=c.parent_id ORDER BY c.id',
        'certifications' => 'SELECT code,name,description,organization,official_url
            FROM certifications ORDER BY id',
        'certification_categories' => 'SELECT c.code AS certification,k.code AS category
            FROM certification_categories r
            JOIN certifications c ON c.id=r.certification_id
            JOIN categories k ON k.id=r.category_id ORDER BY r.certification_id,r.category_id',
        'certification_aliases' => 'SELECT c.code AS certification,r.alias
            FROM certification_aliases r
            JOIN certifications c ON c.id=r.certification_id ORDER BY r.id',
        'exam_versions' => 'SELECT c.code AS certification,e.code,e.name,e.valid_from,e.valid_to
            FROM exam_versions e
            JOIN certifications c ON c.id=e.certification_id ORDER BY e.id',
        'exam_domains' => 'SELECT c.code AS certification,e.code AS exam,d.code,d.name,p.code AS parent,d.sort_order
            FROM exam_domains d
            JOIN exam_versions e ON e.id=d.exam_version_id
            JOIN certifications c ON c.id=e.certification_id
            LEFT JOIN exam_domains p ON p.id=d.parent_id ORDER BY d.id',
        'knowledge_items' => 'SELECT code,name,description
            FROM knowledge_items ORDER BY id',
        'domain_knowledge' => 'SELECT c.code AS certification,e.code AS exam,d.code AS domain,k.code AS knowledge
            FROM exam_domain_knowledge_items r
            JOIN exam_domains d ON d.id=r.exam_domain_id
            JOIN exam_versions e ON e.id=d.exam_version_id
            JOIN certifications c ON c.id=e.certification_id
            JOIN knowledge_items k ON k.id=r.knowledge_item_id ORDER BY r.exam_domain_id,r.knowledge_item_id',
        'sources' => 'SELECT code,title,publisher,url,edition,source_type,published_at,
            public_url,link_conditions,link_basis
            FROM sources ORDER BY id',
        'exam_sources' => 'SELECT c.code AS certification, e.code AS exam, d.code AS domain, s.code AS source,
            r.purpose,r.reference_location
            FROM exam_version_sources r
            JOIN exam_versions e ON e.id=r.exam_version_id
            JOIN certifications c ON c.id=e.certification_id
            LEFT JOIN exam_domains d ON d.id=r.exam_domain_id
            JOIN sources s ON s.id=r.source_id ORDER BY r.id',
        'media_assets' => 'SELECT code, media_type, mime_type, LOWER(HEX(content_hash)) AS sha256,
            alt_text,rights_notes,external_provider, external_media_id
            FROM media_assets ORDER BY id',
        'exam_questions' => 'SELECT c.code AS certification, e.code AS exam, q.code AS question,
            v.version_no,r.sort_order,r.status, d.code AS domain
            FROM exam_questions r
            JOIN exam_versions e ON e.id=r.exam_version_id
            JOIN certifications c ON c.id=e.certification_id
            JOIN questions q ON q.id=r.question_id
            JOIN question_versions v ON v.id=r.question_version_id
            LEFT JOIN exam_question_domains l ON l.exam_question_id=r.id
            LEFT JOIN exam_domains d ON d.id=l.exam_domain_id ORDER BY r.id,l.exam_domain_id',
    ];

    /**
     * Capture the source links and current source states in the support read view.
     *
     * @return array<string,list<array<string,mixed>>>
     */
    public static function productionSources(Connection $db): array
    {
        $sources = $db->execute('SELECT code,source_type,status FROM sources ORDER BY id')->fetchAll('assoc');

        return [
            'exam_sources' => array_values($db->execute(self::QUERIES['exam_sources'])->fetchAll('assoc')),
            'sources' => array_values($sources),
        ];
    }

    /** Spool to a private temporary stream to bound response-body memory. */
    public static function stream(Connection $db, bool $groups = false): Stream
    {
        $stream = new Stream('php://temp', 'w+b');
        self::write($db, $stream, groups: $groups);
        $stream->rewind();

        return $stream;
    }

    /**
     * Write a versioned authoring document into a caller-owned stream and return the array sizes.
     *
     * @return array<string,int>
     */
    public static function write(
        Connection $db,
        StreamInterface $stream,
        int $limit = PHP_INT_MAX,
        bool $groups = false,
        bool $comparison = false,
    ): array {
        $bytes = 0;
        $write = static function (string $part) use ($stream, $limit, &$bytes): void {
            $size = strlen($part);
            if ($size > $limit - $bytes) {
                throw new LengthException('Authoring export exceeds the byte limit.');
            }
            if ($stream->write($part) !== $size) {
                throw new RuntimeException('Incomplete authoring export write.');
            }
            $bytes += $size;
        };

        $write($groups ? '{"format":"authoring-2"' : '{"format":"authoring-1"');
        $counts = [];
        foreach (self::QUERIES as $name => $sql) {
            $write(',"' . $name . '":[');
            $count = 0;
            $result = $db->execute($sql);
            while ($row = $result->fetch('assoc')) {
                $json = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $write(($count === 0 ? '' : ',') . $json);
                $count++;
            }
            $write(']');
            $counts[$name] = $count;
        }

        $write(',"questions":[');
        $result = $db->execute('SELECT c.code AS certification,q.code,v.id,v.version_no,
            LOWER(HEX(v.content_hash)) AS content_hash,v.status FROM question_versions v
            JOIN questions q ON q.id=v.question_id
            JOIN certifications c ON c.id=q.certification_id ORDER BY q.id,v.version_no');
        $count = 0;
        while ($row = $result->fetch('assoc')) {
            $content = QuestionContent::read($db, (int)$row['id']);
            unset($row['id']);
            $json = json_encode($row + $content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $write(($count === 0 ? '' : ',') . $json);
            $count++;
        }
        $write(']');
        $counts['questions'] = $count;
        if ($groups) {
            $write(',"question_groups":[');
            $count = 0;
            $result = $db->execute('SELECT g.id, c.code AS certification,e.code AS exam,g.code,g.version_no,g.body,
                g.change_type,g.status FROM question_group_versions g JOIN exam_versions e ON e.id=g.exam_version_id
                JOIN certifications c ON c.id=e.certification_id ORDER BY g.id');
            while ($row = $result->fetch('assoc')) {
                $id = (int)$row['id'];
                unset($row['id']);
                $row['members'] = array_map(static fn(array $member): array => [
                    'question' => $member['code'], 'version_no' => (int)$member['version_no'],
                    'position' => (int)$member['position'],
                ], QuestionGroups::members($db, $id));
                $assets = QuestionGroups::media($db, $id);
                $row['media'] = array_column($assets, 'code');
                if ($comparison) {
                    $row['material_sha256'] = QuestionContent::materialDigest($row['body'], $assets);
                }
                $write(($count === 0 ? '' : ',') . json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                $count++;
            }
            $write(']');
            $counts['question_groups'] = $count;
        }
        $write('}');

        return $counts;
    }
}
