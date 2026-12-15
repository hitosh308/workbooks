<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Content\SupportCoverage;
use App\Service\Content\SupportSnapshot;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Closure;

final class ProductionConfigMaster
{
    /**
     * Hold a consistent view during planning. During apply, hold the existing content-table locks through publication.
     *
     * @template T
     * @param \Closure():T $operation
     * @return T
     */
    public static function transaction(Connection $db, bool $lock, Closure $operation): mixed
    {
        $driver = $db->getWriteDriver();
        QueueDocument::check(
            $driver instanceof Mysql && !$db->inTransaction() && !$driver->inTransaction(),
            'config_database',
        );
        SupportSnapshot::requireInnoDb($db);
        $mode = $lock ? '' : ', READ ONLY';
        $driver->execute('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' . $mode)->closeCursor();

        return $db->transactional(static function () use ($db, $lock, $operation): mixed {
            if ($lock) {
                SupportSnapshot::lockForRegistration($db);
            }

            return $operation();
        });
    }

    /**
     * Return the registered master fields and links, including empty scope and existing coverage.
     *
     * @param array{certification:string,exam:string} $pair
     * @return array<string,mixed>
     */
    public static function read(Connection $db, array $pair): array
    {
        $cert = $db->execute('SELECT * FROM certifications WHERE code = ?', [$pair['certification']])->fetch('assoc');
        if (!$cert || $cert['code'] !== $pair['certification']) {
            return [];
        }
        $exam = $db->execute(
            'SELECT * FROM exam_versions WHERE certification_id = ? AND code = ?',
            [$cert['id'], $pair['exam']],
        )->fetch('assoc');
        if (!$exam || $exam['code'] !== $pair['exam']) {
            return ['certification' => $cert, 'exam' => null];
        }
        $domains = $db->execute('SELECT * FROM exam_domains WHERE exam_version_id = ? ORDER BY code', [$exam['id']])
            ->fetchAll('assoc');
        $knowledge = $db->execute('SELECT DISTINCT k.* FROM knowledge_items k
            JOIN exam_domain_knowledge_items r ON r.knowledge_item_id = k.id
            JOIN exam_domains d ON d.id = r.exam_domain_id WHERE d.exam_version_id = ? ORDER BY k.code', [$exam['id']])
            ->fetchAll('assoc');
        $sources = $db->execute(
            'SELECT s.*, d.code AS domain, r.purpose, r.reference_location,
            r.verification_notes, r.verified_at FROM exam_version_sources r JOIN sources s ON s.id = r.source_id
            LEFT JOIN exam_domains d ON d.id = r.exam_domain_id
            WHERE r.exam_version_id = ? ORDER BY r.id',
            [$exam['id']],
        )->fetchAll('assoc');
        $current = SupportCoverage::collect($db);
        $samePair = static fn(array $row): bool => $row['certification'] === $pair['certification']
            && ($row['exam'] ?? $pair['exam']) === $pair['exam'];
        $coverage = [];
        $sections = ['certifications', 'exam_versions', 'exam_domains', 'exam_knowledge', 'domain_knowledge'];
        foreach ($sections as $section) {
            $coverage[$section] = array_values(array_filter($current[$section] ?? [], $samePair));
        }
        $knowledgeCodes = array_column($knowledge, 'code');
        $isLinked = static fn(array $row): bool => in_array($row['knowledge'], $knowledgeCodes, true);
        $coverage['knowledge_items'] = array_values(array_filter($current['knowledge_items'] ?? [], $isLinked));

        return ['certification' => $cert, 'exam' => $exam, 'domains' => $domains, 'knowledge' => $knowledge,
            'sources' => $sources, 'coverage' => $coverage];
    }

    /**
     * @param array<string,mixed> $master
     * @param list<array<string,mixed>> $slots
     * @param array<string,mixed> $index
     * @return list<array<string,mixed>>
     */
    public static function issues(array $master, array $slots, array $index): array
    {
        $active = static fn(array $row): bool => in_array($row['status'], ['DRAFT', 'PUBLISHED'], true);
        if (!isset($master['exam']) || !$active($master['certification']) || !$active($master['exam'])) {
            return [['reason' => 'master_pair']];
        }
        $domains = array_column(array_filter($master['domains'], $active), 'code');
        $knowledge = array_column(array_filter($master['knowledge'], $active), 'code');
        $links = $sources = $urls = [];
        foreach ($master['coverage']['domain_knowledge'] as $row) {
            $links[$row['knowledge']][$row['domain']] = true;
        }
        foreach (array_filter($master['sources'], $active) as $row) {
            $sources[$row['code']][$row['domain'] ?? ''][$row['reference_location']] = true;
            if ($row['domain'] === null || in_array($row['domain'], $domains, true)) {
                $urls[$row['url']] = true;
            }
        }
        $issues = [];
        foreach ($slots as $i => $slot) {
            $row = ['allocation' => $i + 1, 'knowledge' => $slot['knowledge']];
            if (!in_array($slot['knowledge'], $knowledge, true)) {
                $issues[] = $row + ['reason' => 'master_knowledge'];
            }
            $covered = [];
            foreach ($slot['evidence'] as $evidence) {
                $domain = $evidence['domain'];
                if (
                    ($domain !== null && !in_array($domain, $slot['domains'], true))
                    || !isset($sources[$evidence['source']][$domain ?? ''][$evidence['location']])
                ) {
                    $issues[] = $row + ['reason' => 'evidence_link', 'evidence' => $evidence];
                } else {
                    $covered[$domain ?? ''] = true;
                }
            }
            foreach ($slot['domains'] as $domain) {
                if (!in_array($domain, $domains, true) || !isset($links[$slot['knowledge']][$domain])) {
                    $issues[] = $row + ['reason' => 'master_domain_knowledge', 'domain' => $domain];
                }
                if (!isset($covered['']) && !isset($covered[$domain])) {
                    $issues[] = $row + ['reason' => 'evidence_missing', 'domain' => $domain];
                }
            }
        }
        foreach ($index['sources'] as $source) {
            if (!isset($urls[$source['url']])) {
                $issues[] = ['reason' => 'official_source_link', 'url' => $source['url']];
            }
        }

        return $issues;
    }
}
