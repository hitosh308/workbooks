<?php
declare(strict_types=1);

namespace App\Service\Content;

use Cake\Database\Connection;
use Laminas\Diactoros\Stream;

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
            JOIN categories k ON k.id=r.category_id',
        'certification_aliases' => 'SELECT c.code AS certification,r.alias
            FROM certification_aliases r
            JOIN certifications c ON c.id=r.certification_id',
        'exam_versions' => 'SELECT c.code AS certification,e.code,e.name,e.valid_from,e.valid_to
            FROM exam_versions e
            JOIN certifications c ON c.id=e.certification_id',
        'exam_domains' => 'SELECT c.code AS certification,e.code AS exam,d.code,d.name,p.code AS parent,d.sort_order
            FROM exam_domains d
            JOIN exam_versions e ON e.id=d.exam_version_id
            JOIN certifications c ON c.id=e.certification_id
            LEFT JOIN exam_domains p ON p.id=d.parent_id',
        'knowledge_items' => 'SELECT code,name,description
            FROM knowledge_items ORDER BY id',
        'domain_knowledge' => 'SELECT c.code AS certification,e.code AS exam,d.code AS domain,k.code AS knowledge
            FROM exam_domain_knowledge_items r
            JOIN exam_domains d ON d.id=r.exam_domain_id
            JOIN exam_versions e ON e.id=d.exam_version_id
            JOIN certifications c ON c.id=e.certification_id
            JOIN knowledge_items k ON k.id=r.knowledge_item_id',
        'sources' => 'SELECT code,title,publisher,url,edition,source_type,published_at
            FROM sources ORDER BY id',
        'exam_sources' => 'SELECT c.code AS certification, e.code AS exam, d.code AS domain, s.code AS source,
            r.purpose,r.reference_location
            FROM exam_version_sources r
            JOIN exam_versions e ON e.id=r.exam_version_id
            JOIN certifications c ON c.id=e.certification_id
            LEFT JOIN exam_domains d ON d.id=r.exam_domain_id
            JOIN sources s ON s.id=r.source_id',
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
            LEFT JOIN exam_domains d ON d.id=l.exam_domain_id',
    ];

    /** Spool to a private temporary stream to bound response-body memory. */
    public static function stream(Connection $db): Stream
    {
        $stream = new Stream('php://temp', 'w+b');
        $stream->write('{"format":"authoring-1"');
        foreach (self::QUERIES as $name => $sql) {
            $stream->write(',"' . $name . '":[');
            $first = true;
            $result = $db->execute($sql);
            while ($row = $result->fetch('assoc')) {
                $json = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $stream->write(($first ? '' : ',') . $json);
                $first = false;
            }
            $stream->write(']');
        }
        $stream->write(',"questions":[');
        $result = $db->execute('SELECT c.code AS certification,q.code,v.id,v.version_no,
            LOWER(HEX(v.content_hash)) AS content_hash,v.status FROM question_versions v
            JOIN questions q ON q.id=v.question_id
            JOIN certifications c ON c.id=q.certification_id ORDER BY q.id,v.version_no');
        $first = true;
        while ($row = $result->fetch('assoc')) {
            $content = QuestionContent::read($db, (int)$row['id']);
            unset($row['id']);
            $json = json_encode($row + $content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $stream->write(($first ? '' : ',') . $json);
            $first = false;
        }
        $stream->write(']}');
        $stream->rewind();

        return $stream;
    }
}
