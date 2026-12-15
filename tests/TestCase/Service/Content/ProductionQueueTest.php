<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Content;

use App\Service\Admin\AdminDenied;
use App\Service\Content\AutQualityRule;
use App\Service\Content\Cnt122QualityRule;
use App\Service\Content\Queue\BatchQueue;
use App\Service\Content\Queue\ProductionQueue;
use App\Service\Content\Queue\ProductionSnapshot;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Content\Queue\QueueProfile;
use App\Service\Drive\BatchCommands;
use App\Service\Drive\DriveFailure;
use App\Service\Drive\DriveRun;
use App\Service\Drive\DriveSettings;
use App\Service\Drive\ProductionProfiles;
use App\Service\Drive\QueueCommands;
use App\Service\Drive\QueueSubmissions;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ProductionQueueTest extends TestCase
{
    private string $private;
    private QueueProfile $profile;
    private DriveSettings $settings;
    private string|false $rule;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->private = sys_get_temp_dir() . '/aut008-' . bin2hex(random_bytes(16));
        self::assertTrue(mkdir($this->private, 0700));
        $this->now = new DateTimeImmutable('-1 day');
        $this->rule = getenv('AUT_QUALITY_APPROVED_RULE');
        putenv('AUT_QUALITY_APPROVED_RULE=' . json_encode([
            'environment' => 'staging', 'version' => AutQualityRule::VERSION, 'approval_ref' => AutQualityRule::APPROVAL,
            'certification' => AutQualityRule::CERTIFICATION, 'exam' => AutQualityRule::EXAM, 'enabled' => true,
            'media' => 'NONE', 'masters' => 'EXISTING_ONLY', 'required_checks' => Cnt122QualityRule::CHECKS,
            'starts_at' => $this->now->modify('-1 day')->format('Y-m-d\TH:i:s\Z'),
        ], JSON_THROW_ON_ERROR));
        $slot = [
            'knowledge' => 'FIRST', 'domains' => ['DOMAIN'], 'difficulty' => 'STANDARD', 'choice_count' => 4,
            'learning_goal' => 'Fixture learning goal', 'syllabus_ids' => ['S1'], 'weight' => 1,
        ];
        QueueDocument::save($this->private . '/aut-queue-profile.json', [
            'format' => 'aut-queue-profile-1', 'environment' => 'staging', 'generation' => 'generation-one',
            'worker' => 'fixture-worker', 'observer' => 'fixture-observer', 'method' => 'INDEPENDENT_WITNESS',
            'skill_commit' => str_repeat('a', 40), 'official_index_sha256' => str_repeat('b', 64),
            'observer_email' => 'observer@example.invalid',
            'max_requested' => 10, 'allocation' => [$slot, ['knowledge' => 'SECOND'] + $slot],
        ]);
        QueueDocument::save($this->private . '/drive.json', [
            'environment' => 'staging', 'enabled' => '1', 'queue_enabled' => '1',
            'exchange_folder_id' => 'exchange', 'support_folder_id' => 'support-folder', 'support_file_id' => 'support',
            'pending_folder_id' => 'pending', 'results_folder_id' => 'results-folder', 'results_file_id' => 'results',
            'request_folder_id' => 'requests', 'processed_folder_id' => 'processed', 'evidence_folder_id' => 'evidence',
            'queue_sheet_id' => 'sheet', 'queue_owner_email' => 'owner@example.invalid',
            'queue_file_id' => 'fixed-queue', 'queue_worker_email' => 'worker@example.invalid',
            'service_account_email' => 'fixture@testing.invalid.iam.gserviceaccount.com',
        ]);
        touch($this->private . '/deploy.lock');
        chmod($this->private . '/deploy.lock', 0600);
        $this->profile = QueueProfile::load($this->private);
        $this->settings = DriveSettings::load($this->private, 'staging');
        $this->store(initialize: true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->private . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->private);
        putenv($this->rule === false ? 'AUT_QUALITY_APPROVED_RULE' : 'AUT_QUALITY_APPROVED_RULE=' . $this->rule);
        parent::tearDown();
    }

    public function testProductionSheetsValidateAndFreezeOnlyProductionInputs(): void
    {
        $raw = ['version' => '7', 'profiles' => [ProductionProfiles::PROFILES,
            ['passport', AutQualityRule::CERTIFICATION, AutQualityRule::EXAM, 'SINGLE_CHOICE', 4, true, 50]],
            'allocations' => [ProductionProfiles::ALLOCATIONS,
                ['passport', 'FIRST', '["DOMAIN"]', 'STANDARD', 'Learning goal', '["S1"]', 3]]];
        $snapshot = ProductionProfiles::snapshot($raw);
        $multiple = $raw;
        $multiple['profiles'][] = array_replace($raw['profiles'][1], [0 => 'other', 1 => 'OTHER', 2 => '2028']);
        $multiple['profiles'][] = array_replace($raw['profiles'][1], [0 => 'newer', 2 => '2028']);
        $multiple['allocations'][] = array_replace($raw['allocations'][1], [0 => 'other', 1 => 'OTHER-KNOWLEDGE']);
        $multiple['allocations'][] = array_replace($raw['allocations'][1], [0 => 'newer', 1 => 'NEWER-KNOWLEDGE']);
        self::assertSame('passport', ProductionProfiles::snapshot($multiple)['profile_id']);
        self::assertSame('newer', ProductionProfiles::snapshot($multiple, exam: '2028')['profile_id']);
        self::assertSame('OTHER-KNOWLEDGE', ProductionProfiles::snapshot(
            $multiple,
            certification: 'OTHER',
            exam: '2028',
        )['allocation'][0]['knowledge']);
        $this->failure('queue_plan_scope', fn() => ProductionProfiles::snapshot($multiple, 'other', exam: '2028'));
        $this->failure('queue_configuration', fn() => ProductionProfiles::snapshot($multiple, certification: 'OTHER'));
        $invalid = $raw;
        $invalid['profiles'][1][5] = false;
        $this->failure('queue_configuration', fn() => ProductionProfiles::snapshot($invalid));
        $invalid = $raw;
        $invalid['profiles'][2] = array_replace($raw['profiles'][1], [0 => 'second']);
        $invalid['allocations'][] = array_replace($raw['allocations'][1], [0 => 'second']);
        $this->failure('queue_configuration', fn() => ProductionProfiles::snapshot($invalid));
        $frozen = $this->profile->withProduction($snapshot, $this->settings->queueScope());
        self::assertSame($raw, $frozen->production()['original']);
        $path = $this->private . '/aut-queue-profile.json';
        $data = QueueDocument::read($path);
        $data['allocation'][0]['weight'] = 99;
        $data['production_source'] = 'sheets';
        $data['profile_id'] = 'changed';
        QueueDocument::save($path, $data);
        $current = QueueProfile::load($this->private, $this->settings);
        self::assertSame($frozen->digest, $current->withProduction($snapshot, $this->settings->queueScope())->digest);
        $data['skill_commit'] = str_repeat('c', 40);
        QueueDocument::save($path, $data);
        self::assertNotSame($frozen->digest, QueueProfile::load($this->private, $this->settings)
            ->withProduction($snapshot, $this->settings->queueScope())->digest);
        $this->failure('queue_configuration', fn() => $this->profile->productionSource());
        $this->failure('queue_plan_scope', fn() => ProductionProfiles::snapshot($raw, 'missing'));
        $this->failure('queue_plan_scope', fn() => $frozen->plan(50, []));
        foreach ([0, '3', 101, -1, true] as $weight) {
            $invalid = $raw;
            $invalid['allocations'][1][6] = $weight;
            $this->failure('queue_configuration', fn() => ProductionProfiles::snapshot($invalid, 'passport'));
        }
        foreach (
            [['profiles', 5, 'TRUE', 'queue_configuration'], ['profiles', 5, false, 'queue_plan_scope'],
            ['profiles', 1, 'OTHER', 'queue_plan_scope'], ['allocations', 4, '=computed()', 'queue_sheet'],
            ['allocations', 2, '["DOMAIN","DOMAIN"]', 'queue_duplicate'],
            ['allocations', 0, 'unknown', 'queue_configuration'],
            ['allocations', 5, '[]', 'queue_configuration']] as [$tab, $column, $value, $reason]
        ) {
            $invalid = $raw;
            $invalid[$tab][1][$column] = $value;
            $this->failure($reason, fn() => ProductionProfiles::snapshot($invalid, 'passport'));
        }
        $invalid = $raw;
        $invalid['allocations'][] = $invalid['allocations'][1];
        $this->failure('queue_duplicate', fn() => ProductionProfiles::snapshot($invalid, 'passport'));
        $invalid = $raw;
        $invalid['profiles'][] = $invalid['profiles'][1];
        $this->failure('queue_configuration', fn() => ProductionProfiles::snapshot($invalid, 'passport'));
        $invalid = $raw;
        $invalid['profiles'] = array_fill(0, 102, $raw['profiles'][1]);
        $invalid['profiles'][0] = ProductionProfiles::PROFILES;
        $this->failure('queue_sheet', fn() => ProductionProfiles::snapshot($invalid, 'passport'));
        $invalid = $raw;
        $invalid['extra'] = str_repeat('x', 1048576);
        $this->failure('queue_capacity', fn() => ProductionProfiles::snapshot($invalid, 'passport'));
    }

    public function testProductionOriginalsDeduplicateAcrossSheetVersionsAndRejectDamage(): void
    {
        $snapshot = ['allocation' => [], 'original' => ['version' => '7', 'profiles' => [['same settings']],
            'allocations' => [['same allocation']]]];
        $first = ProductionSnapshot::preserve($this->private, $snapshot);
        $snapshot['original']['version'] = '8';
        $second = ProductionSnapshot::preserve($this->private, $snapshot);
        self::assertSame($first['sha256'], $second['sha256']);
        self::assertSame('7', $first['sheet_version']);
        self::assertSame('8', $second['sheet_version']);
        self::assertSame($snapshot, ProductionSnapshot::restore($this->private, $second));
        self::assertSame('7', ProductionSnapshot::restore($this->private, $first)['original']['version']);
        $path = $this->private . '/aut-production-' . $first['sha256'] . '.json';
        self::assertSame($first['sha256'], hash_file('sha256', $path));
        self::assertArrayNotHasKey('version', QueueDocument::read($path)['original']);
        self::assertCount(1, glob($this->private . '/aut-production-*.json'));
        $original = file_get_contents($path);
        $snapshot['original']['profiles'][0][0] = 'different settings';
        $different = ProductionSnapshot::preserve($this->private, $snapshot);
        self::assertNotSame($first['sha256'], $different['sha256']);
        self::assertCount(2, glob($this->private . '/aut-production-*.json'));
        $this->failure('queue_document', fn() => ProductionSnapshot::restore(
            $this->private,
            ['sha256' => '../invalid', 'sheet_version' => '7'],
        ));
        $this->failure('queue_capacity', fn() => ProductionSnapshot::preserve(
            $this->private,
            ['allocation' => [], 'too_large' => str_repeat('x', 8388608)],
        ));
        QueueDocument::save($path, ['modified' => true]);
        $this->failure('queue_storage', fn() => ProductionSnapshot::restore($this->private, $first));
        $snapshot['original']['profiles'][0][0] = 'same settings';
        $this->failure('queue_storage', fn() => ProductionSnapshot::preserve($this->private, $snapshot));
        self::assertNotSame($original, file_get_contents($path));
        unlink($path);
        $this->failure('queue_storage', fn() => ProductionSnapshot::restore($this->private, $first));
    }

    public function testDrainedGenerationAndBatchAttemptSelection(): void
    {
        $file = $this->private . '/aut-queue-profile.json';
        $profile = QueueDocument::read($file);
        unset($profile['observer'], $profile['observer_email']);
        QueueDocument::save($file, [
            'format' => 'aut-queue-profile-3', 'method' => 'WORK_PROCESS', 'generation' => 'staging-generation-02',
            'max_requested' => 50, 'evidence_rule' => QueueProfile::EVIDENCE_RULE,
            'official_mode' => QueueProfile::RETAINED_ORIGINAL, 'rule_version' => AutQualityRule::BATCH,
            'approval_ref' => AutQualityRule::BATCH_APPROVAL,
        ] + $profile);
        $driveData = QueueDocument::read($this->private . '/drive.json');
        QueueDocument::save($this->private . '/drive.json', $driveData + [
            'results_sheet_id' => 'display', 'results_tab_id' => '42',
        ]);
        $this->settings = DriveSettings::load($this->private, 'staging');
        $policy = QueueProfile::load($this->private);
        $policy = $policy->withProduction($policy->production(), $this->settings->queueScope());
        $old = $this->store();
        $claimed = $old->claim([ProductionQueue::INPUTS, $this->row('used', 0)], 'server', $this->now);
        $path = $this->private . '/aut-queue-state.json';
        copy($this->private . '/state.json', $path);
        chmod($path, 0600);
        $this->failure('queue_generation', fn() => new BatchQueue($this->private, $policy, true));
        $old->hold($claimed, 'cancelled', $this->now);
        copy($this->private . '/state.json', $path);
        $queue = new BatchQueue($this->private, $policy, true);
        $now = new DateTimeImmutable();
        self::assertNull($queue->next([ProductionQueue::INPUTS, $this->row('used', 1)], $now));
        $this->failure('queue_counts', fn() => $queue->next([ProductionQueue::INPUTS, $this->row('new', 1)], $now));
        $this->failure('queue_counts', fn() => $policy->plan(51, []));
        $scope = ['certification' => AutQualityRule::CERTIFICATION, 'exam' => AutQualityRule::EXAM];
        $active = $scope + ['status' => 'DRAFT'];
        $coverage = ['certifications' => [$active], 'exam_versions' => [$active],
            'exam_domains' => [$active + ['domain' => 'DOMAIN']]];
        foreach (['FIRST', 'SECOND'] as $code) {
            $coverage['knowledge_items'][] = ['status' => 'DRAFT', 'knowledge' => $code];
            $coverage['exam_knowledge'][] = $scope + ['knowledge' => $code, 'active_inclusions' => 0];
            $coverage['domain_knowledge'][] = $scope + ['knowledge' => $code, 'domain' => 'DOMAIN'];
        }
        $setting = getenv('AUT_QUALITY_APPROVED_RULE_V2');
        try {
            $approved = json_encode([
                'enabled' => true, 'version' => AutQualityRule::BATCH, 'approval_ref' => AutQualityRule::BATCH_APPROVAL,
                'publication_holds' => [], 'media' => 'NONE', 'masters' => 'EXISTING_ONLY',
                'required_checks' => AutQualityRule::REQUIRED, 'starts_at' => '2020-01-01T00:00:00Z',
            ] + $policy->identity(), JSON_THROW_ON_ERROR);
            putenv('AUT_QUALITY_APPROVED_RULE_V2=' . $approved);
            $input = $queue->next([ProductionQueue::INPUTS, array_replace($this->row('new', 1), [4 => 50])], $now);
            $entry = $queue->stage($input, [], $coverage, [], $this->settings);
            self::assertCount(50, $entry['request']['plan']);
            self::assertArrayNotHasKey('production_snapshot', $entry);
            $snapshot = ProductionSnapshot::restore($this->private, $entry['production_ref']);
            self::assertSame($policy->production(), $snapshot);
            self::assertSame($policy->digest, QueueProfile::load($this->private, $this->settings)
                ->withProduction($snapshot, $this->settings->queueScope())->digest);
            $live = QueueDocument::read($file = $this->private . '/aut-queue-profile.json');
            $changed = $live;
            $changed['allocation'][0]['weight'] = 99;
            $changed['production_source'] = 'invalid';
            QueueDocument::save($file, $changed);
            $commands = new BatchCommands(
                $this->private,
                $this->private,
                $this->settings,
                new DriveRun($this->private, 'staging'),
                static fn() => throw new RuntimeException('Must not fetch live settings'),
                static fn() => throw new RuntimeException('Must not access DB for state'),
                QueueProfile::load($this->private, $this->settings),
            );
            self::assertSame($entry + ['sheet_error' => null], $commands->execute('queue-state', []));
            // Existing inline entries remain readable without migrating their saved records.
            $journalPath = $this->private . '/aut-batch-state.json';
            $journal = QueueDocument::read($journalPath);
            $legacy = $entry;
            unset($legacy['production_ref']);
            $legacy['production_snapshot'] = $snapshot;
            $oldJournal = $journal;
            $oldJournal['entries']['new'] = $legacy;
            QueueDocument::save($journalPath, $oldJournal);
            self::assertSame($legacy + ['sheet_error' => null], $commands->execute('queue-state', []));
            QueueDocument::save($journalPath, $journal);

            QueueDocument::save($file, $live);
            self::assertArrayNotHasKey('grant', $entry);
            self::assertArrayNotHasKey('package_id', $entry['request']);
            $file = ['id' => 'first', 'version' => '1', 'sha256Checksum' => str_repeat('a', 64),
                'size' => 10, 'mimeType' => DriveSettings::ZIP];
            $observed = ['c' => ['completion' => ['first' => $file]],
                'b' => ['evidence' => ['other' => ['id' => 'other', 'sha256Checksum' => str_repeat('b', 64)] + $file]]];
            BatchCommands::observe($entry, $observed);
            $observed['a'] = ['evidence' => ['late' => ['id' => 'late'] + $file]];
            BatchCommands::observe($entry, $observed);
            self::assertSame(['b', 'c', 'a'], array_keys($entry['attempts']));
            $observed['c']['completion']['first']['version'] = '2';
            BatchCommands::observe($entry, $observed);
            $observed['c']['completion']['first']['version'] = '1';
            $this->failure('queue_artifact_changed', fn() => BatchCommands::observe($entry, $observed));
            self::assertNull($entry['state']);
            $entry['state'] = 'HELD';
            $queue->put($entry);
            $issue = ['id' => 'receipt-1', 'stage' => 'RECEIPT', 'production_id' => 'P0001',
                'revision' => 1, 'at' => BatchQueue::now(), 'reason' => 'fixture'];
            $held = $queue->finding('new', $issue);
            self::assertSame(1, $held['quality_summary']['detected_major_defects']);
            self::assertSame($held, $queue->finding('new', $issue));
            $entry['db_resolution_required'] = true;
            $entry['state'] = 'HELD';
            $this->failure('database_unconfirmed', fn() => $queue->put($entry));

            // Reopen an already initialized generation without altering its journal format or old records.
            $queue = new BatchQueue($this->private, $policy);
            $entry = $queue->active();
            $entry['sheet_pending'] = false;
            $queue->put($entry);
            $queue->delivered($entry);
            $previous = $queue->state();
            $legacy = file_get_contents($path);
            $rows = [ProductionQueue::INPUTS, array_replace($this->row('used', 0), [4 => 50]),
                array_replace($this->row('new', 0), [4 => 50]),
                array_replace($this->row('additional', 1), [4 => 50]),
                array_replace($this->row('disabled', 0, false), [4 => 50])];
            self::assertNull($queue->next($rows, $now));
            $this->failure('queue_clock', fn() => $queue->next($rows, $now->modify('-1 day'), true));
            $mixed = [...$rows, array_replace($this->row('approved', 0), [2 => 'SECOND-CERT', 3 => '2026', 4 => 50])];
            self::assertNull($queue->next($mixed, $now, true, approvedPath: true, preserveLegacyScope: true));
            putenv('AUT_QUALITY_APPROVED_RULE_V2');
            $this->qualityDenied(fn() => $queue->next($rows, $now, true, approvedPath: true, preserveLegacyScope: true));
            putenv('AUT_QUALITY_APPROVED_RULE_V2=' . $approved);
            $input = $queue->next($rows, $now, true, approvedPath: true, preserveLegacyScope: true);
            self::assertFalse($queue->hasApprovedSelection());
            self::assertSame('additional', $input['request_id']);
            $additional = $queue->stage($input, [], $coverage, [], $this->settings);
            self::assertSame($entry['production_ref'], $additional['production_ref']);
            self::assertCount(1, glob($this->private . '/aut-production-*.json'));
            self::assertNotSame($entry['request']['run_id'], $additional['request']['run_id']);
            self::assertSame($previous['last_day'], $queue->state()['last_day']);
            self::assertSame($previous['entries'], array_diff_key($queue->state()['entries'], ['additional' => true]));
            self::assertSame($legacy, file_get_contents($path));
            foreach (['READY', 'RECEIVED', 'DONE', 'HELD'] as $state) {
                $additional['state'] = $state;
                $additional['db_resolution_required'] = $state === 'RECEIVED';
                $queue->put($additional);
                self::assertNull($queue->next($rows, $now, true));
            }
            $additional['sheet_pending'] = false;
            $queue->put($additional);
            $queue->delivered($additional);
            self::assertNull($queue->next($rows, $now, true));
            self::assertNull($queue->next($rows, $now));
        } finally {
            putenv($setting === false ? 'AUT_QUALITY_APPROVED_RULE_V2' : 'AUT_QUALITY_APPROVED_RULE_V2=' . $setting);
        }
    }

    public function testDailyPriorityTieStableAcrossSortingAndNoReuse(): void
    {
        $rows = [ProductionQueue::INPUTS, $this->row('first', 5), $this->row('second', 5), $this->row('urgent', 1),
            $this->row('disabled', 0, false)];
        $entry = $this->store()->claim($rows, 'work-one', $this->now);
        self::assertSame('urgent', $entry['input']['request_id']);
        $this->failure('queue_active', fn() => $this->store()->claim($rows, 'work-two', $this->now->modify('+1 day')));
        $this->failure('queue_duplicate', fn() => $this->store()->claim(
            [...$rows, $this->row('urgent', 1)],
            'work-one',
            $this->now,
        ));
        self::assertSame($entry, $this->store()->claim($rows, 'work-one', $this->now));
        $this->store()->hold($entry, 'fixture_hold', $this->now);
        self::assertSame('IDLE', $this->store()->claim($rows, 'work-two', $this->now)['state']);
        [$header, $first, $second] = $rows;
        $next = $this->store()->claim(
            [$header, $second, $first, $rows[3], $rows[4]],
            'work-two',
            $this->now->modify('+1 day'),
        );
        self::assertSame('first', $next['input']['request_id']);
        self::assertNotSame($entry['request']['run_id'], $next['request']['run_id']);
        $this->failure('queue_request_changed', fn() => $this->store()->requireUnchanged(
            [$header, $this->row('first', 9)],
            $next,
        ));
        $this->failure('registration_disabled', $this->settings->requireQueueRegistration(...));

        $lock = new DriveRun($this->private, 'staging');
        $lock->exclusive(fn() => $this->failure('busy', fn() => $lock->exclusive(static fn() => null)));
    }

    public function testManualIssuanceBypassesOnlyDailyLimitOnLegacyQueue(): void
    {
        $rows = [ProductionQueue::INPUTS, $this->row('first', 0), $this->row('second', 1), $this->row('third', 2)];
        $store = $this->store();
        $first = $store->claim($rows, 'server', $this->now);
        self::assertSame($first, $store->claim($rows, 'server', $this->now, true));
        $held = $store->hold($first, 'fixture_hold', $this->now);
        self::assertSame('IDLE', $store->claim($rows, 'server', $this->now)['state']);
        $second = $store->claim($rows, 'server', $this->now, true);
        self::assertSame('second', $second['input']['request_id']);
        self::assertNotSame($first['request']['run_id'], $second['request']['run_id']);
        self::assertNotSame($first['request']['package_id'], $second['request']['package_id']);
        self::assertSame($held, $store->entry('first'));
        $store->hold($second, 'fixture_hold', $this->now);
        self::assertTrue($store->dispatchSpent($this->now));
        self::assertSame('IDLE', $store->claim($rows, 'server', $this->now)['state']);
        $this->failure('queue_clock', fn() => $store->claim($rows, 'server', $this->now->modify('-1 day'), true));
        putenv('AUT_QUALITY_APPROVED_RULE');
        $this->qualityDenied(fn() => $store->claim($rows, 'server', $this->now, true));
    }

    public function testManualIssuanceCannotBypassStopOrSelectAnotherCommand(): void
    {
        $commands = new QueueCommands(
            $this->private,
            $this->private,
            $this->settings,
            new DriveRun($this->private, 'staging'),
            static fn() => self::fail('Stopped queue must not access Drive'),
            static fn() => self::fail('Stopped queue must not access DB'),
        );
        touch($this->private . '/aut-queue.stop');
        $this->failure('queue_stopped', fn() => $commands->execute('queue-tick', [], true));
        $this->failure('queue_command', fn() => $commands->execute('queue-register', [], true));
    }

    public function testCliManualOptionIsExplicitAndAuditedEvenWhenEnvironmentIsRejected(): void
    {
        foreach (
            [
                ['queue-tick'], ['queue-tick', '--manual-issue'], ['queue-register', '--manual-issue'],
                ['queue-tick', '--manual'], ['queue-tick', '--manual-issue', 'extra'],
            ] as $arguments
        ) {
            $process = proc_open(
                [PHP_BINARY, ROOT . '/bin/content-drive', ...$arguments],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $this->private,
            );
            self::assertIsResource($process);
            fclose($pipes[0]);
            self::assertSame('', stream_get_contents($pipes[1]));
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $valid = $arguments === ['queue-tick'] || $arguments === ['queue-tick', '--manual-issue'];
            self::assertSame($valid ? 1 : 2, proc_close($process));
            if ($valid) {
                $audit = json_decode($error, true, flags: JSON_THROW_ON_ERROR);
                self::assertSame('failed', $audit['result']);
                self::assertSame('environment', $audit['error']);
                self::assertSame(count($arguments) === 2, $audit['manual_issue']);
            } else {
                self::assertSame("Invalid arguments. Use --help.\n", $error);
            }
        }
    }

    public function testOneGrantAndExactSubmissionBeforeUnknownCommit(): void
    {
        $rows = [ProductionQueue::INPUTS, $this->row('first', 0), $this->row('second', 1)];
        $store = $this->store();
        $entry = $store->claim($rows, 'server', $this->now);
        $entry = $this->plan($store, $entry);
        self::assertSame('SECOND', $entry['request']['plan']['P0001']['knowledge']);
        self::assertSame('FIRST', $entry['request']['plan']['P0002']['knowledge']);
        $completion = ['id' => 'completion', 'size' => 15, 'sha256Checksum' => str_repeat('d', 64)];
        $evidence = ['id' => 'private-artifact', 'size' => 20, 'sha256Checksum' => str_repeat('e', 64)];
        $counts = ['requested' => 2, 'produced' => 2, 'passed' => 1, 'held' => 1, 'failed' => 0];
        $ticket = ['file' => ['sha256Checksum' => str_repeat('a', 64)]];
        $entry = $store->grant($entry, 'work-' . str_repeat('1', 32), $ticket);
        $this->failure('queue_executor', fn() => $this->store()->grant($entry, 'work-' . str_repeat('2', 32), $ticket));
        $version = ['version' => '9', 'mimeType' => DriveSettings::ZIP];
        $first = $completion + $version;
        $copy = ['id' => 'copy', 'version' => '1'] + $first;
        $entry = $store->receive($entry, 'completion', [$first]);
        self::assertSame('PRODUCING', $this->store()->active()['state']);
        $this->failure('queue_artifact_changed', fn() => $this->store()->receive(
            $entry,
            'completion',
            [['version' => '8'] + $first],
        ));
        $this->failure('queue_artifact_conflict', fn() => $this->store()->receive(
            $entry,
            'completion',
            [['id' => 'corrupt-copy', 'sha256Checksum' => str_repeat('b', 64)] + $first],
        ));
        $entry = $store->receive($entry, 'completion', [['version' => '10'] + $first]);
        self::assertSame('10', $entry['received']['completion']['completion']['version']);
        self::assertSame($first, QueueSubmissions::select([$copy, $first]));
        self::assertSame($copy, QueueSubmissions::select([$first, $copy], 'copy'));
        self::assertNull(QueueSubmissions::select([$copy], 'completion'));
        $this->failure('queue_artifact_conflict', fn() => QueueSubmissions::select(
            [$first, ['sha256Checksum' => str_repeat('b', 64)] + $copy],
        ));
        $this->failure('queue_counts', fn() => $store->submit(
            $entry,
            $evidence + $version,
            null,
            $counts,
            null,
            $this->now,
        ));
        $this->failure('queue_counts', fn() => $store->submit(
            $entry,
            $evidence + $version,
            $first,
            $counts,
            null,
            $this->now,
        ));
        $entry = $store->submit(
            $entry,
            $evidence + $version,
            $first,
            $counts,
            ['id' => 'observer-record'],
            $this->now,
        );
        self::assertSame('REGISTRATION_WAIT', $entry['state']);
        $unknown = $store->beforeRegistration($entry);
        self::assertSame('RESULT_UNKNOWN', $this->store()->active()['state']);
        $this->failure('queue_transition', fn() => $store->hold($unknown, 'fixture_hold', $this->now));
        $this->failure('queue_active', fn() => $this->store()->claim($rows, 'work-two', $this->now->modify('+1 day')));
        $result = array_intersect_key($entry['request'], array_flip(['environment', 'request_id', 'run_id', 'package_id']))
            + ['result_id' => '8', 'drive_file_id' => $completion['id'], 'drive_version' => '9',
                'zip_sha256' => $completion['sha256Checksum'], 'status' => 'REGISTERED',
                'retryable' => false, 'error' => null, 'counts' => $counts + ['registered' => 1]];
        $this->failure('queue_result', fn() => $store->result(
            $unknown,
            ['drive_version' => '8'] + $result,
            false,
            $this->now,
        ));
        $unsent = $store->result($unknown, $result, false, $this->now);
        self::assertSame('RESULT_UNSENT', $this->store()->active()['state']);
        $partial = $store->result($unsent, $result, true, $this->now);
        self::assertSame('PARTIALLY_REGISTERED', $partial['state']);
        self::assertSame($result, $this->store()->checkpoint());
        self::assertTrue($partial['archive_pending']);
        self::assertNull($this->store()->active());
        $next = $store->claim($rows, 'work-two', $this->now->modify('+1 day'));
        self::assertSame('second', $next['input']['request_id']);
        self::assertFalse($store->archive($partial)['archive_pending']);
        self::assertSame($next, $this->store()->active());
    }

    public function testVersionedWorkPolicyAppliesToNewRunsWithoutAnObservationFile(): void
    {
        $rows = [ProductionQueue::INPUTS, $this->row('legacy-run', 0), $this->row('work-run', 1)];
        $legacy = $this->store();
        $oldEntry = $legacy->claim($rows, 'server', $this->now);
        self::assertArrayNotHasKey('evidence_policy', $oldEntry['request']);
        $oldEntry = $legacy->hold($oldEntry, 'fixture_cutover', $this->now);
        $path = $this->private . '/aut-queue-profile.json';
        $configuration = QueueDocument::read($path);
        unset($configuration['observer'], $configuration['observer_email']);
        $configuration['method'] = QueueProfile::WORK_PROCESS;
        QueueDocument::save($path, $configuration);
        $this->failure('queue_configuration', fn() => QueueProfile::load($this->private, $this->settings));
        $configuration = [
            'format' => 'aut-queue-profile-2',
            'evidence_rule' => QueueProfile::EVIDENCE_RULE,
            'official_mode' => QueueProfile::PUBLIC_REFERENCE,
        ] + $configuration;
        QueueDocument::save($path, $configuration);
        $this->profile = QueueProfile::load($this->private, $this->settings);
        self::assertNull($this->profile->observerEmail);
        $this->now = $this->now->modify('+1 day');
        $store = $this->store();
        self::assertSame($oldEntry, $store->entry('legacy-run'));
        $entry = $this->plan($store, $store->claim($rows, 'server', $this->now));
        self::assertSame($this->profile->evidencePolicy(), $entry['request']['evidence_policy']);
        $entry = $store->grant($entry, 'work-' . str_repeat('2', 32), ['file' => ['id' => 'claim']]);
        $completion = ['id' => 'completion', 'size' => 15, 'sha256Checksum' => str_repeat('d', 64)];
        $evidence = ['id' => 'evidence', 'size' => 20, 'sha256Checksum' => str_repeat('e', 64)];
        $counts = ['requested' => 2, 'produced' => 2, 'passed' => 1, 'held' => 1, 'failed' => 0];
        $this->failure('queue_counts', fn() => $store->submit(
            $entry,
            $evidence,
            $completion,
            $counts,
            ['id' => 'external'],
            $this->now,
        ));
        $ready = $store->submit($entry, $evidence, $completion, $counts, null, $this->now);
        self::assertSame('REGISTRATION_WAIT', $ready['state']);
        self::assertNull($ready['observation']);
    }

    public function testZeroPassDistinguishesHoldAndRejection(): void
    {
        $store = $this->store();
        $rows = [ProductionQueue::INPUTS, $this->row('first', 0), $this->row('second', 1)];
        foreach (['HELD', 'REJECTED'] as $day => $status) {
            $now = $this->now->modify("+$day day");
            $entry = $this->plan($store, $store->claim($rows, 'server', $now));
            $entry = $store->grant($entry, 'work-' . str_repeat('3', 32), ['file' => ['id' => 'claim']]);
            $evidence = ['id' => "artifact-$day", 'size' => 20, 'sha256Checksum' => str_repeat('e', 64)];
            $counts = ['requested' => 2, 'produced' => 2, 'passed' => 0, 'held' => $day === 0 ? 2 : 0,
                'failed' => $day === 0 ? 0 : 2];
            $entry = $store->submit(
                $entry,
                $evidence + ['version' => '1', 'mimeType' => DriveSettings::ZIP],
                null,
                $counts,
                null,
                $now,
            );
            self::assertSame($status, $entry['state']);
            self::assertNull($entry['completion']);
            self::assertNull($store->active());
        }
    }

    /**
     * @param array<string,mixed> $entry
     * @return array<string,mixed>
     */
    private function plan(ProductionQueue $store, array $entry): array
    {
        $scope = ['certification' => AutQualityRule::CERTIFICATION, 'exam' => AutQualityRule::EXAM];
        $coverage = [
            'exam_knowledge' => [$scope + ['knowledge' => 'FIRST', 'active_inclusions' => 3],
                $scope + ['knowledge' => 'SECOND', 'active_inclusions' => 0]],
            'domain_knowledge' => [$scope + ['knowledge' => 'FIRST', 'domain' => 'DOMAIN'],
                $scope + ['knowledge' => 'SECOND', 'domain' => 'DOMAIN']],
        ];
        $receipt = [
            'manifest' => [
                'snapshot_id' => str_repeat('a', 32), 'comparison_digest' => str_repeat('c', 64),
                'environment' => 'staging', 'acquired_at' => $this->now->format('Y-m-d\TH:i:s\Z'),
            ],
            'drive_file_id' => 'support', 'drive_parent_id' => 'support-folder', 'mime_type' => DriveSettings::ZIP,
            'drive_version' => '1', 'zip_sha256' => str_repeat('b', 64), 'zip_size' => 100,
        ];

        return $store->plan($entry, $receipt, $coverage, $this->now);
    }

    /** @return list<string|int|bool> */
    private function row(string $id, int $priority, bool $enabled = true): array
    {
        return [$id, $priority, AutQualityRule::CERTIFICATION, AutQualityRule::EXAM, 2, '', $enabled];
    }

    private function store(bool $initialize = false): ProductionQueue
    {
        return new ProductionQueue($this->private . '/state.json', $this->profile, $initialize);
    }

    private function failure(string $category, Closure $work): void
    {
        try {
            $work();
            self::fail('Expected queue failure');
        } catch (DriveFailure $failure) {
            self::assertSame($category, $failure->category);
        }
    }

    private function qualityDenied(Closure $work): void
    {
        try {
            $work();
            self::fail('Manual issuance must still enforce the approved quality rule');
        } catch (AdminDenied $failure) {
            self::assertContains($failure->getCode(), [409, 422]);
        }
    }
}
