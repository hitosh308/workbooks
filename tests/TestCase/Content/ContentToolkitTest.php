<?php
declare(strict_types=1);

namespace App\Test\TestCase\Content;

use App\Service\Content\QuestionContent;
use Cake\Database\Connection;
use Cake\Database\StatementInterface;
use PHPUnit\Framework\TestCase;
use function ContentToolkit\prediction;

final class ContentToolkitTest extends TestCase
{
    public function testOfflineAcceptanceThroughCli(): void
    {
        $root = dirname(__DIR__, 3);
        $lines = [];
        $command = 'PHP_CLI=' . escapeshellarg(PHP_BINARY) . ' python3 -B '
            . escapeshellarg($root . '/tools/content/tests/acceptance.py') . ' 2>&1';
        exec($command, $lines, $status);
        $this->assertSame(0, $status, implode("\n", $lines));
        $this->assertSame(array_map(static fn($id) => sprintf('AC%02d PASS', $id), range(1, 24)), $lines);
    }

    public function testOfflineFixAcceptanceThroughCli(): void
    {
        $root = dirname(__DIR__, 3);
        $lines = [];
        $command = 'PHP_CLI=' . escapeshellarg(PHP_BINARY) . ' python3 -B '
            . escapeshellarg($root . '/tools/content/tests/fix_acceptance.py') . ' 2>&1';
        exec($command, $lines, $status);
        $this->assertSame(0, $status, implode("\n", $lines));
        $this->assertSame(array_map(static fn($id) => sprintf('FX-AC%02d PASS', $id), range(1, 15)), $lines);
    }

    public function testOfflineFix02AcceptanceThroughCli(): void
    {
        $root = dirname(__DIR__, 3);
        $lines = [];
        $command = 'PHP_CLI=' . escapeshellarg(PHP_BINARY) . ' python3 -B '
            . escapeshellarg($root . '/tools/content/tests/fix02_acceptance.py') . ' 2>&1';
        exec($command, $lines, $status);
        $this->assertSame(0, $status, implode("\n", $lines));
        $this->assertSame(array_map(static fn($id) => sprintf('FX2-AC%02d PASS', $id), range(1, 11)), $lines);
    }

    public function testOfflineFix03AcceptanceThroughCli(): void
    {
        $root = dirname(__DIR__, 3);
        $lines = [];
        $command = 'PHP_CLI=' . escapeshellarg(PHP_BINARY) . ' python3 -B '
            . escapeshellarg($root . '/tools/content/tests/fix03_acceptance.py') . ' 2>&1';
        exec($command, $lines, $status);
        $this->assertSame(0, $status, implode("\n", $lines));
        $this->assertSame(array_map(static fn($id) => sprintf('FX3-AC%02d PASS', $id), range(1, 7)), $lines);
    }

    public function testCnt122ThroughCli(): void
    {
        $root = dirname(__DIR__, 3);
        $lines = [];
        $command = 'PHP_CLI=' . escapeshellarg(PHP_BINARY) . ' python3 -B '
            . escapeshellarg($root . '/tools/content/tests/cnt122_acceptance.py') . ' 2>&1';
        exec($command, $lines, $status);
        $this->assertSame(0, $status, implode("\n", $lines));
        $this->assertSame(array_map(static fn($id) => sprintf('AC%02d PASS', $id), range(1, 8)), $lines);
    }

    public function testPreregistrationProductionAndIntake(): void
    {
        $root = dirname(__DIR__, 3);
        $lines = [];
        $command = 'PHP_CLI=' . escapeshellarg(PHP_BINARY) . ' python3 -B '
            . escapeshellarg($root . '/tools/content/tests/aut007_acceptance.py') . ' 2>&1';
        exec($command, $lines, $status);
        $this->assertSame(0, $status, implode("\n", $lines));
    }

    public function testWorkQueueReconcilesInterruptedTransfers(): void
    {
        $root = dirname(__DIR__, 3);
        $lines = [];
        $command = 'PHP_CLI=' . escapeshellarg(PHP_BINARY) . ' python3 -B '
            . escapeshellarg($root . '/tools/content/tests/aut008_work.py') . ' 2>&1';
        exec($command, $lines, $status);
        $this->assertSame(0, $status, implode("\n", $lines));
    }

    public function testPredictionAgainstDatabaseProjectionWithoutConnecting(): void
    {
        $root = dirname(__DIR__, 3);
        require_once $root . '/tools/content/production.php';
        $sample = json_decode(
            file_get_contents($root . '/tools/content/examples/output/content.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $q = $sample['questions'][0];
        $assets = ['clip' => ['external_provider' => 'YOUTUBE', 'external_media_id' => 'fixture1234',
            'rights_notes' => 'fixture']];
        foreach ([[], ['clip']] as $media) {
            $q['media'] = $media;
            $base = $this->createStub(StatementInterface::class);
            $fields = ['knowledge', 'question_type', 'difficulty', 'required_selection_count',
                'shuffle_enabled', 'body', 'explanation'];
            $base->method('fetch')->willReturn(array_intersect_key($q, array_flip($fields)));
            $statements = [$base];
            $metadata = $media ? [['code' => 'clip', 'digest' => null, 'alt_text' => null,
                'media_type' => 'VIDEO'] + $assets['clip']] : [];
            foreach ([$q['choices'], $q['sources'], $media ? [['clip']] : [], $metadata] as $rows) {
                $statement = $this->createStub(StatementInterface::class);
                $statement->method('fetchAll')->willReturn($rows);
                $statements[] = $statement;
            }
            $group = $this->createStub(StatementInterface::class);
            $group->method('fetch')->willReturn(false);
            $statements[] = $group;
            $db = $this->createStub(Connection::class);
            $db->method('execute')->willReturnOnConsecutiveCalls(...$statements);
            $this->assertSame(QuestionContent::hash($db, 731), prediction($q, $assets));
        }
    }
}
