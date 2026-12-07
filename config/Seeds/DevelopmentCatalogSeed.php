<?php
declare(strict_types=1);

use App\Service\SearchText;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Migrations\BaseSeed;

final class DevelopmentCatalogSeed extends BaseSeed
{
    /**
     * Load fictional catalog data into the isolated development database.
     *
     * @return void
     */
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
            $root = $this->record($db, 'categories', ['code' => 'sample-it', 'name' => '検証IT']);
            $child = $this->record($db, 'categories', [
                'code' => 'sample-ai', 'name' => '検証AI', 'parent_id' => $root,
            ]);
            $knowledge = (int)$db->execute(
                "SELECT id FROM knowledge_items WHERE code = 'dev004-example-knowledge'",
            )->fetchColumn(0);
            if (!$knowledge) {
                throw new RuntimeException('Run DevelopmentMastersSeed first.');
            }

            $cert = $this->record($db, 'certifications', [
                'code' => 'sample-ai', 'name' => '架空 ＡＩ　 資格', 'description' => '<script>sample</script>',
                'organization' => '検証団体', 'official_url' => 'https://example.invalid',
            ]);
            $draft = $this->record($db, 'certifications', [
                'code' => 'sample-draft', 'name' => 'AI 非公開資格', 'status' => 'DRAFT',
            ]);
            $stopped = $this->record($db, 'certifications', [
                'code' => 'sample-stopped', 'name' => 'AI 停止資格', 'status' => 'SUSPENDED',
            ]);
            foreach ([$root, $child] as $category) {
                foreach ([$cert, $draft, $stopped] as $certification) {
                    $db->insert('certification_categories', [
                        'certification_id' => $certification, 'category_id' => $category,
                    ]);
                }
            }
            $dates = ['created' => '2026-11-30 00:00:00', 'modified' => '2026-11-30 00:00:00'];
            foreach (['ＡＱ', 'サンプル検定', '100%_!'] as $alias) {
                $db->insert('certification_aliases', $dates + [
                    'certification_id' => $cert, 'alias' => $alias,
                    'normalized_alias' => SearchText::normalize($alias),
                ]);
            }

            $standard = $this->record($db, 'exam_versions', [
                'certification_id' => $cert, 'code' => '2026', 'name' => '2026年度版', 'valid_from' => '2026-01-01',
                'test_enabled' => true,
            ]);
            $old = $this->record($db, 'exam_versions', [
                'certification_id' => $cert, 'code' => '2025', 'name' => '2025年度版', 'valid_from' => '2025-01-01',
            ]);
            $this->record($db, 'exam_versions', [
                'certification_id' => $cert, 'code' => 'stopped', 'name' => '停止版', 'status' => 'SUSPENDED',
            ]);
            $db->update('certifications', ['default_exam_version_id' => $standard], ['id' => $cert]);
            $empty = $this->record($db, 'certifications', ['code' => 'sample-empty', 'name' => '架空 準備資格']);
            $emptyVersion = $this->record($db, 'exam_versions', [
                'certification_id' => $empty, 'code' => '2026', 'name' => '2026年度版', 'valid_from' => '2026-01-01',
            ]);
            $db->update('certifications', ['default_exam_version_id' => $emptyVersion], ['id' => $empty]);
            $domain = $this->record($db, 'exam_domains', [
                'exam_version_id' => $standard, 'code' => 'basics', 'name' => '基礎',
            ]);
            $subdomain = $this->record($db, 'exam_domains', [
                'exam_version_id' => $standard, 'parent_id' => $domain, 'code' => 'intro', 'name' => '入門',
            ]);

            foreach (['PUBLISHED', 'SUSPENDED', 'DRAFT', 'PUBLISHED', 'PUBLISHED'] as $index => $status) {
                $number = $index + 1;
                $question = $this->record($db, 'questions', [
                    'certification_id' => $cert, 'code' => 'sample-' . $number, 'status' => $status,
                ]);
                $questionVersion = $this->record($db, 'question_versions', [
                    'question_id' => $question, 'version_no' => 1, 'knowledge_item_id' => $knowledge,
                    'question_type' => 'SINGLE', 'body' => 'INTERNAL_QUESTION_BODY', 'explanation' => '検証用',
                    'difficulty' => 'BASIC', 'shuffle_enabled' => 0,
                    'content_hash' => hash('sha256', 'sample', true),
                    'status' => $index === 4 ? 'DRAFT' : 'PUBLISHED',
                ]);
                $db->insert('question_choices', $dates + [
                    'question_version_id' => $questionVersion, 'code' => 'a', 'body' => 'INTERNAL_CORRECT_CHOICE',
                    'is_correct' => true, 'explanation' => '検証用', 'sort_order' => 1,
                ]);
                $entry = $this->record($db, 'exam_questions', [
                    'exam_version_id' => $standard, 'question_id' => $question,
                    'question_version_id' => $questionVersion,
                    'status' => $index === 3 ? 'SUPERSEDED' : 'ACTIVE', 'sort_order' => $number,
                ]);
                if ($index === 0) {
                    foreach ([$domain, $subdomain] as $domainId) {
                        $db->insert('exam_question_domains', [
                            'exam_question_id' => $entry, 'exam_domain_id' => $domainId,
                        ]);
                    }
                    $this->record($db, 'exam_questions', [
                        'exam_version_id' => $old, 'question_id' => $question,
                        'question_version_id' => $questionVersion,
                        'status' => 'ACTIVE', 'sort_order' => $number,
                    ]);
                }
            }
        });
    }

    /**
     * Insert a catalog row and return its generated ID.
     *
     * @param \Cake\Database\Connection $db Isolated database connection.
     * @param string $table Table name.
     * @param array $row Row values.
     * @return int
     */
    private function record(Connection $db, string $table, array $row): int
    {
        $db->insert($table, $row + [
            'status' => 'PUBLISHED', 'created' => '2026-11-30 00:00:00', 'modified' => '2026-11-30 00:00:00',
        ]);

        return (int)$db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
    }
}
