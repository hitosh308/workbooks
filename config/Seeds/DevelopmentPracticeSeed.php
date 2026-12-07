<?php
declare(strict_types=1);

use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Migrations\BaseSeed;

final class DevelopmentPracticeSeed extends BaseSeed
{
    /** Add fictional practice questions in the isolated development database. */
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
            $cert = (int)$db->execute("SELECT id FROM certifications WHERE code = 'sample-ai'")->fetchColumn(0);
            $exam = (int)$db->execute(
                "SELECT id FROM exam_versions WHERE certification_id = ? AND code = '2026'",
                [$cert],
            )->fetchColumn(0);
            $knowledge = (int)$db->execute(
                "SELECT id FROM knowledge_items WHERE code = 'dev004-example-knowledge'",
            )->fetchColumn(0);
            $domain = (int)$db->execute(
                "SELECT id FROM exam_domains WHERE exam_version_id = ? AND code = 'intro'",
                [$exam],
            )->fetchColumn(0);
            if (!$cert || !$exam || !$knowledge || !$domain) {
                throw new RuntimeException('Run DevelopmentMastersSeed and DevelopmentCatalogSeed first.');
            }
            $dates = ['created' => '2026-11-30 00:00:00', 'modified' => '2026-11-30 00:00:00'];
            $existing = (int)$db->execute(
                "SELECT eq.question_version_id FROM exam_questions eq JOIN questions q ON q.id = eq.question_id
                 WHERE eq.exam_version_id = ? AND q.code = 'sample-1'",
                [$exam],
            )->fetchColumn(0);
            if ($existing) {
                $db->update('question_versions', [
                    'body' => '基礎の架空問題。偶数を選んでください。',
                    'explanation' => '2は2で割り切れます。',
                    'content_hash' => hash('sha256', 'dev008:basics', true),
                ], ['id' => $existing]);
                $db->update('question_choices', [
                    'body' => '2', 'explanation' => '2は偶数です。',
                ], ['question_version_id' => $existing, 'code' => 'a']);
                $db->insert('question_choices', $dates + [
                    'question_version_id' => $existing, 'code' => 'b', 'body' => '3',
                    'is_correct' => 0, 'explanation' => '3は奇数です。', 'sort_order' => 2,
                ]);
            }
            for ($i = 1; $i <= 6; $i++) {
                $db->insert('questions', $dates + [
                    'certification_id' => $cert, 'code' => 'practice-example-' . $i, 'status' => 'PUBLISHED',
                ]);
                $question = (int)$db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
                $multiple = $i % 3 === 2;
                $db->insert('question_versions', $dates + [
                    'question_id' => $question, 'version_no' => 1, 'knowledge_item_id' => $knowledge,
                    'question_type' => $multiple ? 'MULTIPLE' : 'SINGLE',
                    'body' => '検証用の架空問題 ' . $i . '。' . ($i % 3 === 0
                        ? '偶数は2で割り切れますか。' : '偶数を選んでください。'),
                    'explanation' => '偶数は2で割り切れます。', 'difficulty' => 'BASIC',
                    'content_hash' => hash('sha256', 'dev008:' . $i, true), 'status' => 'PUBLISHED',
                    'required_selection_count' => $multiple ? 2 : 1, 'shuffle_enabled' => (int)($i !== 1),
                ]);
                $version = (int)$db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
                $choices = match ($i % 3) {
                    0 => ['正しい' => true, '誤り' => false],
                    1 => ['2' => true, '3' => false],
                    2 => ['2' => true, '4' => true, '5' => false],
                };
                $order = 0;
                foreach ($choices as $body => $correct) {
                    $db->insert('question_choices', $dates + [
                        'question_version_id' => $version, 'code' => 'c' . ++$order, 'body' => (string)$body,
                        'is_correct' => (int)$correct, 'explanation' => $correct ? '正しい選択肢です。' : '誤った選択肢です。',
                        'sort_order' => $order,
                    ]);
                }
                $db->insert('exam_questions', $dates + [
                    'exam_version_id' => $exam, 'question_id' => $question, 'question_version_id' => $version,
                    'status' => 'ACTIVE', 'sort_order' => 10 + $i, 'suitability_verified_at' => '2026-11-30 00:00:00',
                ]);
                $inclusion = (int)$db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
                $db->insert('exam_question_domains', ['exam_question_id' => $inclusion, 'exam_domain_id' => $domain]);
            }
        });
    }
}
