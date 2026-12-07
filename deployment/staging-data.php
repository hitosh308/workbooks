<?php
declare(strict_types=1);

use Cake\Database\Connection;

/** The fixture command owns a verified staging connection and the deployment lock. */
final class WorkbooksStagingData
{
    private const SEEDS = [
        'DevelopmentMastersSeed', 'DevelopmentCatalogSeed', 'DevelopmentPracticeSeed', 'DevelopmentQuestionMetadataSeed',
    ];
    private const DELETE_ORDER = [
        'quality_review_items', 'quality_reviews', 'question_version_sources', 'exam_question_domains', 'exam_questions',
        'question_choices', 'question_versions', 'questions', 'exam_domains', 'exam_versions', 'certification_aliases',
        'certification_categories', 'certifications', 'categories', 'knowledge_items', 'sources',
    ];
    private static ?Connection $seedConnection = null;

    public static function allowsSeed(Connection $db): bool
    {
        return $db === self::$seedConnection;
    }

    public static function run(Connection $db, string $private, string $mode): void
    {
        self::need(PHP_SAPI === 'cli' && ROOT === WORKBOOKS_STAGING_ROOT && realpath($private) === $private);
        $record = $private . '/fictional-data.sha256';
        $db->enableSavePoints();
        $db->getWriteDriver()->execute('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        if ($mode === 'data-load') {
            $db->transactional(static function () use ($db, $record): void {
                self::snapshot($db, empty: true);
                $handle = fopen($record, 'xb');
                self::need(is_resource($handle));
                try {
                    self::$seedConnection = $db;
                    foreach (self::SEEDS as $type) {
                        require_once CONFIG . 'Seeds/' . $type . '.php';
                        (new $type())->populate($db);
                    }
                    $digest = self::snapshot($db, empty: false);
                    self::need(fwrite($handle, $digest) === strlen($digest) && fflush($handle) && fsync($handle));
                } finally {
                    self::$seedConnection = null;
                    fclose($handle);
                }
            });

            return;
        }
        self::need($mode === 'data-remove' && realpath($record) === $record && is_file($record)
            && (fileperms($record) & 0777) === 0600 && stat($record)['nlink'] === 1 && filesize($record) === 64);
        $expected = file_get_contents($record);
        $db->transactional(static function () use ($db, $expected): void {
            self::need(self::snapshot($db, empty: false) === $expected);
            $db->execute('UPDATE question_versions SET approved_quality_review_id = NULL');
            $db->execute('UPDATE certifications SET default_exam_version_id = NULL');
            $db->execute('UPDATE exam_domains SET parent_id = NULL');
            $db->execute('UPDATE categories SET parent_id = NULL');
            foreach (self::DELETE_ORDER as $table) {
                $db->execute('DELETE FROM ' . $table);
            }
            self::snapshot($db, empty: true);
        });
        self::need(unlink($record));
    }

    private static function snapshot(Connection $db, bool $empty): string
    {
        $writer = $db->getWriteDriver();
        $tables = $writer->execute("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME")->fetchAll('num');
        self::need(!array_diff(self::DELETE_ORDER, array_column($tables, 0)));
        $hash = hash_init('sha256');
        foreach ($tables as [$table, $engine]) {
            if (in_array($table, ['cake_migrations', 'phinxlog'], true)) {
                continue;
            }
            self::need($engine === 'InnoDB' && preg_match('/\A[a-z][a-z0-9_]*\z/', $table) === 1);
            if ($empty || !in_array($table, self::DELETE_ORDER, true)) {
                self::need($writer->execute("SELECT 1 FROM $table LIMIT 1 FOR UPDATE")->fetchColumn(0) === false);
                continue;
            }
            $rows = $writer->execute("SELECT * FROM $table LIMIT 1001 FOR UPDATE")->fetchAll('num');
            self::need(count($rows) <= 1000);
            $digests = array_map(static fn(array $row): string => hash('sha256', serialize($row)), $rows);
            sort($digests, SORT_STRING);
            hash_update($hash, $table . "\n" . implode('', $digests) . "\n");
        }

        return hash_final($hash);
    }

    private static function need(bool $condition): void
    {
        if (!$condition) {
            throw new RuntimeException('Staging fictional data safety check failed.');
        }
    }
}
