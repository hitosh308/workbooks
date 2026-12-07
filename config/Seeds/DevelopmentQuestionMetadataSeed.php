<?php
declare(strict_types=1);

use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Migrations\BaseSeed;

final class DevelopmentQuestionMetadataSeed extends BaseSeed
{
    /** Attach synthetic, explicitly adopted quality records to the isolated catalog fixtures. */
    public function run(): void
    {
        $this->populate($this->getAdapter()->getConnection());
    }

    /** Populate the fictional catalog on a verified connection. */
    public function populate(Connection $db): void
    {
        $staging = class_exists('WorkbooksStagingData', false) && WorkbooksStagingData::allowsSeed($db);
        $isolated = getenv('APP_ENV') === 'dev004-isolated' && $db->getDriver() instanceof Mysql
            && $db->config()['database'] === 'dev004_sandbox' && !empty($db->config()['unix_socket']);
        if (!$staging && !$isolated) {
            throw new RuntimeException('This seed requires a verified fictional-data database.');
        }
        $db->transactional(function (Connection $db): void {
            $versions = $db->execute(<<<'SQL'
                SELECT v.id, v.content_hash
                FROM question_versions v JOIN questions q ON q.id = v.question_id
                WHERE q.code IN ('sample-1', 'practice-example-1', 'practice-example-2', 'practice-example-3',
                    'practice-example-4', 'practice-example-5', 'practice-example-6')
                    AND v.version_no = 1 AND v.approved_quality_review_id IS NULL
                SQL)->fetchAll('assoc');
            $source = (int)$db->execute(
                "SELECT id FROM sources WHERE code = 'dev004-example-source'",
            )->fetchColumn(0);
            if (!$source) {
                throw new RuntimeException('Run DevelopmentMastersSeed first.');
            }
            $dates = ['created' => '2026-11-30 15:05:00', 'modified' => '2026-11-30 15:05:00'];
            foreach ($versions as $version) {
                $id = (int)$version['id'];
                $db->insert('question_version_sources', $dates + [
                    'question_version_id' => $id, 'source_id' => $source,
                    'reference_location' => '検証フィクスチャ 第1節', 'purpose' => 'ANSWER',
                ]);
                $db->insert('quality_reviews', [
                    'question_version_id' => $id, 'review_type' => 'INDEPENDENT_AI',
                    'rule_version' => 'REV02-FIXTURE', 'content_hash' => $version['content_hash'],
                    'reviewed_at' => '2026-11-30 15:00:00.123456', 'result' => 'PASS', 'created' => $dates['created'],
                ]);
                $review = (int)$db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
                $db->insert('quality_review_items', $dates + [
                    'quality_review_id' => $review, 'check_code' => 'ANSWER', 'result' => 'PASS',
                ]);
                $db->update('question_versions', ['approved_quality_review_id' => $review], ['id' => $id]);
            }
        });
    }
}
