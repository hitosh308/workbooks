<?php
declare(strict_types=1);

namespace App\Service\Content;

use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class SupportSnapshot
{
    private const TABLES = [
        'categories', 'certifications', 'certification_categories', 'certification_aliases',
        'exam_versions', 'exam_domains', 'knowledge_items', 'exam_domain_knowledge_items',
        'sources', 'exam_version_sources', 'media_assets', 'exam_questions', 'exam_question_domains',
        'questions', 'question_versions', 'question_choices', 'question_version_sources', 'question_version_media',
    ];

    /**
     * Write authoring-1 and derive its coverage in one MySQL read view.
     *
     * @return array{acquired_at:string,coverage:string,counts:array<string,int>}
     */
    public static function capture(Connection $db, StreamInterface $authoring, int $limit): array
    {
        $driver = $db->getWriteDriver();
        if (!$driver instanceof Mysql || $db->inTransaction() || $driver->inTransaction()) {
            throw new RuntimeException('A standalone MySQL transaction is required.');
        }

        $placeholders = implode(',', array_fill(0, count(self::TABLES), '?'));
        $engineCount = $driver->execute("SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_NAME IN ($placeholders)", self::TABLES)
            ->fetchColumn(0);
        if ((int)$engineCount !== count(self::TABLES)) {
            throw new RuntimeException('The snapshot requires all content tables to use InnoDB.');
        }

        // Cake tracks the transaction and disables its reconnect/retry inside it.
        $connectionId = $driver->execute('SELECT CONNECTION_ID()')->fetch('num');
        $driver->execute('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY')->closeCursor();

        return $db->transactional(static function () use ($db, $connectionId, $authoring, $limit): array {
            // The first InnoDB table read establishes the view. Use its statement time as evidence.
            $anchor = $db->execute("SELECT DATE_FORMAT(UTC_TIMESTAMP(6), '%Y-%m-%dT%H:%i:%s.%fZ') AS acquired_at,
                COUNT(*) AS categories, CONNECTION_ID() AS connection_id FROM categories")->fetch('assoc');
            if (
                !$anchor || $anchor['connection_id'] !== ($connectionId[0] ?? null)
                || !is_string($anchor['acquired_at'])
            ) {
                throw new RuntimeException('Snapshot time unavailable.');
            }

            $counts = ContentExport::write($db, $authoring, $limit);
            $coverage = SupportCoverage::collect($db);
            $totals = $coverage['totals'];
            if ($counts['categories'] !== (int)$anchor['categories'] || $counts['questions'] !== $totals['versions']) {
                throw new RuntimeException('Incomplete snapshot.');
            }

            return [
                'acquired_at' => $anchor['acquired_at'],
                'coverage' => json_encode($coverage, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'counts' => $counts + [
                    'logical_questions' => $totals['logical_questions'],
                    'inclusions' => $totals['inclusions'],
                    'published_active_inclusions' => $totals['published_active_inclusions'],
                ],
            ];
        });
    }
}
