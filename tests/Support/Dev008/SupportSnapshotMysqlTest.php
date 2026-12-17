<?php
declare(strict_types=1);

namespace App\Test\Support\Dev008;

use App\Service\Admin\AdminAuth;
use App\Service\Admin\AdminDenied;
use App\Service\Admin\ContentCatalog;
use App\Service\Admin\ContentChanges;
use App\Service\Content\AutContentArchive;
use App\Service\Content\AutContentPackage;
use App\Service\Content\AutPublication;
use App\Service\Content\AutQualityRule;
use App\Service\Content\AutRegistrationResults;
use App\Service\Content\ContentExport;
use App\Service\Content\ImportPackage;
use App\Service\Content\Publication;
use App\Service\Content\Queue\ApprovedProduction;
use App\Service\Content\Queue\BatchEvidence;
use App\Service\Content\Queue\BatchQueue;
use App\Service\Content\Queue\ProductionApprovals;
use App\Service\Content\Queue\ProductionConfigStore;
use App\Service\Content\Queue\ProductionQueue;
use App\Service\Content\Queue\ProductionSnapshot;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Content\Queue\QueueEvidenceArchive;
use App\Service\Content\Queue\QueueProfile;
use App\Service\Content\SupportSnapshot;
use App\Service\Drive\BatchCommands;
use App\Service\Drive\BatchFiles;
use App\Service\Drive\DriveFailure;
use App\Service\Drive\DriveRun;
use App\Service\Drive\DriveSettings;
use App\Service\Drive\ProductionConfigCommands;
use App\Service\Drive\ProductionProfiles;
use App\Service\Drive\SupportArchive;
use App\Service\Drive\SupportReceipts;
use App\Service\Drive\SupportRefresh;
use App\Service\MaterialImages;
use App\Test\TestCase\Service\Drive\DriveClientTest;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Database\Exception\QueryException;
use Cake\ORM\Locator\TableLocator;
use Closure;
use DateTimeImmutable;
use FilesystemIterator;
use Laminas\Diactoros\Stream;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use ReflectionClass;
use RuntimeException;
use StagingAutPreservation;
use ZipArchive;

final class SupportSnapshotMysqlTest extends DriveClientTest
{
    private const LIMIT = 33554432;

    private Connection $reader;
    private Connection $writer;
    private array $approvedRemote = [];
    private bool $loseHandoffReadback = false;
    private bool $loseDbCommit = false;

    protected function setUp(): void
    {
        parent::setUp();
        $socket = getenv('DEV004_MYSQL_SOCKET');
        $password = getenv('DEV004_MYSQL_PASSWORD');
        self::assertSame('dev004-isolated', getenv('APP_ENV'));
        self::assertMatchesRegularExpression('~\A/tmp/dev008-ci\.[A-Za-z0-9]+/socket/mysql\.sock\z~', $socket ?: '');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{40}\z/', $password ?: '');
        $config = [
            'driver' => Mysql::class, 'database' => 'dev004_sandbox', 'username' => 'dev004_sandbox',
            'password' => $password, 'persistent' => false, 'unix_socket' => $socket, 'timezone' => 'UTC',
        ];
        $this->reader = new Connection($config);
        $this->writer = new Connection($config);
    }

    public function testRefreshStagesMysqlArchiveAndReconcilesLostPatchResponse(): void
    {
        $this->assertMysqlArchiveUpdate($this->reader);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testApprovedQueueFreezesExactPairsAndRestoresOriginals(bool $formal): void
    {
        $this->profile(($formal ? ['approved_production_enabled' => '1', 'approved_input_file_id' => 'fixed-input',
            'registration_enabled' => '1', 'queue_registration_enabled' => '1'] : []) + [
            'support_enabled' => '1', 'queue_enabled' => '1', 'queue_file_id' => 'fixed-queue',
            'queue_sheet_id' => 'owner-sheet', 'queue_owner_email' => 'owner@example.invalid',
            'queue_worker_email' => 'worker@example.invalid', 'request_folder_id' => 'requests',
            'processed_folder_id' => 'processed', 'evidence_folder_id' => 'evidence',
            'results_sheet_id' => 'display', 'results_tab_id' => '42',
        ]);
        $scopes = [['sample-ai', '2026'], ['sample-ai', '2025'], ['sample-empty', '2026']];
        $rows = [ProductionQueue::INPUTS];
        $profiles = [ProductionProfiles::PROFILES];
        $allocations = [ProductionProfiles::ALLOCATIONS];
        $approvals = [];
        $entries = [];
        $db = $this->writer;
        try {
            foreach ($scopes as $i => [$certification, $exam]) {
                $id = 'fixture-' . $i;
                $topic = 'aut016b-topic-' . $i;
                $domain = 'aut016b-domain-' . $i;
                $db->execute("INSERT INTO knowledge_items (code,name,status,created,modified)
                    VALUES (?,?,'PUBLISHED',UTC_TIMESTAMP(),UTC_TIMESTAMP())", [$topic, $topic]);
                $db->execute(
                    "INSERT INTO exam_domains (exam_version_id,code,name,sort_order,status,created,modified)
                    SELECT e.id,?,?,99,'PUBLISHED',UTC_TIMESTAMP(),UTC_TIMESTAMP() FROM exam_versions e
                    JOIN certifications c ON c.id=e.certification_id WHERE c.code=? AND e.code=?",
                    [$domain, $domain, $certification, $exam],
                );
                $db->execute(
                    "INSERT INTO exam_domain_knowledge_items (exam_domain_id,knowledge_item_id)
                    SELECT d.id,k.id FROM exam_domains d JOIN knowledge_items k ON k.code=? WHERE d.code=?",
                    [$topic, $domain],
                );
                $source = 'aut016c-source-' . $i;
                $db->execute(
                    "INSERT INTO sources (code,title,source_type,publisher,url,status,created,modified)
                    VALUES (?,?,'DOCUMENT','fixture',?,'PUBLISHED',UTC_TIMESTAMP(),UTC_TIMESTAMP())",
                    [$source, $source, "https://example.invalid/$source"],
                );
                $db->execute(
                    "INSERT INTO exam_version_sources
                        (exam_version_id,exam_domain_id,source_id,reference_location,purpose,created,modified)
                    SELECT d.exam_version_id,d.id,s.id,'fixture section','SYLLABUS',UTC_TIMESTAMP(),UTC_TIMESTAMP()
                    FROM exam_domains d JOIN sources s ON s.code=? WHERE d.code=?",
                    [$source, $domain],
                );
                $rows[] = [$id, min($i, 1), $certification, $exam, 50, $id, true];
                $profiles[] = [$id, $certification, $exam, 'SINGLE_CHOICE', 4, true, 50];
                $allocations[] = [$id, $topic, json_encode([$domain]), 'STANDARD', $id, '["S1"]', 4];
                $approvals[] = $this->approvedIndex($certification, $exam, $i);
            }
            $profiles[] = [];
            $allocations[] = array_fill(0, count(ProductionProfiles::ALLOCATIONS), '');
            $allocations[] = ['fixture-0', 'aut016b-topic-0', '["aut016b-domain-0"]',
                'STANDARD', 'weighted fixture', '["2","10"]', 2];
            $this->exerciseApprovedQueue($rows, $profiles, $allocations, $approvals, $entries, $formal);
            $this->restoreApprovedQueue($entries);
        } finally {
            putenv('APP_ENV=dev004-isolated');
            if ($formal) {
                $this->removeApprovedDrafts();
            }
            $db->execute("DELETE FROM exam_version_sources WHERE source_id IN
                (SELECT id FROM sources WHERE code LIKE 'aut016c-source-%')");
            $db->execute("DELETE FROM sources WHERE code LIKE 'aut016c-source-%'");
            $db->execute("DELETE FROM exam_domain_knowledge_items WHERE exam_domain_id IN
                (SELECT id FROM exam_domains WHERE code LIKE 'aut016b-domain-%')");
            $db->execute("DELETE FROM exam_domains WHERE code LIKE 'aut016b-domain-%'");
            $db->execute("DELETE FROM knowledge_items WHERE code LIKE 'aut016b-topic-%'");
        }
    }

    /**
     * Pass the actual PHP-issued bytes to the shared production stages in the isolated Work fixture.
     *
     * @param array<string,mixed> $request
     * @param array<string,mixed> $official
     */
    private function exerciseApprovedSkill(array $request, array $official, ?string $scenario = null): string
    {
        $fixture = $this->private . '/fixture-work-' . $request['request_id'];
        self::assertTrue(mkdir($fixture, 0700));
        $this->write("$fixture/queue.json", $scenario === null ? json_encode([
            'format' => 'aut-drive-queue-3', 'state' => 'READY', 'number' => 1,
            'generation' => $request['generation'], 'environment' => $request['environment'],
            'request' => $request, 'official_examples' => $official,
        ], JSON_THROW_ON_ERROR) : $this->approvedRemote['fixed-queue']['body']);
        if ($scenario !== null) {
            $this->write("$fixture/production-input.zip", $this->approvedRemote['fixed-input']['body']);
            $this->write("$fixture/scenario", $scenario);
        }
        $support = ProductionSnapshot::supportPath($this->work, $request['support']);
        $script = ROOT . '/tools/content/tests/aut007_acceptance.py';
        exec(
            'python3 -B ' . escapeshellarg($script) . ' --approved-batch-fixture '
            . escapeshellarg($support) . ' ' . escapeshellarg($fixture) . ' 2>&1',
            $output,
            $status,
        );
        self::assertSame(0, $status, implode("\n", $output));
        if ($scenario !== null) {
            return $fixture;
        }
        $package = AutContentArchive::read("$fixture/completion.zip");
        $manifest = AutContentArchive::document($package['files']['manifest.json'], 'aut-content-3');
        self::assertSame($request['request_sha256'], $manifest['request_sha256']);
        self::assertSame($request['approval_sha256'], $manifest['approval_sha256']);
        self::assertSame(50, $manifest['counts']['passed']);
        $package = AutContentPackage::verify(
            "$fixture/completion.zip",
            'staging',
            $request['certification'],
            $request['exam'],
            $request['support']['manifest'],
            rule: AutQualityRule::BATCH,
            issuedFormat: ApprovedProduction::FORMAT,
        );
        $archive = new QueueEvidenceArchive("$fixture/evidence.zip", self::LIMIT);
        try {
            $proof = BatchEvidence::verify($archive, $request, BatchFiles::readSupport($support, $request['support'], self::LIMIT), $official, $package);
            self::assertSame($manifest['counts'], $proof->report['counts']);
        } finally {
            $archive->close();
        }

        return $fixture;
    }

    private function approvedIndex(string $certification, string $exam, int $number): array
    {
        $home = "$this->private/aut-official/$certification/$exam";
        self::assertTrue(mkdir($home, 0700, true));
        $public = $number !== 1;
        $source = ['id' => 'official', 'url' => 'https://example.invalid/aut016c-source-' . $number,
            'terms' => 'fixture rights',
            'edition' => 'fixture-' . $number, 'count' => 1, 'examples' => []];
        $example = ['id' => 'example', 'example_number' => '1', 'location' => 'fixture section'];
        if (!$public) {
            $example += ['revision' => 1, 'body' => 'Retained fictional example', 'choices' => ['row']];
        }
        $source['examples'][] = $example;
        if ($public) {
            $source += ['scope' => 'fixture', 'checked_at' => '2020-01-01T00:00:00Z', 'checked_by' => 'fixture',
                'result' => 'REFERENCE_PERMITTED'];
        } else {
            $bytes = 'Synthetic retained original';
            $sha = hash('sha256', $bytes);
            $source += ['acquired_at' => '2020-01-01T00:00:00Z', 'sha256' => $sha, 'size' => strlen($bytes),
                'original' => 'sha-' . $sha];
            $this->write($home . '/' . $source['original'], $bytes);
        }
        $index = ['format' => $public ? 'aut-official-public-reference-1' : 'aut-official-example-index-1',
            'status' => 'VERIFIED', 'certification' => $certification, 'exam' => $exam, 'basis' => 'fixture-' . $number,
            'acquired_at' => '2020-01-01T00:00:00Z', 'count' => 1, 'sources' => [$source]];
        QueueDocument::save($home . '/index.json', $index);

        return ['certification' => $certification, 'exam' => $exam, 'enabled' => true,
            'approval_ref' => 'APPROVED-' . $number, 'rule_version' => AutQualityRule::BATCH,
            'skill_commit' => str_repeat((string)$number, 40), 'starts_at' => '2020-01-01T00:00:00Z', 'stops_at' => null,
            'required_checks' => AutQualityRule::REQUIRED, 'media' => 'NONE', 'masters' => 'EXISTING_ONLY',
            'official_mode' => $public ? QueueProfile::PUBLIC_REFERENCE : QueueProfile::RETAINED_ORIGINAL,
            'official_index_sha256' => ImportPackage::digest($index)];
    }

    private function exerciseApprovedQueue(
        array $rows,
        array $profiles,
        array $allocations,
        array $approvals,
        array &$entries,
        bool $formal,
    ): void {
        $private = $this->private;
        $path = "$private/aut-batch-state.json";
        $approvalFile = "$private/" . ProductionApprovals::FILE;
        $configure = static fn(array $rows) => QueueDocument::save($approvalFile, [
            'format' => 'aut-production-approvals-1', 'environment' => 'staging', 'approvals' => $rows,
        ]);
        $configure($approvals);
        QueueDocument::save("$private/aut-queue-state.json", [
            'format' => 'aut-production-queue-1', 'environment' => 'staging', 'generation' => 'old-generation',
            'active' => null, 'last_day' => null, 'entries' => ['used' => ['state' => 'HELD',
                'request' => ['run_id' => 'run-' . str_repeat('f', 32)]]],
        ]);
        $profileData = ['format' => 'aut-queue-profile-3', 'environment' => 'staging', 'generation' => 'new-generation',
            'worker' => 'fixture-worker', 'method' => QueueProfile::WORK_PROCESS,
            'evidence_rule' => QueueProfile::EVIDENCE_RULE, 'production_source' => 'sheets',
            'rule_version' => AutQualityRule::BATCH, 'approval_ref' => AutQualityRule::BATCH_APPROVAL,
            'skill_commit' => str_repeat('f', 40), 'max_requested' => 50,
            'official_mode' => QueueProfile::PUBLIC_REFERENCE, 'official_index_sha256' => str_repeat('f', 64),
            'allocation' => [['knowledge' => 'unused', 'domains' => ['unused'], 'difficulty' => 'STANDARD',
                'choice_count' => 4, 'learning_goal' => 'legacy fixture', 'syllabus_ids' => ['S1'], 'weight' => 1]]];
        QueueDocument::save("$private/aut-queue-profile.json", $profileData);
        $settings = DriveSettings::load($private, 'staging');
        $profile = QueueProfile::load($private, $settings);
        $run = new DriveRun($private, 'staging');
        $run->exclusive(fn() => new BatchQueue($private, $profile, true));
        $version = '7';
        $rows[] = ['used', 0, 'sample-ai', '2026', 50, 'terminal', true];
        $originalRows = $rows;
        $this->useApprovedSheets($rows, $profiles, $allocations, $version);
        putenv('APP_ENV=staging');
        if ($formal) {
            $approvals = $this->configureApprovedProduction($run, $settings, $rows, $profiles, $allocations, $approvals, $version);
            $this->useApprovedExchange();
        }
        $database = $formal ? new class ($this->reader->config(), $this) extends Connection {
            public function __construct(array $config, private SupportSnapshotMysqlTest $test)
            {
                parent::__construct($config);
            }

            public function commit(): bool
            {
                $result = parent::commit();
                if ($result && !$this->inTransaction()) {
                    $this->test->afterApprovedCommit();
                }

                return $result;
            }
        } : $this->reader;
        putenv('APP_ENV=staging');
        $command = fn(string $name = 'queue-tick', array $input = [], bool $isolated = true, ?array $recovery = null) => $run->exclusive(fn() => (new BatchCommands(
            $private,
            $this->work,
            $settings,
            $run,
            $this->client(...),
            static fn() => $database,
            $profile,
            audit: static function (array $failure): void {
                self::fail(json_encode($failure, JSON_THROW_ON_ERROR));
            },
            isolatedApprovalPath: $isolated,
            isolatedRegistration: $formal,
            recoveryFixture: $recovery,
        ))->execute($name, $input));
        if (!$formal) {
            $this->failure('queue_plan_scope', fn() => $command(isolated: false));
        }
        foreach (
            [[], [['enabled' => false]], [['starts_at' => '2999-01-01T00:00:00Z']],
            [['stops_at' => '2020-01-02T00:00:00Z']]] as $override
        ) {
            $configure($override ? [$override[0] + $approvals[0], $approvals[1], $approvals[2]]
                : array_slice($approvals, 1));
            $this->failure('approval_scope', $command);
            self::assertNull(QueueDocument::read($path)['active']);
        }
        $configure($approvals);
        QueueDocument::save("$private/aut-queue.stop", ['test' => true]);
        $this->failure('queue_stopped', $command);
        unlink("$private/aut-queue.stop");
        $index = "$private/aut-official/sample-ai/2026/index.json";
        $original = QueueDocument::read($index);
        $other = QueueDocument::read("$private/aut-official/sample-empty/2026/index.json");
        QueueDocument::save($index, $other);
        $configure([['official_index_sha256' => ImportPackage::digest($other)] + $approvals[0],
            $approvals[1], $approvals[2]]);
        $this->failure('official_index', $command);
        $unconfirmed = ['status' => 'PENDING'] + $original;
        QueueDocument::save($index, $unconfirmed);
        $configure([['official_index_sha256' => ImportPackage::digest($unconfirmed)] + $approvals[0],
            $approvals[1], $approvals[2]]);
        $this->failure('official_index', $command);
        $configure($approvals);
        QueueDocument::save($index, ['basis' => 'modified'] + $original);
        $this->failure('official_index', $command);
        QueueDocument::save($index, $original);
        $legacyBytes = file_get_contents("$private/aut-queue-state.json");
        $topic = $allocations[1][1];
        $allocations[1][1] = $allocations[3][1];
        $this->failure($formal ? 'approval_production_input' : 'queue_plan_scope', $command);
        $allocations[1][1] = $topic;
        foreach ($approvals as $i => $approval) {
            if ($formal && $i === 0) {
                $this->loseHandoffReadback = true;
                self::assertTrue($this->failure('integrity', $command)->updateUnconfirmed);
                $interrupted = QueueDocument::read($path);
                self::assertSame('PREPARED', $interrupted['entries']['fixture-0']['state']);
                self::assertSame('{}', $this->approvedRemote['fixed-queue']['body']);
            }
            $entry = $command();
            $request = $entry['request'];
            self::assertSame($formal ? 'READY' : 'PREPARED', $entry['state']);
            self::assertSame($formal, $entry['published']);
            self::assertSame('fixture-' . $i, $request['request_id']);
            self::assertSame($approval['certification'], $request['certification']);
            self::assertSame($approval['exam'], $request['exam']);
            self::assertSame($approval['skill_commit'], $request['skill_commit']);
            self::assertSame($approval['approval_ref'], $request['approval_ref']);
            self::assertSame($approval['official_index_sha256'], $request['evidence_policy']['official_index_sha256']);
            self::assertSame(array_fill(0, 50, 'aut016b-topic-' . $i), array_column($request['plan'], 'knowledge'));
            $frozen = ApprovedProduction::restore($private, $this->work, $entry);
            self::assertSame($approval + ['environment' => 'staging'], $frozen['approval']);
            self::assertSame($version, $frozen['production']['original']['version']);
            self::assertSame('fixture-' . $i, $frozen['official']['basis']);
            $support = BatchFiles::readSupport(
                ProductionSnapshot::supportPath($this->work, $request['support']),
                $request['support'],
                $settings->maxBytes(),
            );
            self::assertContains('sample-ai', array_column($support['authoring']['questions'], 'certification'));
            if ($formal) {
                self::assertSame($i + 2, $this->approvedRemote['fixed-input']['version']);
                $entries[] = $this->receiveApprovedFixture($entry, $frozen['official'], $i, $command, $configure, $approvals);
                self::assertNull($command()['request'] ?? null);
                $state = QueueDocument::read($path);
                $state['last_day'] = '2020-01-01';
                QueueDocument::save($path, $state);
                continue;
            }
            $this->exerciseApprovedSkill($request, $frozen['official']);
            $configure([]);
            $version = (string)((int)$version + 1);
            $rows = [$originalRows[0], ...array_reverse(array_slice($originalRows, 1))];
            self::assertSame($entry, $command());
            self::assertSame($entry, $command('queue-state', ['request_id' => $request['request_id']], false));
            $this->failure('approval_path_inactive', fn() => $command('queue-register'));
            $rows = $originalRows;
            $rows[$i + 1][5] = 'changed condition';
            $this->failure('queue_request_changed', $command);
            $rows = [$originalRows[0], ...array_reverse(array_slice($originalRows, 1))];
            $entries[] = $entry;
            $configure($approvals);
            // Advance the isolated journal after terminal delivery without changing the process clock.
            $run->exclusive(function () use ($path, $private, $profile, $entry, $rows): void {
                $queue = new BatchQueue($private, $profile);
                $held = array_replace($entry, ['state' => 'HELD', 'sheet_pending' => false]);
                $queue->put($held);
                $queue->delivered($held);
                self::assertNull($queue->next($rows, new DateTimeImmutable(), true, true));
                $state = $queue->state();
                $state['last_day'] = '2020-01-01';
                QueueDocument::save($path, $state);
                $this->failure('queue_request_used', fn() => $queue->stage(
                    $entry['input'],
                    [],
                    [],
                    [],
                    DriveSettings::load($private, 'staging'),
                ));
            });
        }
        if ($formal) {
            foreach (['enabled' => false, 'stops_at' => '2020-01-02T00:00:00Z'] as $field => $new) {
                $id = 'fixture-' . str_replace('_', '-', $field);
                $rows[] = [$id, 0, 'sample-ai', '2026', 50, $id, true];
                $version = (string)((int)$version + 1);
                $issued = $command();
                $fixed = ApprovedProduction::restore($private, $this->work, $issued);
                $this->submitApprovedFixture($issued, $fixed['official'], 'one_pass');
                $configure([[$field => $new] + $approvals[0], $approvals[1], $approvals[2]]);
                $held = $command('queue-register');
                self::assertSame('HELD', $held['state']);
                self::assertSame('approval_inactive', $held['result']['error']);
                self::assertSame(0, $held['result']['counts']['registered']);
                self::assertSame(97, $this->countApprovedDrafts());
                $entries[] = $held;
                $state = QueueDocument::read($path);
                $state['last_day'] = '2020-01-01';
                QueueDocument::save($path, $state);
                $configure($approvals);
            }
        }
        self::assertSame($legacyBytes, file_get_contents("$private/aut-queue-state.json"));
        self::assertSame(['used'], QueueDocument::read($path)['used']);
        self::assertSame($formal ? 5 : 0, (int)$this->reader->execute('SELECT COUNT(*) FROM aut_registration_results')->fetchColumn(0));
    }

    /**
     * Prepare three synthetic settings through the owner commands and the server's read-only Sheets client.
     *
     * @param list<list<mixed>> $rows
     * @param list<list<mixed>> $profiles
     * @param list<list<mixed>> $allocations
     * @param list<array<string,mixed>> $approvals
     * @return list<array<string,mixed>>
     */
    private function configureApprovedProduction(
        DriveRun $run,
        DriveSettings $settings,
        array &$rows,
        array &$profiles,
        array &$allocations,
        array $approvals,
        string &$version,
    ): array {
        $private = $this->private;
        $approvalPath = "$private/" . ProductionApprovals::FILE;
        $statePath = "$private/aut-batch-state.json";
        $candidateRows = $allocations;
        $profiles = [ProductionProfiles::PROFILES];
        $allocations = [ProductionProfiles::ALLOCATIONS];
        unlink($approvalPath);
        $configured = [];
        $commands = new ProductionConfigCommands($private, ROOT, $settings, $this->client(...), fn() => $this->reader);
        $dry = fn(string $file): array => $run->exclusive(fn() => $commands->execute('production-config-dry-run', [$file]));
        $sha = trim((string)shell_exec('git rev-parse HEAD'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $sha);
        $savedQueue = $rows;
        $rows = [ProductionQueue::INPUTS, end($savedQueue)];
        foreach ($approvals as $i => $previous) {
            $pair = array_intersect_key($previous, ['certification' => true, 'exam' => true]);
            $home = "$private/aut-official/{$pair['certification']}/{$pair['exam']}";
            $index = QueueDocument::read("$home/index.json");
            unlink("$home/index.json");
            $id = "fixture-$i";
            $folder = "$private/candidate-$i";
            mkdir($folder, 0700);
            if ($i === 1) {
                $source =& $index['sources'][0];
                $this->write($folder . '/' . $source['original'], file_get_contents($home . '/' . $source['original']));
                unlink($home . '/' . $source['original']);
                unset($source['id']);
                $source += ['checked_at' => '2020-01-01T00:00:00Z', 'checked_by' => 'Synthetic test reviewer',
                    'result' => 'RETENTION_PERMITTED'];
                unset($source);
            }
            $approval = ['approval_ref' => $previous['approval_ref'], 'skill_commit' => $sha,
                'starts_at' => $previous['starts_at'], 'stops_at' => null];
            $data = $pair + [
                'format' => 'aut-production-config-1',
                'profile' => ['id' => $id, 'requested' => 50, 'question_type' => 'SINGLE_CHOICE', 'choice_count' => 4,
                    'rule_version' => AutQualityRule::BATCH, 'masters' => 'EXISTING_ONLY', 'media' => 'NONE'],
                'allocations' => [],
                'official' => ['mode' => $previous['official_mode'], 'sha256' => ImportPackage::digest($index),
                    'index' => $index],
                'approval_candidate' => $approval,
            ];
            foreach ($candidateRows as $row) {
                if (($row[0] ?? null) === $id) {
                    $domain = "aut016b-domain-$i";
                    $data['allocations'][] = [
                        'knowledge' => $row[1], 'domains' => [$domain], 'difficulty' => $row[3],
                        'learning_goal' => $row[4], 'syllabus_ids' => json_decode($row[5], true),
                        'weight' => $row[6], 'evidence' => [
                            ['source' => "aut016c-source-$i", 'domain' => $domain, 'location' => 'fixture section'],
                        ],
                    ];
                }
            }
            $file = "$folder/candidate.json";
            QueueDocument::save($file, $data);
            $before = is_file($approvalPath) ? file_get_contents($approvalPath) : null;
            $queueBytes = file_get_contents($statePath);
            $readTables = fn(): array => ProductionConfigCommands::master($this->reader, ...array_values($pair));
            $masters = $readTables();
            if ($i === 0) {
                $variant = "$folder/variant.json";
                $this->checkRejectedProductionConfig($dry, $variant, $data);
            }
            $plan = $dry($file);
            self::assertSame('ADD', $plan['operation'], json_encode($plan['issues']));
            self::assertSame(["aut016b-topic-$i" => 50], $plan['planned']['knowledge']);
            self::assertSame(['STANDARD' => 50], $plan['planned']['difficulty']);
            self::assertSame(["aut016b-domain-$i" => 50], $plan['planned']['domain']);
            self::assertSame($masters, $readTables());
            self::assertSame($queueBytes, file_get_contents($statePath));
            self::assertFileDoesNotExist("$home/index.json");
            self::assertSame($before, is_file($approvalPath) ? file_get_contents($approvalPath) : null);
            $review = "$folder/dry-run.json";
            QueueDocument::save($review, $plan);
            $args = [$file, $review, ...array_values($pair), $approval['approval_ref'], $approval['starts_at'], '-', $sha];
            $apply = fn(array $params): array => $run->exclusive(fn() => $commands->execute('production-config-apply', $params));
            $this->failure('queue_stop_required', fn() => $apply($args));
            $this->write("$private/aut-queue.stop", '');
            $this->failure('config_sheet_readback', fn() => $apply($args));
            $existingProfiles = $profiles;
            $existingAllocations = $allocations;
            foreach ($plan['sheet_edits']['Profiles'] as $edit) {
                $profiles[] = $edit['after'];
            }
            foreach ($plan['sheet_edits']['Allocations'] as $edit) {
                $allocations[] = $edit['after'];
            }
            $version = (string)((int)$version + 1);
            $this->failure('config_unapplied', fn() => $run->exclusive(fn() => $commands->execute('production-config-queue', [$file, $id, '1'])));
            if ($i === 0) {
                $wrong = $args;
                $wrong[4] = 'WRONG-OWNER-APPROVAL';
                $this->failure('config_owner_approval', fn() => $apply($wrong));
                $this->writer->execute("UPDATE exam_domains SET name = 'edit after dry run' WHERE code = 'aut016b-domain-0'");
                $this->failure('config_conflict', fn() => $apply($args));
                $this->writer->execute("UPDATE exam_domains SET name = code WHERE code = 'aut016b-domain-0'");
            }
            if ($i !== 0) {
                // A private subdirectory becomes unwritable after the journal is saved.
                chmod("$private/aut-official", 0500);
                try {
                    $apply($args);
                    self::fail('The interrupted apply should have failed.');
                } catch (RuntimeException) {
                    self::assertFileExists("$private/" . ProductionConfigStore::PENDING);
                } finally {
                    chmod("$private/aut-official", 0700);
                }
                unlink("$private/aut-queue.stop");
                $this->failure('queue_stopped', $run->admitQueue(...));
                $this->write("$private/aut-queue.stop", '');
                // Simulate an interruption after the index replacement and before approval publication.
                QueueDocument::save("$home/index.json", $index);
                if ($i === 1) {
                    $run->exclusive(fn() => (new ProductionConfigStore($private))->rollback());
                    self::assertFileDoesNotExist("$home/index.json");
                    self::assertSame($before, file_get_contents($approvalPath));
                }
            }
            $applied = $apply($args);
            self::assertSame('APPLIED', $applied['operation']);
            self::assertFileDoesNotExist("$private/" . ProductionConfigStore::PENDING);
            $configured[] = $applied['approval'];
            $bytes = file_get_contents($approvalPath);
            self::assertSame('UNCHANGED', $apply($args)['operation']);
            self::assertSame($bytes, file_get_contents($approvalPath));
            self::assertSame($configured, QueueDocument::read($approvalPath)['approvals']);
            self::assertSame($existingProfiles, array_slice($profiles, 0, count($existingProfiles)));
            self::assertSame($existingAllocations, array_slice($allocations, 0, count($existingAllocations)));
            self::assertSame($queueBytes, file_get_contents($statePath));
            self::assertSame('UNCHANGED', $dry($file)['operation']);
            if ($i === 0) {
                $data['allocations'][0]['weight'] = 6;
                QueueDocument::save($file, $data);
                $updated = $dry($file);
                self::assertSame('UPDATE', $updated['operation']);
                $edit = $updated['sheet_edits']['Allocations'][0];
                self::assertSame(4, $edit['before'][6]);
                self::assertSame(6, $edit['after'][6]);
                QueueDocument::save($review, $updated);
                $allocations[1] = $edit['after'];
                $version = (string)((int)$version + 1);
                $configured[$i] = $apply($args)['approval'];
                self::assertSame('UNCHANGED', $dry($file)['operation']);
            }
            $this->failure('queue_request_used', fn() => $run->exclusive(fn() => $commands->execute('production-config-queue', [$file, 'used', '1'])));
            $queue = fn(): array => $run->exclusive(fn() => $commands->execute('production-config-queue', [$file, $id, (string)min($i, 1)]));
            $new = $queue();
            self::assertSame('ADD', $new['operation']);
            $rows[] = $new['row'];
            $version = (string)((int)$version + 1);
            self::assertSame('READ_BACK', $queue()['operation']);
            self::assertSame($queueBytes, file_get_contents($statePath));
            unlink("$private/aut-queue.stop");
        }
        // Retain the real owner-generated row for the C2 issuance and registration exercise.
        $rows = [$rows[0], ...array_slice($rows, 2), $rows[1]];

        return $configured;
    }

    /**
     * @param \Closure(string):array<string,mixed> $dry
     * @param array<string,mixed> $valid
     */
    private function checkRejectedProductionConfig(Closure $dry, string $file, array $valid): void
    {
        $missing = $valid;
        $missing['allocations'][0]['evidence'][0]['source'] = 'UNKNOWN-SOURCE';
        QueueDocument::save($file, $missing);
        self::assertSame(['evidence_link', 'evidence_missing'], array_column($dry($file)['issues'], 'reason'));
        $unknown = $valid;
        $unknown['exam'] = $unknown['official']['index']['exam'] = 'ABSENT';
        $unknown['official']['sha256'] = ImportPackage::digest($unknown['official']['index']);
        QueueDocument::save($file, $unknown);
        self::assertSame([['reason' => 'master_pair']], $dry($file)['issues']);
        $badIndex = $valid;
        $badIndex['official']['index']['count'] = 500;
        QueueDocument::save($file, $badIndex);
        $this->failure('official_index', fn() => $dry($file));
        $badIndex['official']['sha256'] = ImportPackage::digest($badIndex['official']['index']);
        QueueDocument::save($file, $badIndex);
        $this->failure('official_index', fn() => $dry($file));
    }

    /** Simulate a lost response only after a real successful commit. */
    public function afterApprovedCommit(): void
    {
        if ($this->loseDbCommit) {
            $this->loseDbCommit = false;
            throw new RuntimeException('Fixture lost the DB commit response.');
        }
    }

    private function useApprovedSheets(
        array &$rows,
        array &$profiles,
        array &$allocations,
        string &$version,
    ): void {
        $this->override = static function (RequestInterface $request) use (&$rows, &$profiles, &$allocations, &$version) {
            if ($request->getMethod() !== 'GET') {
                return null;
            }
            $uri = $request->getUri();
            if ($uri->getHost() === 'sheets.googleapis.com') {
                return str_ends_with($uri->getPath(), '/values:batchGet')
                    ? [200, ['valueRanges' => [['range' => 'Profiles!A1:G4', 'values' => $profiles],
                        ['range' => 'Allocations!A1:G4', 'values' => $allocations]]]]
                    : [200, ['values' => $rows]];
            }
            $id = basename($uri->getPath());

            return match ($id) {
                'owner-sheet' => [200, ['id' => $id, 'trashed' => false, 'parents' => ['requests'],
                    'mimeType' => 'application/vnd.google-apps.spreadsheet', 'version' => $version,
                    'owners' => [['emailAddress' => 'owner@example.invalid']], 'capabilities' => ['canEdit' => false]]],
                'requests', 'evidence' => [200, ['id' => $id, 'trashed' => false, 'parents' => ['exchange'],
                    'mimeType' => DriveSettings::FOLDER]],
                'files' => [200, ['files' => []]],
                'results' => str_contains($uri->getQuery(), 'alt=media') ? [200, '{}']
                    : [200, ['id' => $id, 'trashed' => false, 'parents' => ['results-folder'], 'size' => '2',
                        'sha256Checksum' => hash('sha256', '{}'), 'mimeType' => DriveSettings::JSON, 'version' => '1',
                        'name' => 'results.json']],
                default => null,
            };
        };
    }

    private function useApprovedExchange(): void
    {
        $sheet = $this->override;
        $sheetRows = [['values' => array_map(static fn(string $name): array => [
            'userEnteredValue' => ['stringValue' => $name],
        ], BatchQueue::HEADER)]];
        $this->approvedRemote = [
            'fixed-queue' => ['name' => 'queue.json', 'parent' => 'requests', 'body' => '{}', 'version' => 1],
            'fixed-input' => ['name' => 'production-input.zip', 'parent' => 'requests',
                'body' => "PK\x05\x06" . str_repeat("\0", 18), 'version' => 1],
            'results' => ['name' => 'results.json', 'parent' => 'results-folder', 'body' => '{}', 'version' => 1],
        ];
        $this->write($this->work . '/queue-publication.json', json_encode([
            'environment' => 'staging', 'generation' => 'old-generation', 'confirmed' => [
                'id' => 'fixed-queue', 'size' => 2, 'sha256Checksum' => hash('sha256', '{}'),
                'version' => '1', 'mimeType' => DriveSettings::JSON,
            ],
        ], JSON_THROW_ON_ERROR));
        $this->override = function (RequestInterface $request) use ($sheet, &$sheetRows): ?array {
            $uri = $request->getUri();
            $id = basename($uri->getPath());
            if ($uri->getHost() === 'sheets.googleapis.com' && $id === 'display:batchUpdate') {
                $sheetRows = json_decode((string)$request->getBody(), true, flags: JSON_THROW_ON_ERROR)['requests'][0]['updateCells']['rows'];

                return [200, '{}'];
            }
            if ($id === 'display') {
                return $uri->getHost() === 'sheets.googleapis.com'
                    ? [200, ['sheets' => [['properties' => ['sheetId' => 42, 'title' => 'ResultsV2'],
                        'data' => [['rowData' => $sheetRows]]]]]]
                    : [200, ['id' => $id, 'trashed' => false, 'parents' => ['requests'], 'version' => '1',
                        'mimeType' => 'application/vnd.google-apps.spreadsheet', 'capabilities' => ['canEdit' => true],
                        'owners' => [['emailAddress' => 'owner@example.invalid']]]];
            }
            if ($id === 'files') {
                parse_str($uri->getQuery(), $query);
                $files = [];
                foreach ($this->approvedRemote as $fileId => $file) {
                    if (
                        !isset($file['run']) || !str_contains($query['q'], "'{$file['parent']}'")
                        || (!str_contains($query['q'], "'run-'") && !str_contains($query['q'], $file['run']))
                    ) {
                        continue;
                    }
                    $files[] = $this->approvedMetadata($fileId, $file);
                }

                return [200, ['files' => $files]];
            }
            if (!isset($this->approvedRemote[$id])) {
                return $sheet($request);
            }
            $file = &$this->approvedRemote[$id];
            if ($request->getMethod() === 'PATCH') {
                self::assertArrayNotHasKey('run', $file);
                $file['body'] = (string)$request->getBody();
                $file['version']++;

                return [200, '{}'];
            }
            if (str_starts_with($uri->getQuery(), 'alt=media')) {
                if ($id === 'fixed-input' && $file['version'] === 2 && $this->loseHandoffReadback) {
                    $this->loseHandoffReadback = false;

                    return [200, 'interrupted transfer'];
                }

                return [200, $file['body']];
            }

            return [200, $this->approvedMetadata($id, $file)];
        };
    }

    /** @param array<string,mixed> $file */
    private function approvedMetadata(string $id, array $file): array
    {
        return ['id' => $id, 'trashed' => false, 'name' => $file['name'], 'parents' => [$file['parent']],
            'size' => (string)strlen($file['body']), 'sha256Checksum' => hash('sha256', $file['body']),
            'mimeType' => str_ends_with($file['name'], '.zip') ? DriveSettings::ZIP : DriveSettings::JSON,
            'version' => (string)$file['version'], 'createdTime' => $file['created'] ?? '2026-01-01T00:00:00Z',
            'owners' => [['emailAddress' => 'worker@example.invalid']],
            'lastModifyingUser' => ['emailAddress' => 'worker@example.invalid']];
    }

    private function receiveApprovedFixture(
        array $entry,
        array $official,
        int $idx,
        Closure $command,
        Closure $configure,
        array $approvals,
    ): array {
        $this->submitApprovedFixture($entry, $official, ['full', 'recovery', 'all_fail'][$idx]);
        if ($idx === 0) {
            QueueDocument::save($this->private . '/aut-queue.stop', ['test' => true]);
            $this->failure('queue_stopped', fn() => $command('queue-register'));
            unlink($this->private . '/aut-queue.stop');
            $this->writer->execute("CREATE TRIGGER aut016c2_rollback BEFORE INSERT ON aut_preregistration_reviews
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated fault'");
            try {
                try {
                    $attempt = $command('queue-register');
                    self::fail('Expected DB fault, got ' . $attempt['state'] . ' / ' . ($attempt['error'] ?? '')
                        . ' / ' . json_encode(array_column($attempt['attempts'], 'error'), JSON_THROW_ON_ERROR));
                } catch (DriveFailure $failure) {
                    self::assertSame('database_retry', $failure->category);
                }
                self::assertSame(0, $this->reader->execute('SELECT COUNT(*) FROM aut_registration_results')->fetchColumn(0));
                self::assertSame(0, $this->countApprovedDrafts());
            } finally {
                $this->writer->execute('DROP TRIGGER aut016c2_rollback');
            }
            $this->loseDbCommit = true;
        }
        if ($idx === 0) {
            $name = $this->writer->execute("SELECT name FROM certifications WHERE code='sample-empty'")->fetchColumn(0);
            $this->writer->execute("UPDATE certifications SET name='Change after production' WHERE code='sample-empty'");
            try {
                $done = $command('queue-register');
            } finally {
                $this->writer->execute("UPDATE certifications SET name=? WHERE code='sample-empty'", [$name]);
            }
        } elseif ($idx === 1) {
            $done = $this->recoverApprovedFixture($command, $configure, $approvals);
        } else {
            $done = $command('queue-register');
        }
        self::assertSame($idx === 2 ? 'HELD' : 'DONE', $done['state'], json_encode($done, JSON_UNESCAPED_UNICODE));
        self::assertSame([50, 47, 0][$idx], $done['counts']['passed']);
        self::assertFalse($this->loseDbCommit);
        self::assertSame(50, $done['counts']['produced']);
        self::assertSame([0, 2, 50][$idx], $done['counts']['failed']);
        self::assertSame([50, 97, 97][$idx], $this->countApprovedDrafts());
        self::assertSame('IDLE', $command('queue-register')['state']);
        self::assertSame([50, 97, 97][$idx], $this->countApprovedDrafts());
        if ($idx === 2) {
            self::assertArrayNotHasKey('result', $done);

            return $done;
        }
        $this->checkApprovedDrafts($done, $idx, $configure, $approvals);

        return $done;
    }

    /** @return array<string,mixed> Recovered queue entry. */
    private function recoverApprovedFixture(Closure $command, Closure $configure, array $approvals): array
    {
        $configure([$approvals[0], ['enabled' => false] + $approvals[1], $approvals[2]]);
        $held = $command('queue-register');
        self::assertSame('approval_inactive', $held['error']);
        self::assertSame(50, $this->countApprovedDrafts());

        // Recreate the old regression's terminal receipt in the isolated DB and emulated Drive.
        $journal = $this->private . '/aut-batch-state.json';
        $id = $held['request']['request_id'];
        $old = array_replace($held['result'], ['error' => 'support_stale']);
        $oldId = $old['result_id'];
        $this->writer->execute("UPDATE aut_registration_results SET result=JSON_SET(result,'$.error','support_stale')
            WHERE id=?", [$oldId]);
        $state = QueueDocument::read($journal);
        $state['entries'][$id]['result'] = $state['checkpoint'] = $old;
        $state['entries'][$id]['error'] = $old['error'];
        QueueDocument::save($journal, $state);
        $remote = QueueDocument::decode($this->approvedRemote['results']['body']);
        $remote['results'][1] = $old;
        $this->approvedRemote['results']['body'] = json_encode($remote, JSON_THROW_ON_ERROR);
        $target = [
            'request' => array_intersect_key($held['request'], array_flip([
                'request_id', 'run_id', 'environment', 'certification', 'exam',
            ])),
            'attempt_id' => $held['attempt_id'], 'package_id' => $held['package_id'],
            'completion' => array_intersect_key($held['completion'], ['id' => true, 'sha256Checksum' => true]),
            'evidence' => array_intersect_key($held['evidence'], ['id' => true, 'sha256Checksum' => true]),
            'counts' => ['requested' => 50, 'produced' => 50, 'passed' => 47, 'held' => 1, 'failed' => 2],
            'result_id' => $oldId,
        ];
        $recover = fn() => $command('queue-recover-aut-req-011', recovery: $target);
        $this->failure('recovery_selection', fn() => $command('queue-recover-aut-req-011'));
        self::assertSame('IDLE', $command('queue-register')['state']);
        $this->failure('approval_inactive', $recover);
        $configure($approvals);

        $evidence = $target['evidence']['id'];
        $original = $this->approvedRemote[$evidence]['body'];
        $this->approvedRemote[$evidence]['body'] .= 'changed';
        $this->failure('changed', $recover);
        $this->approvedRemote[$evidence]['body'] = $original;
        $this->writer->execute("CREATE TRIGGER aut016_recovery_rollback BEFORE INSERT ON aut_preregistration_reviews
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated recovery fault'");
        try {
            $this->failure('database_retry', $recover);
            self::assertSame($old, AutRegistrationResults::previous($this->reader, $target['completion']['sha256Checksum']));
            self::assertSame(50, $this->countApprovedDrafts());
        } finally {
            $this->writer->execute('DROP TRIGGER aut016_recovery_rollback');
        }
        $this->loseDbCommit = true;
        $exchange = $this->override;
        $this->override = static fn(RequestInterface $http) => str_ends_with($http->getUri()->getPath(), '/display:batchUpdate')
            ? [503, 'unavailable'] : $exchange($http);
        try {
            $this->failure('transport', $recover);
            $pending = QueueDocument::read($journal)['entries'][$id];
            self::assertSame('DONE', $pending['state']);
            self::assertFalse($pending['results_pending']);
            self::assertTrue($pending['sheet_pending']);
        } finally {
            $this->override = $exchange;
        }
        $done = $recover();
        self::assertSame($pending['result'], $done['result']);
        self::assertSame($oldId, $done['result']['recovered_from_result_id']);
        self::assertSame(47, $done['result']['counts']['registered']);
        $productionIds = $this->reader->execute(
            'SELECT production_id FROM aut_preregistration_reviews WHERE result_id=?',
            [$done['result']['result_id']],
        )->fetchAll('num');
        self::assertSame(47, count($productionIds));
        foreach (['P0001', 'P0002', 'P0003'] as $excluded) {
            self::assertNotContains([$excluded], $productionIds);
        }
        self::assertSame($done, $recover());
        self::assertSame($old, AutRegistrationResults::byId($this->reader, $oldId));
        $ledger = QueueDocument::decode($this->approvedRemote['results']['body'])['results'];
        self::assertSame($old, $ledger[1]);
        self::assertSame($done['result'], $ledger[2]);
        $saved = QueueDocument::read($journal);
        self::assertNull($saved['active']);
        $sheet = array_combine(BatchQueue::HEADER, $saved['sheet'][array_search($id, array_column($saved['sheet'], 0), true)]);
        self::assertSame('DONE', $sheet['state']);
        self::assertSame(47, $sheet['registered']);
        self::assertSame($done['result']['result_id'], $sheet['result_id']);
        self::assertFalse($done['results_pending']);
        self::assertFalse($done['sheet_pending']);

        return $done;
    }

    private function submitApprovedFixture(array $entry, array $official, string $scenario): void
    {
        $request = $entry['request'];
        $root = $this->exerciseApprovedSkill($request, $official, $scenario);
        if ($scenario === 'full') {
            $this->rejectChangedApprovedFixture($root, $request, $official);
        }
        $identity = QueueDocument::read("$root/run.json")['request'];
        foreach (['completion' => 'pending', 'evidence' => 'evidence'] as $role => $parent) {
            if (is_file("$root/$role.zip")) {
                $this->approvedRemote[$role . '-' . $request['request_id']] = [
                    'name' => $request['run_id'] . '-' . $identity['attempt_id'] . "-$role.zip", 'run' => $request['run_id'],
                    'parent' => $parent, 'version' => 1, 'created' => BatchQueue::now(),
                    'body' => file_get_contents("$root/$role.zip"),
                ];
            }
        }
    }

    private function rejectChangedApprovedFixture(string $root, array $request, array $official): void
    {
        try {
            AutContentPackage::verify(
                "$root/completion.zip",
                'staging',
                'sample-empty',
                '2026',
                $request['support']['manifest'],
                rule: AutQualityRule::BATCH,
                issuedFormat: ApprovedProduction::FORMAT,
            );
            self::fail('Accepted a completion for a different scope.');
        } catch (AdminDenied $failure) {
            self::assertSame(422, $failure->getCode());
        }
        $package = AutContentPackage::verify(
            "$root/completion.zip",
            'staging',
            $request['certification'],
            $request['exam'],
            $request['support']['manifest'],
            rule: AutQualityRule::BATCH,
            issuedFormat: ApprovedProduction::FORMAT,
        );
        $support = BatchFiles::readSupport("$root/support.zip", $request['support'], self::LIMIT);
        foreach (['result.json' => 'evidence_hash', 'comparison' => 'evidence_member'] as $member => $reason) {
            $changed = "$root/changed.zip";
            self::assertTrue(copy("$root/evidence.zip", $changed));
            $zip = new ZipArchive();
            self::assertTrue($zip->open($changed));
            if ($member === 'comparison') {
                $index = QueueDocument::decode($zip->getFromName('external-evidence.json'));
                self::assertTrue($zip->deleteName('objects/' . $index['comparison']['reference']));
            } else {
                self::assertTrue($zip->addFromString($member, '{}'));
            }
            self::assertTrue($zip->close());
            $archive = new QueueEvidenceArchive($changed, self::LIMIT);
            try {
                $this->failure($reason, fn() => BatchEvidence::verify($archive, $request, $support, $official, $package));
            } finally {
                $archive->close();
            }
        }
    }

    private function countApprovedDrafts(): int
    {
        return (int)$this->reader->execute("SELECT COUNT(*) FROM question_versions v
            JOIN knowledge_items k ON k.id=v.knowledge_item_id WHERE k.code LIKE 'aut016b-topic-%'")->fetchColumn(0);
    }

    private function checkApprovedDrafts(array $entry, int $idx, Closure $configure, array $approvals): void
    {
        $request = $entry['request'];
        $result = $entry['result'];
        $bindings = $this->reader->execute('SELECT c.code certification, e.code exam, d.code domain,
            k.code knowledge, s.code source, v.status version_status, i.status inclusion_status
            FROM aut_preregistration_reviews r JOIN question_versions v ON v.id=r.question_version_id
            JOIN exam_questions i ON i.id=r.exam_question_id JOIN exam_versions e ON e.id=i.exam_version_id
            JOIN certifications c ON c.id=e.certification_id JOIN knowledge_items k ON k.id=v.knowledge_item_id
            JOIN exam_question_domains ed ON ed.exam_question_id=i.id JOIN exam_domains d ON d.id=ed.exam_domain_id
            JOIN question_version_sources qs ON qs.question_version_id=v.id JOIN sources s ON s.id=qs.source_id
            WHERE r.result_id=?', [$result['result_id']])->fetchAll('assoc');
        self::assertSame(array_fill(0, $result['counts']['registered'], [
            'certification' => $request['certification'], 'exam' => $request['exam'], 'domain' => 'aut016b-domain-' . $idx,
            'knowledge' => 'aut016b-topic-' . $idx, 'source' => 'aut016c-source-' . $idx,
            'version_status' => 'DRAFT', 'inclusion_status' => 'DRAFT',
        ]), $bindings);
        $old = getenv('AUT_QUALITY_APPROVED_RULE_V2');
        $panel = fn() => (new AutPublication($this->reader, isolatedPrivate: $this->private))
            ->dashboard((int)$result['result_id'], PHP_INT_MAX, 1, true);
        try {
            putenv('AUT_QUALITY_APPROVED_RULE_V2=' . json_encode(['publication_holds' => []], JSON_THROW_ON_ERROR));
            $configure([]);
            $page = $panel();
            self::assertSame($result['counts']['registered'], $page['counts']['pending'], json_encode(
                array_column($page['rows'], 'blocked'),
                JSON_UNESCAPED_UNICODE,
            ));
            putenv('AUT_QUALITY_APPROVED_RULE_V2=' . json_encode(['publication_holds' => [$entry['package_id']]], JSON_THROW_ON_ERROR));
            self::assertSame($result['counts']['registered'], $panel()['counts']['held']);
            if ($idx === 0) {
                $this->exerciseApprovedPublication($result, $page['rows'][0]);
            }
        } finally {
            $configure($approvals);
            putenv($old === false ? 'AUT_QUALITY_APPROVED_RULE_V2' : 'AUT_QUALITY_APPROVED_RULE_V2=' . $old);
        }
    }

    private function exerciseApprovedPublication(array $result, array $row): void
    {
        $db = $this->reader;
        $db->begin();
        try {
            $auth = new AdminAuth($db);
            $oneTime = $auth->provision('init', 'aut016-owner');
            $password = bin2hex(random_bytes(24));
            $auth->change($auth->login('aut016-owner', $oneTime), $oneTime, $password);
            $token = $auth->login('aut016-owner', $password);
            $publication = new Publication($db, new AutPublication($db, isolatedPrivate: $this->private));
            $version = (int)$row['question_version_id'];
            $input = ['result' => $result['result_id'], 'selected' => ["$version:" . $row['basis']['revision']],
                'parents' => [$version => '1']];
            $approve = static fn(string $current) => $auth->importOperation(
                $token,
                'quality-aut-publish',
                static fn(int $owner) => $publication->approveAut($input, $owner),
                password: $current,
                targetType: 'publication_event',
                ownerOnly: true,
            );
            try {
                $approve($password);
                self::fail('Published a held package.');
            } catch (AdminDenied $failure) {
                self::assertStringContainsString('公開保留', $failure->getMessage());
            }
            putenv('AUT_QUALITY_APPROVED_RULE_V2={"publication_holds":[]}');
            $original = "$this->work/in-batch-" . $result['approved_production']['evidence_sha256'] . '.zip';
            $raw = file_get_contents($original);
            $this->write($original, 'damaged historical evidence');
            try {
                $approve($password);
                self::fail('Published a package without intact historical evidence.');
            } catch (AdminDenied $failure) {
                self::assertStringContainsString('発行時承認', $failure->getMessage());
            } finally {
                $this->write($original, $raw);
            }
            try {
                $approve('wrong password');
                self::fail('Published without OWNER reauthentication.');
            } catch (AdminDenied $failure) {
                self::assertSame(401, $failure->getCode());
            }
            self::assertNotEmpty($approve($password)['group']);
            $published = $db->execute(
                'SELECT v.status,v.approved_quality_review_id,v.question_id,q.certification_id
                FROM question_versions v JOIN questions q ON q.id=v.question_id WHERE v.id=?',
                [$version],
            )->fetch('assoc');
            self::assertSame('PUBLISHED', $published['status']);
            $review = (int)$published['approved_quality_review_id'];
            $owner = (int)$db->execute("SELECT id FROM admins WHERE login_id='aut016-owner'")->fetchColumn(0);
            $catalog = new ContentCatalog($db, new TableLocator());
            $state = $catalog->detail('questions', (int)$published['certification_id'], (int)$published['question_id']);
            $auth->changeContent($token, new ContentChanges($db, $catalog), 'questions', 'stop-version', [
                'cert' => (string)$published['certification_id'], 'id' => (string)$published['question_id'],
                'target' => (string)$version, 'exam' => '0', 'current' => $password, 'reason' => 'maintenance',
                'revision' => ContentCatalog::revision($state, 'stop-version', $version, 0),
            ]);
            $status = fn() => $db->execute('SELECT status FROM question_versions WHERE id=?', [$version])->fetchColumn(0);
            self::assertSame('SUSPENDED', $status());
            $publication->change('republish', ['selected' => [$review],
                'revision' => [$review => $publication->autMaintenance($review)['revision']],
                'reason' => 'fixture'], $owner, true);
            self::assertSame('PUBLISHED', $status());
        } finally {
            $db->rollback(true);
        }
    }

    private function removeApprovedDrafts(): void
    {
        $db = $this->writer;
        $db->execute("DELETE FROM aut_preregistration_reviews WHERE result_id IN
            (SELECT id FROM aut_registration_results WHERE request_id LIKE 'fixture-%')");
        $db->execute("DELETE FROM aut_registration_results WHERE request_id LIKE 'fixture-%'");
        $questions = $db->execute("SELECT DISTINCT v.question_id FROM question_versions v
            JOIN knowledge_items k ON k.id=v.knowledge_item_id WHERE k.code LIKE 'aut016b-topic-%'")->fetchAll('num');
        if (!$questions) {
            return;
        }
        $ids = implode(',', array_map('intval', array_column($questions, 0)));
        $versions = "(SELECT id FROM question_versions WHERE question_id IN ($ids))";
        $db->execute("DELETE FROM exam_question_domains WHERE exam_question_id IN
            (SELECT id FROM exam_questions WHERE question_id IN ($ids))");
        $db->execute("DELETE FROM exam_questions WHERE question_id IN ($ids)");
        $db->execute("DELETE FROM question_choices WHERE question_version_id IN $versions");
        $db->execute("DELETE FROM question_version_sources WHERE question_version_id IN $versions");
        $db->execute("DELETE FROM question_versions WHERE question_id IN ($ids)");
        $db->execute("DELETE FROM questions WHERE id IN ($ids)");
    }

    private function restoreApprovedQueue(array $entries): void
    {
        require_once ROOT . '/bin/deploy-staging-aut.php';
        $private = $this->private;
        $capture = "$private/deploy-aut";
        $restored = "$private/restored";
        self::assertTrue(mkdir($capture, 0700));
        self::assertTrue(mkdir("$restored/drive-work", 0700, true));
        $reflection = new ReflectionClass(StagingAutPreservation::class);
        $backup = $reflection->newInstanceWithoutConstructor();
        foreach (['root' => "$private/app", 'private' => $private, 'output' => $capture] as $key => $value) {
            $reflection->getProperty($key)->setValue($backup, $value);
        }
        $sources = $reflection->getMethod('sources')->invoke($backup);
        self::assertArrayHasKey("$private/" . ProductionApprovals::FILE, $sources);
        self::assertArrayHasKey("$private/aut-official/sample-ai/2025/index.json", $sources);
        self::assertCount(1, glob("$private/aut-official-original-*"));
        $reflection->getMethod('captureLocal')->invoke($backup, $sources);
        $archive = $capture;
        $restic = getenv('AUT016B_RESTIC');
        if ($restic !== false) {
            $pass = "$private/restic-password";
            $this->write($pass, bin2hex(random_bytes(32)));
            $command = [$restic, '--no-cache', '--repo', "$private/restic-repo", '--password-file', $pass];
            $this->restic([...$command, 'init']);
            $this->restic([...$command, 'backup', $capture]);
            $readback = "$private/readback";
            $this->restic([...$command, 'restore', 'latest:' . $capture, '--verify', '--target', $readback]);
            $archive = $readback;
        }
        foreach ($sources as $from => $sha) {
            $relative = substr($from, strlen($private));
            $to = $restored . $relative;
            if (!is_dir(dirname($to))) {
                self::assertTrue(mkdir(dirname($to), 0700, true));
            }
            $body = file_get_contents("$archive/blob-$sha");
            self::assertIsString($body);
            self::assertSame($sha, hash('sha256', $body));
            $this->write($to, $body);
        }
        $restoredJournal = QueueDocument::read("$restored/aut-batch-state.json");
        foreach ($entries as $entry) {
            $id = $entry['request']['request_id'];
            $historical = $restoredJournal['entries'][$id];
            self::assertSame($entry['published'] ? $entry['state'] : 'HELD', $historical['state']);
            self::assertSame(
                ApprovedProduction::restore($private, $this->work, $entry),
                ApprovedProduction::restore($restored, "$restored/drive-work", $historical),
            );
            if (isset($entry['result']) && $entry['result']['status'] === 'REGISTERED') {
                $old = getenv('AUT_QUALITY_APPROVED_RULE_V2');
                try {
                    putenv('AUT_QUALITY_APPROVED_RULE_V2={"publication_holds":[]}');
                    $panel = new AutPublication($this->reader, isolatedPrivate: $restored);
                    $result = $entry['result'];
                    self::assertSame(
                        $result['counts']['registered'],
                        $panel->dashboard((int)$result['result_id'], PHP_INT_MAX, 1, true)['counts']['pending'],
                    );
                } finally {
                    putenv($old === false ? 'AUT_QUALITY_APPROVED_RULE_V2' : 'AUT_QUALITY_APPROVED_RULE_V2=' . $old);
                }
            }
        }
        // Restoring historical requests does not depend on the live approval or live per-pair index.
        unlink("$restored/" . ProductionApprovals::FILE);
        unlink("$restored/aut-official/sample-ai/2025/index.json");
        $entry = $restoredJournal['entries']['fixture-1'];
        $restore = fn() => ApprovedProduction::restore($restored, "$restored/drive-work", $entry);
        self::assertSame('fixture-1', $restore()['official']['basis']);
        $retained = glob("$restored/aut-official-original-*")[0];
        $bytes = file_get_contents($retained);
        $this->write($retained, 'modified');
        $this->failure('official_original', $restore);
        unlink($retained);
        $this->failure('official_original', $restore);
        $this->write($retained, $bytes);
        $receipt = $entry['request']['support'];
        $support = ProductionSnapshot::supportPath("$restored/drive-work", $receipt);
        $bytes = file_get_contents($support);
        $this->write($support, 'modified');
        $this->failure('support_integrity', $restore);
        unlink($support);
        $this->failure('support_integrity', $restore);
        $this->write($support, $bytes);
        $sha = $entry['production_ref']['sha256'];
        $fixed = "$restored/aut-production-$sha.json";
        $bytes = file_get_contents($fixed);
        $this->write($fixed, '{}');
        $this->failure('queue_storage', $restore);
        unlink($fixed);
        $this->failure('queue_storage', $restore);
        $this->write($fixed, $bytes);
        $entry['request']['approval_ref'] = 'OTHER-APPROVAL';
        $this->failure('queue_request_changed', fn() => ApprovedProduction::restore($restored, "$restored/drive-work", $entry));
        unset($entry['request']['request_sha256']);
        $entry['request']['request_sha256'] = ImportPackage::digest($entry['request']);
        $this->failure('approval_identity', fn() => ApprovedProduction::restore($restored, "$restored/drive-work", $entry));
    }

    private function restic(array $arguments): void
    {
        $process = proc_open($arguments, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process), $output);
    }

    #[TestWith(['before_patch', false, 0])]
    #[TestWith(['uncommitted', false, 1])]
    #[TestWith(['committed', true, 1])]
    public function testDailySupportRecoveryKeepsTheSameSnapshot(
        string $fault,
        bool $committed,
        int $firstPatches,
    ): void {
        $this->profile(['support_enabled' => '1', 'max_attempts' => '1']);
        $run = new DriveRun($this->private, 'staging');
        $settings = DriveSettings::load($this->private, 'staging');
        $pending = $this->work . '/' . SupportRefresh::PENDING;
        $previous = $this->results;
        $previousLocal = file_get_contents($this->work . '/support.zip');
        $projection = ['format' => 'aut-comparison-2', 'cutoff' => BatchQueue::now(), 'counts' => [], 'rows' => []];
        $dbReads = 0;
        $prepared = [];
        $refresh = function () use ($run, $settings, $projection, &$dbReads, &$prepared): array {
            return $run->exclusive(function () use ($run, $settings, $projection, &$dbReads, &$prepared): array {
                return SupportRefresh::run(
                    $settings,
                    $run,
                    $this->work,
                    function () use (&$dbReads): Connection {
                        $dbReads++;

                        return $this->reader;
                    },
                    $this->client(...),
                    static function (array $manifest) use (&$prepared): void {
                        $prepared[] = $manifest['snapshot_id'];
                    },
                    $projection,
                );
            });
        };
        $this->override = function (RequestInterface $http) use ($fault, $pending): ?array {
            if (
                $http->getMethod() === 'GET' && basename($http->getUri()->getPath()) === 'support'
                && ($fault === 'before_patch' ? is_file($pending) : $this->patches > 0)
            ) {
                return [503, 'fixture response'];
            }

            return null;
        };
        $this->disconnect = true;
        $this->commit = $committed;
        self::assertTrue($this->failure('transport', $refresh)->retryable);
        self::assertSame($firstPatches, $this->patches);
        self::assertSame($previousLocal, file_get_contents($this->work . '/support.zip'));
        self::assertFileExists($pending);
        $candidate = file_get_contents($pending);
        self::assertIsString($candidate);
        $snapshot = $prepared[0];
        self::assertFileDoesNotExist($this->work . '/support-issuance-' . $snapshot . '.json');
        self::assertSame($committed ? $candidate : $previous, $this->results);

        $this->override = null;
        $this->disconnect = false;
        $this->commit = true;
        if ($fault === 'before_patch') {
            $this->results = 'third remote content';
            $this->failure('support_integrity', $refresh);
            self::assertSame($candidate, file_get_contents($pending));
            self::assertSame(0, $this->patches);
            $this->results = $previous;

            $zip = new ZipArchive();
            self::assertTrue($zip->open($pending));
            self::assertTrue($zip->setArchiveComment('different bytes with the same manifest'));
            self::assertTrue($zip->close());
            self::assertTrue(chmod($pending, 0600));
            $this->failure('support_integrity', $refresh);
            self::assertSame(0, $this->patches);
            $this->write($pending, $candidate);
        }

        // Invoke the daily refresh again with a new client and the preceding run's files.
        $result = $refresh();
        self::assertSame($snapshot, $result['snapshot_id']);
        self::assertSame($committed ? 'verified' : 'updated', $result['result']);
        self::assertSame($firstPatches + ($committed ? 0 : 1), $this->patches);
        self::assertSame([$snapshot], array_values(array_unique($prepared)));
        self::assertSame(1, $dbReads);
        self::assertSame($candidate, $this->results);
        self::assertSame($candidate, file_get_contents($this->work . '/support.zip'));
        self::assertSame(SupportArchive::BATCH, SupportReceipts::readIssuance($this->work, $snapshot)['manifest']['format']);
        self::assertFileDoesNotExist($pending);
        self::assertCount(1, glob($this->work . '/support-issuance-*.json'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testExpiredPendingIsPreservedBeforeAFreshSnapshot(bool $alreadySent): void
    {
        $this->profile(['support_enabled' => '1']);
        $run = new DriveRun($this->private, 'staging');
        $settings = DriveSettings::load($this->private, 'staging');
        $id = str_repeat('a', 32);
        $pending = $this->work . '/' . SupportRefresh::PENDING;
        $this->supportCandidate($pending, $id, '-37 hours');
        $expired = file_get_contents($pending);
        self::assertIsString($expired);
        $base = $this->client()->metadata('support');
        QueueDocument::save($this->work . '/support-publication.json', [
            'target' => ['environment' => 'staging'] + $settings->writable('support'),
            'base' => $base,
            'candidate' => ['snapshot_id' => $id, 'size' => strlen($expired), 'sha256Checksum' => hash('sha256', $expired)],
        ]);
        if ($alreadySent) {
            $this->disconnect = true;
            $sent = $this->client()->update('support', localName: SupportRefresh::PENDING, expectedBase: $base);
            self::assertSame('reconciled', $sent['result']);
            $this->disconnect = false;
        }
        $previousPatches = $this->patches;
        $result = $run->exclusive(fn() => SupportRefresh::run(
            $settings,
            $run,
            $this->work,
            fn() => $this->reader,
            $this->client(...),
            static function (): void {
            },
        ));
        self::assertNotSame($id, $result['snapshot_id']);
        self::assertSame($expired, file_get_contents($this->work . '/support-' . $id . '.zip'));
        self::assertFileDoesNotExist($pending);
        self::assertSame($previousPatches + 1, $this->patches);
        self::assertSame($result['snapshot_id'], SupportReceipts::readIssuance($this->work, $result['snapshot_id'])['manifest']['snapshot_id']);
        self::assertSame($this->results, file_get_contents($this->work . '/support.zip'));
        $expiryReceipt = $this->work . '/support-issuance-' . $id . '.json';
        if ($alreadySent) {
            self::assertSame(hash('sha256', $expired), SupportReceipts::readIssuance($this->work, $id)['zip_sha256']);
        } else {
            self::assertFileDoesNotExist($expiryReceipt);
        }
    }

    public function testLegacyPendingWithConfirmedBaseIsPreservedAndRebuilt(): void
    {
        $this->profile(['support_enabled' => '1']);
        $settings = DriveSettings::load($this->private, 'staging');
        $run = new DriveRun($this->private, 'staging');
        $prior = $this->work . '/support.zip';
        unlink($prior);
        $this->supportCandidate($prior, str_repeat('b', 32));
        $this->results = file_get_contents($prior);
        $manifest = SupportArchive::verify($prior, 'staging', self::LIMIT);
        SupportReceipts::confirm($this->work, $manifest);
        SupportReceipts::confirmIssuance($this->work, $manifest, $this->client()->metadata('support'), 'support-folder');
        $legacy = str_repeat('c', 32);
        $pending = $this->work . '/' . SupportRefresh::PENDING;
        $this->supportCandidate($pending, $legacy);
        $bytes = file_get_contents($pending);

        $result = $run->exclusive(fn() => SupportRefresh::run(
            $settings,
            $run,
            $this->work,
            fn() => $this->reader,
            $this->client(...),
            static function (): void {
            },
        ));

        self::assertNotSame($legacy, $result['snapshot_id']);
        self::assertSame($bytes, file_get_contents($this->work . '/support-' . $legacy . '.zip'));
        self::assertFileDoesNotExist($this->work . '/support-issuance-' . $legacy . '.json');
        self::assertSame(1, $this->patches);
    }

    public function testContentAndCoverageStayOnTheSameReadViewAcrossAConcurrentCommit(): void
    {
        // Deliberately override the session default and intercept the first write after the read view is pinned.
        $this->reader->execute('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $before = (string)ContentExport::stream($this->reader);
        self::assertNotSame(
            $this->reader->execute('SELECT CONNECTION_ID()')->fetchColumn(0),
            $this->writer->execute('SELECT CONNECTION_ID()')->fetchColumn(0),
        );
        $action = function (): void {
            try {
                $this->reader->execute("UPDATE questions SET status='DRAFT' WHERE code='sample-1'");
                self::fail('The snapshot must be read only.');
            } catch (QueryException $error) {
                self::assertStringContainsString('25006', $error->getMessage());
            }
            $this->writer->transactional(static function (Connection $db): void {
                $db->execute("UPDATE questions SET status='SUSPENDED' WHERE code='sample-1'");
                $db->execute("UPDATE certifications SET name='AUT-003 concurrent update' WHERE code='sample-ai'");
                $db->execute("UPDATE question_versions v JOIN questions q ON q.id=v.question_id
                    SET v.body='AUT-003 concurrent body',v.status='SUSPENDED' WHERE q.code='sample-1'");
                $db->execute("UPDATE question_choices c JOIN question_versions v ON v.id=c.question_version_id
                    JOIN questions q ON q.id=v.question_id SET c.body='AUT-003 concurrent choice' WHERE q.code='sample-1' AND c.code='a'");
            });
        };
        $output = new class ($action) extends Stream {
            public function __construct(private ?Closure $action)
            {
                parent::__construct('php://memory', 'w+b');
            }

            public function write($string): int
            {
                if ($this->action !== null) {
                    $action = $this->action;
                    $this->action = null;
                    $action();
                }

                return parent::write($string);
            }
        };

        $expectedCoverage = $this->capture()[1]['coverage'];
        $questions = json_decode($before, true, flags: JSON_THROW_ON_ERROR)['questions'];
        $question = array_column($questions, null, 'code')['sample-1'];
        $cert = $this->writer->execute("SELECT name FROM certifications WHERE code='sample-ai'")->fetchColumn(0);
        try {
            $snapshot = SupportSnapshot::capture($this->reader, $output, self::LIMIT);
            self::assertSame($before, (string)$output);
            self::assertSame($expectedCoverage, $snapshot['coverage']);
            [$newAuthoring, $newSnapshot] = $this->capture();
            self::assertStringContainsString('AUT-003 concurrent body', $newAuthoring);
            self::assertStringContainsString('AUT-003 concurrent choice', $newAuthoring);
            self::assertStringContainsString('AUT-003 concurrent update', $newAuthoring);
            self::assertNotSame($expectedCoverage, $newSnapshot['coverage']);
            self::assertFalse($this->reader->inTransaction());
            self::assertSame('READ-COMMITTED', $this->reader->execute('SELECT @@transaction_isolation')->fetchColumn(0));
        } finally {
            $this->writer->execute("UPDATE questions SET status='PUBLISHED' WHERE code='sample-1'");
            $this->writer->execute("UPDATE certifications SET name=? WHERE code='sample-ai'", [$cert]);
            $this->writer->execute("UPDATE question_versions v JOIN questions q ON q.id=v.question_id
                SET v.body=?,v.status='PUBLISHED' WHERE q.code='sample-1'", [$question['body']]);
            $this->writer->execute(
                "UPDATE question_choices c JOIN question_versions v ON v.id=c.question_version_id
                JOIN questions q ON q.id=v.question_id SET c.body=? WHERE q.code='sample-1' AND c.code='a'",
                [$question['choices'][0]['body']],
            );
        }
    }

    public function testCoverageKeepsVersionsAndDeduplicatesMultidomainInclusions(): void
    {
        $db = $this->writer;
        // Add an inactive version and an unassigned draft in a different certification.
        $db->execute("INSERT INTO questions (certification_id,code,status,created,modified)
            SELECT id,'aut003-cross-cert','DRAFT',UTC_TIMESTAMP(),UTC_TIMESTAMP()
            FROM certifications WHERE code='sample-stopped'");
        try {
            $db->execute("INSERT INTO knowledge_items (code,name,status,created,modified)
                VALUES ('aut003-empty-topic','AUT-003 empty topic','PUBLISHED',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
            $db->execute("INSERT INTO exam_domain_knowledge_items (exam_domain_id,knowledge_item_id)
                SELECT d.id,k.id FROM exam_domains d JOIN exam_versions e ON e.id=d.exam_version_id
                JOIN certifications c ON c.id=e.certification_id
                JOIN knowledge_items k ON k.code='aut003-empty-topic'
                WHERE d.code='basics' AND e.code='2026' AND c.code='sample-ai'");
            $db->execute("INSERT INTO question_versions
                (question_id,version_no,knowledge_item_id,question_type,body,explanation,difficulty,
                    shuffle_enabled,status,content_hash,created,modified)
                SELECT q.id,IF(q.code='sample-1',2,1),k.id,'SINGLE','AUT-003 body','AUT-003 explanation','BASIC',
                    0,IF(q.code='sample-1','SUSPENDED','DRAFT'),UNHEX(REPEAT('ab',32)),UTC_TIMESTAMP(),UTC_TIMESTAMP()
                FROM questions q JOIN knowledge_items k ON k.code='dev004-example-knowledge'
                WHERE q.code IN ('sample-1','aut003-cross-cert')");
            [$authoring, $snapshot] = $this->capture();
            $content = json_decode($authoring, true, flags: JSON_THROW_ON_ERROR);
            $coverage = json_decode($snapshot['coverage'], true, flags: JSON_THROW_ON_ERROR);
            $questions = array_values(array_filter($content['questions'], static fn(array $q): bool => in_array($q['code'], ['sample-1', 'aut003-cross-cert'], true)));
            self::assertCount(3, $questions);
            self::assertContains('SUSPENDED', array_column($questions, 'status'));
            self::assertSame('sample-stopped', array_column($questions, 'certification', 'code')['aut003-cross-cert']);
            self::assertSame(str_repeat('ab', 32), array_column($questions, 'content_hash', 'code')['aut003-cross-cert']);
            self::assertSame(0, $this->bucket($coverage['certifications'], 'certification', 'sample-stopped')['inclusions']);

            $exam = $this->bucket(
                array_values(array_filter(
                    $coverage['exam_versions'],
                    static fn(array $row): bool => $row['certification'] === 'sample-ai',
                )),
                'exam',
                '2026',
            );
            self::assertSame(11, $exam['logical_questions']);
            self::assertSame(11, $exam['versions']);
            self::assertSame(11, $exam['inclusions']);
            self::assertSame(['ACTIVE' => 10, 'SUPERSEDED' => 1], $exam['inclusions_by_status']);
            self::assertSame(7, $exam['published_active_inclusions']);
            $cert = $this->bucket($coverage['certifications'], 'certification', 'sample-ai');
            self::assertSame(11, $cert['logical_questions']);
            self::assertSame(12, $cert['versions']);
            self::assertSame(12, $cert['inclusions']);
            self::assertSame(['DRAFT' => 1, 'PUBLISHED' => 10, 'SUSPENDED' => 1], $cert['versions_by_status']);
            foreach (['basics' => 1, 'intro' => 7] as $domain => $count) {
                $row = $this->bucket($coverage['exam_domains'], 'domain', $domain);
                self::assertSame($count, $row['inclusions']);
                self::assertSame($count, $row['published_active_inclusions']);
            }
            $examKnowledge = array_values(array_filter(
                $coverage['exam_knowledge'],
                static fn(array $row): bool => $row['certification'] === 'sample-ai' && $row['exam'] === '2026',
            ));
            self::assertCount(2, $examKnowledge);
            self::assertSame(11, $this->bucket($examKnowledge, 'knowledge', 'dev004-example-knowledge')['inclusions']);
            self::assertSame(0, $this->bucket($examKnowledge, 'knowledge', 'aut003-empty-topic')['inclusions']);
            $emptyDomainTopic = $this->bucket($coverage['domain_knowledge'], 'knowledge', 'aut003-empty-topic');
            self::assertSame('basics', $emptyDomainTopic['domain']);
            self::assertSame(0, $emptyDomainTopic['versions']);
            $knowledge = $this->bucket($coverage['knowledge_items'], 'knowledge', 'dev004-example-knowledge');
            self::assertSame($snapshot['counts']['questions'], $knowledge['versions']);

            self::assertSame(count($content['questions']), $snapshot['counts']['questions']);
            foreach (['password_hash', 'token_hash', 'storage_path', 'member_id', 'admin_id', 'verification_notes'] as $key) {
                self::assertStringNotContainsString('"' . $key . '"', $authoring . $snapshot['coverage']);
            }
        } finally {
            $db->execute("DELETE v FROM question_versions v JOIN questions q ON q.id=v.question_id
                WHERE q.code='aut003-cross-cert' OR (q.code='sample-1' AND v.version_no=2)");
            $db->execute("DELETE FROM questions WHERE code='aut003-cross-cert'");
            $db->execute("DELETE r FROM exam_domain_knowledge_items r JOIN knowledge_items k ON k.id=r.knowledge_item_id
                WHERE k.code='aut003-empty-topic'");
            $db->execute("DELETE FROM knowledge_items WHERE code='aut003-empty-topic'");
        }
    }

    public function testArchiveIntegrityAndComparisonDigest(): void
    {
        $directory = sys_get_temp_dir() . '/aut003-mysql-' . bin2hex(random_bytes(16));
        self::assertTrue(mkdir($directory, 0700));
        $archive = $directory . '/support.zip';
        $authoring = $directory . '/' . SupportArchive::AUTHORING;
        try {
            $first = SupportArchive::create($this->reader, $directory, 'staging', self::LIMIT);
            self::assertSame($first, SupportArchive::verify($archive, 'staging', self::LIMIT));
            $compressed = filesize($archive);
            self::assertIsInt($compressed);
            $this->archiveFailure('capacity', static fn() => SupportArchive::verify($archive, 'staging', $compressed));
            $this->archiveFailure('environment', static fn() => SupportArchive::verify($archive, 'production', self::LIMIT));
            $this->archiveFailure('capacity', static fn() => SupportArchive::verify($archive, 'staging', 16));
            unlink($archive);
            unlink($authoring);
            $second = SupportArchive::create($this->reader, $directory, 'staging', self::LIMIT);
            self::assertNotSame($first['snapshot_id'], $second['snapshot_id']);
            self::assertNotSame($first['generated_at'], $second['generated_at']);
            self::assertSame($first['comparison_digest'], $second['comparison_digest']);
            $zip = new ZipArchive();
            self::assertTrue($zip->open($archive));
            self::assertTrue($zip->setCompressionName(SupportArchive::AUTHORING, ZipArchive::CM_STORE));
            self::assertTrue($zip->close());
            self::assertSame($second, SupportArchive::verify($archive, 'staging', self::LIMIT));

            unlink($archive);
            unlink($authoring);
            $this->writer->execute("UPDATE exam_questions r JOIN questions q ON q.id=r.question_id
                SET r.status='SUSPENDED' WHERE q.code='sample-5'");
            try {
                $third = SupportArchive::create($this->reader, $directory, 'staging', self::LIMIT);
                self::assertNotSame($first['comparison_digest'], $third['comparison_digest']);
            } finally {
                $this->writer->execute("UPDATE exam_questions r JOIN questions q ON q.id=r.question_id
                    SET r.status='ACTIVE' WHERE q.code='sample-5'");
            }
            self::assertTrue($zip->open($archive));
            $coverage = $zip->getFromName(SupportArchive::COVERAGE);
            self::assertIsString($coverage);
            self::assertTrue($zip->addFromString(SupportArchive::COVERAGE, str_repeat('x', strlen($coverage))));
            self::assertTrue($zip->close());
            $this->archiveFailure('support_integrity', static fn() => SupportArchive::verify($archive, 'staging', self::LIMIT));
            self::assertTrue($zip->open($archive));
            self::assertTrue($zip->deleteName(SupportArchive::AUTHORING));
            self::assertTrue($zip->close());
            $this->archiveFailure('support_integrity', static fn() => SupportArchive::verify($archive, 'staging', self::LIMIT));
        } finally {
            unlink($archive);
            unlink($authoring);
            rmdir($directory);
        }
    }

    /** Both archive formats compare the same bytes while presentation data changes independently. */
    public function testPresentationCatalogAndMaterialImagesDoNotChangeSupportArchives(): void
    {
        $root = sys_get_temp_dir() . '/presentation-mysql-' . bin2hex(random_bytes(16));
        self::assertTrue(mkdir($root, 0700));
        $oldRoot = getenv('QUESTION_MEDIA_ROOT');
        putenv("QUESTION_MEDIA_ROOT=$root");
        $db = $this->writer;
        $driver = $db->getWriteDriver();
        self::assertInstanceOf(Mysql::class, $driver);
        $images = new MaterialImages($db);
        [$exam, $cert] = $db->execute("SELECT e.id,e.certification_id FROM exam_versions e
            LEFT JOIN exam_version_profiles p ON p.exam_version_id=e.id
            ORDER BY e.id LIMIT 1")->fetch('num');
        $png = imagecreatetruecolor(1, 1);
        self::assertNotFalse($png);
        ob_start();
        imagepng($png);
        $bytes = (string)ob_get_clean();
        $directory = "$root/material-images";
        try {
            $before = $this->presentationArchives($root);
            $this->rejectMaterialImage(fn() => $images->store('denied', $bytes, 'Image', 'Unverified', false));
            $this->rejectMaterialImage(fn() => $images->store('wrong-type', 'text', 'Image', 'Fixture license', true));
            self::assertDirectoryDoesNotExist($directory);
            $id = $images->store('presentation-cover', $bytes, 'Cover', 'Fixture license', true);
            $db->execute("INSERT INTO certification_profiles (certification_id,status,created,modified)
                VALUES (?,'PUBLISHED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", [$cert]);
            $db->execute("INSERT INTO exam_version_profiles (exam_version_id,status,created,modified)
                VALUES (?,'PUBLISHED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", [$exam]);
            $db->execute("INSERT INTO exam_occurrences (exam_version_id,code,kind,status,checked_on,official_url,created,modified)
                VALUES (?,'presentation-fixture','CBT','PUBLISHED','2026-01-01','https://example.invalid/exam',
                    UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", [$exam]);
            $db->execute("INSERT INTO materials (code,material_type,title,status,material_image_id,created,modified)
                VALUES ('presentation-book','WORKBOOK','Catalog fixture','PUBLISHED',?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", [$id]);
            $material = (int)$db->execute("SELECT id FROM materials WHERE code='presentation-book'")->fetchColumn(0);
            $db->insert('material_exam_versions', ['material_id' => $material, 'exam_version_id' => $exam]);
            self::assertNull($images->publishedPath($material));
            self::assertSame($before, $this->presentationArchives($root));

            $db->execute("UPDATE certification_profiles SET category='OTHER', category_checked_on='2026-01-01',
                category_source_url='https://example.invalid/profile' WHERE certification_id=?", [$cert]);
            $db->execute("UPDATE exam_version_profiles SET pass_rate_pct=0,pass_exam_year=2025,
                pass_source_url='https://example.invalid/rate',pass_checked_on='2026-01-01',pass_conditions='年度集計'
                WHERE exam_version_id=?", [$exam]);
            $db->execute("UPDATE exam_occurrences SET rolling=1 WHERE code='presentation-fixture'");
            $replacement = $images->store('presentation-cover-v2', $bytes, 'Second cover', 'Fixture license', true);
            $db->update('materials', ['title' => 'Updated', 'material_image_id' => $replacement], ['id' => $material]);
            $db->update('material_images', ['status' => 'PUBLISHED'], ['id' => $replacement]);
            $file = $images->publishedPath($material);
            self::assertIsString($file);
            $inventory = MaterialImages::inventory($driver, $root, true);
            self::assertCount(2, $inventory);
            self::assertSame(array_fill(0, 2, hash('sha256', $bytes)), array_values($inventory));
            self::assertSame($before, $this->presentationArchives($root));

            file_put_contents($file, str_repeat('x', strlen($bytes)));
            $this->rejectMaterialImage(fn() => MaterialImages::inventory($driver, $root, true));
            self::assertNull($images->publishedPath($material));
            unlink($file);
            $this->rejectMaterialImage(fn() => MaterialImages::inventory($driver, $root, true));
            $outside = "$root/other.png";
            file_put_contents($outside, $bytes);
            symlink($outside, $file);
            self::assertNull($images->publishedPath($material));
            $this->rejectMaterialImage(fn() => MaterialImages::inventory($driver, $root, true));
            unlink($file);
            unlink($outside);
            file_put_contents($file, $bytes);
            self::assertSame($inventory, MaterialImages::inventory($driver, $root, true));

            $db->update('certification_profiles', ['status' => 'SUSPENDED'], ['certification_id' => $cert]);
            $db->update('exam_version_profiles', ['status' => 'SUSPENDED'], ['exam_version_id' => $exam]);
            $db->update('exam_occurrences', ['status' => 'SUSPENDED'], ['code' => 'presentation-fixture']);
            $db->update('material_images', ['status' => 'SUSPENDED'], ['id' => $replacement]);
            self::assertNull($images->publishedPath($material));
            $db->update('materials', ['status' => 'SUSPENDED'], ['id' => $material]);
            self::assertSame($before, $this->presentationArchives($root));

            $db->execute("UPDATE exam_questions r JOIN questions q ON q.id=r.question_id
                SET r.status='SUSPENDED' WHERE q.code='sample-5'");
            try {
                $changed = $this->presentationArchives($root);
                self::assertNotSame($before[0][0], $changed[0][0]);
                self::assertNotSame($before[1][0], $changed[1][0]);
            } finally {
                $db->execute("UPDATE exam_questions r JOIN questions q ON q.id=r.question_id
                    SET r.status='ACTIVE' WHERE q.code='sample-5'");
            }
        } finally {
            $db->execute("DELETE x FROM material_exam_versions x JOIN materials m ON m.id=x.material_id
                WHERE m.code='presentation-book'");
            $db->delete('materials', ['code' => 'presentation-book']);
            $db->delete('material_images', ['code IN' => ['presentation-cover', 'presentation-cover-v2']]);
            $db->delete('certification_profiles', ['certification_id' => $cert]);
            $db->delete('exam_version_profiles', ['exam_version_id' => $exam]);
            $db->delete('exam_occurrences', ['code' => 'presentation-fixture']);
            foreach (glob("$directory/*") ?: [] as $path) {
                unlink($path);
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
            unlink("$root/imports/.material-images.lock");
            rmdir("$root/imports");
            rmdir($root);
            putenv($oldRoot === false ? 'QUESTION_MEDIA_ROOT' : "QUESTION_MEDIA_ROOT=$oldRoot");
        }
    }

    /** Inject genuine rollback and lost acknowledgement on an isolated MySQL writer. */
    public function testMaterialImageCommitRecovery(): void
    {
        $root = sys_get_temp_dir() . '/material-retry-' . bin2hex(random_bytes(16));
        $previousRoot = getenv('QUESTION_MEDIA_ROOT');
        putenv("QUESTION_MEDIA_ROOT=$root");
        $driver = $this->writer->getWriteDriver();
        self::assertInstanceOf(Mysql::class, $driver);
        $fault = new class ($driver->config()) extends Mysql {
            public string $case = 'rollback';

            public function commitTransaction(): bool
            {
                if ($this->case === 'rollback') {
                    // Leave the original transaction active for the caller to roll back.
                    return false;
                }
                if (!parent::commitTransaction()) {
                    throw new RuntimeException('Fixture could not commit.');
                }

                throw new RuntimeException('Fixture lost the commit acknowledgement.');
            }
        };
        $failing = new MaterialImages(new Connection(['driver' => $fault]));
        $images = new MaterialImages($this->writer);
        $codes = ['retry-rollback', 'retry-confirm', 'retry-crash'];
        $png = imagecreatetruecolor(1, 1);
        self::assertNotFalse($png);
        ob_start();
        imagepng($png);
        $bytes = (string)ob_get_clean();
        try {
            $this->rejectMaterialImage(fn() => $failing->store($codes[0], $bytes, 'Cover', 'Fixture license', true));
            self::assertFalse($fault->inTransaction());
            self::assertSame([], MaterialImages::inventory($driver, $root, true));

            $fault->case = 'acknowledgement';
            $this->rejectMaterialImage(fn() => $failing->store($codes[1], $bytes, 'Cover', 'Fixture license', true));
            $id = (int)$driver->execute('SELECT id FROM material_images WHERE code=?', [$codes[1]])->fetchColumn(0);
            self::assertGreaterThan(0, $id);
            $committed = MaterialImages::inventory($driver, $root, true);
            self::assertCount(1, $committed);
            self::assertSame($id, $images->store($codes[1], $bytes, 'Cover', 'Fixture license', true));
            $this->rejectMaterialImage(fn() => $images->store($codes[1], $bytes, 'Changed', 'Fixture license', true));
            $fault->case = 'rollback';
            $this->rejectMaterialImage(fn() => $failing->store($codes[1], $bytes, 'Cover', 'Fixture license', true));
            self::assertSame($committed, MaterialImages::inventory($driver, $root, true));

            $this->interruptMaterialImageStore($codes[2], $bytes);
            self::assertFalse($driver->execute('SELECT id FROM material_images WHERE code=?', [$codes[2]])->fetchColumn(0));
            $this->rejectMaterialImage(fn() => MaterialImages::inventory($driver, $root, true));
            $files = glob("$root/material-images/*") ?: [];
            self::assertCount(2, $files);
            $inodes = array_map('fileinode', $files);
            $recovered = $images->store($codes[2], $bytes, 'Cover', 'Fixture license', true);
            self::assertGreaterThan(0, $recovered);
            self::assertSame($inodes, array_map('fileinode', $files));
            self::assertCount(2, MaterialImages::inventory($driver, $root, true));
            self::assertSame($recovered, $images->store($codes[2], $bytes, 'Cover', 'Fixture license', true));

            $pending = "$root/material-images/.pending-interrupted";
            file_put_contents($pending, 'partial');
            $this->rejectMaterialImage(fn() => MaterialImages::inventory($driver, $root, true));
            self::assertSame($id, $images->store($codes[1], $bytes, 'Cover', 'Fixture license', true));
            self::assertFileExists($pending);
        } finally {
            $this->writer->delete('material_images', ['code IN' => $codes]);
            if (is_dir($root)) {
                foreach (['material-images', 'imports'] as $subdirectory) {
                    foreach (new FilesystemIterator("$root/$subdirectory") as $entry) {
                        unlink($entry->getPathname());
                    }
                    rmdir("$root/$subdirectory");
                }
                rmdir($root);
            }
            putenv($previousRoot === false ? 'QUESTION_MEDIA_ROOT' : "QUESTION_MEDIA_ROOT=$previousRoot");
        }
    }

    /** Kill the receipt-less writer once it has written the file but before it can send COMMIT. */
    private function interruptMaterialImageStore(string $code, string $bytes): void
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            require 'config/bootstrap.php';
            $config = Cake\Datasource\ConnectionManager::get('default')->getWriteDriver()->config();
            $driver = new class ($config) extends Cake\Database\Driver\Mysql {
                public function commitTransaction(): bool
                {
                    fwrite(STDOUT, "ready\n");
                    fgets(STDIN);
                    return false;
                }
            };
            $connection = new Cake\Database\Connection(['driver' => $driver]);
            (new App\Service\MaterialImages($connection))->store(
                $argv[1], base64_decode($argv[2], true), 'Cover', 'Fixture license', true,
            );
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-r', $script, $code, base64_encode($bytes)],
            [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        try {
            stream_set_timeout($pipes[1], 10);
            self::assertSame("ready\n", fgets($pipes[1]));
            $this->rejectMaterialImage(fn() => (new MaterialImages($this->writer))
                ->store($code, $bytes, 'Cover', 'Fixture license', true));
            self::assertTrue(proc_terminate($process, 9));
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($process);
        }
    }

    /** @return list<array{mixed,list<string|false>}> Digests and raw ZIP members in matching acquisition conditions. */
    private function presentationArchives(string $directory): array
    {
        $output = [];
        $projection = [
            'format' => 'aut-comparison-2', 'cutoff' => '2026-01-01T00:00:00.000000Z', 'counts' => [], 'rows' => [],
        ];
        foreach ([null, $projection] as $candidate) {
            $manifest = SupportArchive::create($this->reader, $directory, 'staging', self::LIMIT, $candidate);
            $zip = new ZipArchive();
            self::assertTrue($zip->open("$directory/support.zip"));
            $names = [SupportArchive::AUTHORING, SupportArchive::COVERAGE];
            if ($candidate !== null) {
                $names[] = SupportArchive::COMPARISON;
            }
            $output[] = [$manifest['comparison_digest'], array_map($zip->getFromName(...), $names)];
            $zip->close();
            unlink("$directory/support.zip");
            unlink($directory . '/' . SupportArchive::AUTHORING);
        }

        return $output;
    }

    /** Refuse writes and use of inconsistent media without silently accepting an empty result. */
    private function rejectMaterialImage(Closure $operation): void
    {
        try {
            $operation();
            self::fail('An invalid material image was accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Material image', $error->getMessage());
        }
    }

    /** @return array{string,array{acquired_at:string,coverage:string,counts:array<string,int>}} */
    private function capture(): array
    {
        $output = new Stream('php://memory', 'w+b');
        $snapshot = SupportSnapshot::capture($this->reader, $output, self::LIMIT);

        return [(string)$output, $snapshot];
    }

    /**
     * @param list<array<string,mixed>> $buckets Coverage dimension rows.
     * @return array<string,mixed>
     */
    private function bucket(array $buckets, string $key, string $value): array
    {
        foreach ($buckets as $bucket) {
            if ($bucket[$key] === $value) {
                return $bucket;
            }
        }
        self::fail("Missing $key: $value");
    }

    private function archiveFailure(string $category, Closure $operation): void
    {
        try {
            $operation();
            self::fail("Expected $category");
        } catch (DriveFailure $failure) {
            self::assertSame($category, $failure->category);
        }
    }
}
