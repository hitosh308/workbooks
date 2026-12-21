<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Question;

use App\Service\Question\QuestionReader;
use Cake\Database\Connection;
use Cake\Database\Driver\Sqlite;
use Cake\ORM\Locator\TableLocator;
use PHPUnit\Framework\TestCase;

final class QuestionReaderTest extends TestCase
{
    public function testCatalogAndPinnedInclusionUseCurrentPublicationRules(): void
    {
        $connection = new Connection(['driver' => Sqlite::class, 'database' => ':memory:']);
        foreach (
            [
            'CREATE TABLE certifications (id INTEGER PRIMARY KEY, name TEXT, status TEXT)',
            'CREATE TABLE exam_versions (id INTEGER PRIMARY KEY, certification_id INTEGER, name TEXT, status TEXT)',
            'CREATE TABLE questions (id INTEGER PRIMARY KEY, certification_id INTEGER, code TEXT, status TEXT)',
            'CREATE TABLE question_versions (id INTEGER PRIMARY KEY, question_id INTEGER, version_no INTEGER, '
                . 'question_type TEXT, body TEXT, explanation TEXT, difficulty TEXT, required_selection_count INTEGER, '
                . 'shuffle_enabled INTEGER, status TEXT, content_hidden INTEGER, score_invalidated_at TEXT)',
            'CREATE TABLE exam_questions (id INTEGER PRIMARY KEY, exam_version_id INTEGER, question_id INTEGER, '
                . 'question_version_id INTEGER, status TEXT, suitability_verified_at TEXT)',
            'CREATE TABLE question_choices (id INTEGER PRIMARY KEY, question_version_id INTEGER, body TEXT, '
                . 'is_correct INTEGER, explanation TEXT, sort_order INTEGER)',
            'CREATE TABLE question_group_versions (id INTEGER PRIMARY KEY, exam_version_id INTEGER, status TEXT)',
            'CREATE TABLE question_group_members (question_group_version_id INTEGER, question_version_id INTEGER, '
                . 'exam_question_id INTEGER, question_id INTEGER, position INTEGER)',
            'CREATE TABLE question_group_media (question_group_version_id INTEGER, media_asset_id INTEGER)',
            'CREATE TABLE media_assets (id INTEGER PRIMARY KEY, status TEXT, media_type TEXT, rights_notes TEXT, '
                . 'alt_text TEXT, content_hash BLOB)',
            "INSERT INTO certifications VALUES (1, '資格', 'PUBLISHED')",
            "INSERT INTO exam_versions VALUES (7, 1, '標準版', 'PUBLISHED'), (8, 1, '別試験版', 'PUBLISHED')",
            "INSERT INTO questions VALUES (9, 1, 'demo-question', 'PUBLISHED')",
            "INSERT INTO question_versions VALUES (20, 9, 1, 'SINGLE', '旧本文', '旧解説', 'BASIC', NULL, 0, "
                . "'PUBLISHED', 0, NULL), (21, 9, 2, 'SINGLE', '新本文', '新解説', 'BASIC', NULL, 1, 'PUBLISHED', 0, NULL)",
            "INSERT INTO exam_questions VALUES (31, 7, 9, 20, 'SUPERSEDED', NULL), (32, 7, 9, 21, 'ACTIVE', '2026-11-30 00:00:00')",
            "INSERT INTO question_choices VALUES (38, 20, '旧正解', 1, '', 3), (39, 20, '旧誤答', 0, '', 1), "
                . "(40, 21, '新誤答', 0, '', 2), (41, 21, '新正解', 1, '', 1)",
            ] as $sql
        ) {
            $connection->execute($sql);
        }
        $locator = new TableLocator();
        $locator->setConfig('ExamQuestions', ['connection' => $connection]);
        $locator->setConfig('QuestionChoices', ['connection' => $connection]);
        $reader = new QuestionReader($locator);

        $current = $reader->forNewExercise(7, 'demo-question');
        self::assertNotNull($current);
        self::assertSame('新本文', $current->beforeAnswer([41, 40])['body']);
        self::assertSame([41, 40], $current->newOrder(false));
        self::assertNull($reader->forNewExercise(8, 'demo-question'));
        self::assertNull($reader->forNewExercise(7, 'other-question'));
        self::assertNull($reader->forStartedSlot(7, 31, 21));
        self::assertNull($reader->forStartedSlot(8, 31, 20));

        $original = $reader->forStartedSlot(7, 31, 20);
        self::assertNotNull($original);
        self::assertSame('旧本文', $original->beforeAnswer([39, 38])['body']);
        self::assertTrue($original->grade([38])['correct']);
        self::assertSame([39, 38], $original->newOrder(true));

        $connection->execute('UPDATE question_versions SET content_hidden = 1 WHERE id = 20');
        self::assertNull($reader->forStartedSlot(7, 31, 20));
        $connection->execute('UPDATE question_versions SET content_hidden = 0 WHERE id = 20');
        $connection->execute("UPDATE exam_questions SET status = 'SUSPENDED' WHERE id = 31");
        self::assertNull($reader->forStartedSlot(7, 31, 20));

        $connection->execute("UPDATE question_versions SET status = 'DRAFT' WHERE id = 21");
        self::assertNull($reader->forNewExercise(7, 'demo-question'));
        self::assertNull($reader->forStartedSlot(7, 32, 21));
        $connection->execute("UPDATE question_versions SET status = 'PUBLISHED' WHERE id = 21");
        $connection->execute("UPDATE questions SET status = 'SUSPENDED' WHERE id = 9");
        self::assertNull($reader->forNewExercise(7, 'demo-question'));
        self::assertNull($reader->forStartedSlot(7, 32, 21));
        $connection->execute("UPDATE questions SET status = 'PUBLISHED' WHERE id = 9");
        $connection->execute("UPDATE exam_versions SET status = 'SUSPENDED' WHERE id = 7");
        self::assertNull($reader->forStartedSlot(7, 32, 21));
        $connection->execute("UPDATE exam_versions SET status = 'PUBLISHED' WHERE id = 7");
        $connection->execute("UPDATE certifications SET status = 'SUSPENDED' WHERE id = 1");
        self::assertNull($reader->forStartedSlot(7, 32, 21));
    }
}
