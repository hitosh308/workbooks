<?php
declare(strict_types=1);

namespace App\Test\Support\Dev008;

use App\Service\Admin\AdminAuth;
use App\Service\Admin\AdminDenied;
use App\Service\Content\AutContentArchive;
use App\Service\Content\AutContentPackage;
use App\Service\Content\AutEvidenceVerification;
use App\Service\Content\AutPublication;
use App\Service\Content\AutQualityRule;
use App\Service\Content\AutRegistration;
use App\Service\Content\AutRegistrationRequest;
use App\Service\Content\Cnt122QualityRule;
use App\Service\Content\ImportPackage;
use App\Service\Content\ImportPlan;
use App\Service\Content\PreregistrationReview;
use App\Service\Content\Publication;
use App\Service\Content\QuestionContent;
use App\Service\Content\Queue\BatchEvidence;
use App\Service\Content\Queue\BatchQueue;
use App\Service\Content\Queue\ProductionQueue;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Content\Queue\QueueEvidence;
use App\Service\Content\Queue\QueueEvidenceArchive;
use App\Service\Content\Queue\QueueProfile;
use App\Service\Drive\BatchFiles;
use App\Service\Drive\DriveRun;
use App\Service\Drive\DriveSettings;
use App\Service\Drive\QueueCommands;
use App\Service\Drive\RegistrationDrive;
use App\Service\Drive\SupportArchive;
use App\Service\Drive\SupportReceipts;
use App\Service\Question\ExplanationService;
use App\Test\TestCase\Service\Drive\DriveClientTest;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Database\Exception\QueryException;
use Cake\Database\StatementInterface;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use ZipArchive;

final class AutRegistrationMysqlTest extends DriveClientTest
{
    private const LIMIT = 33554432;
    private const SCOPE = ['staging', 'FIXTURE-CERT', 'FIXTURE-EXAM'];

    private ?Connection $db = null;
    private array $documents = [];
    private array $support = [];
    private array $upload = [];
    private array $audits = [];
    private bool $ownsMasters = false;
    private string $fixtureCertification = 'FIXTURE-CERT';
    private bool $ownsApprovalAdmin = false;

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $db = $this->db;
            if ($this->ownsApprovalAdmin) {
                $this->removeApprovalFixture($db);
            }
            $this->removeFixtureRegistrations($db);
            $cert = "(SELECT id FROM certifications WHERE code='{$this->fixtureCertification}')";
            if ($this->ownsMasters) {
                $exam = "(SELECT id FROM exam_versions WHERE certification_id=$cert)";
                $db->execute("DELETE FROM exam_domain_knowledge_items WHERE exam_domain_id IN
                    (SELECT id FROM exam_domains WHERE exam_version_id IN $exam)");
                $db->execute("DELETE FROM exam_domains WHERE exam_version_id IN $exam");
                $db->execute("DELETE FROM exam_versions WHERE certification_id=$cert");
                $db->execute('DELETE FROM certifications WHERE code=?', [$this->fixtureCertification]);
                $db->execute("DELETE FROM knowledge_items WHERE code='FIXTURE-KNOWLEDGE'");
                $db->execute("DELETE FROM sources WHERE code='FIXTURE-SOURCE'");
            }
        }

        parent::tearDown();
    }

    private function removeFixtureRegistrations(Connection $db): void
    {
        $db->execute('DELETE FROM aut_preregistration_reviews');
        $db->execute('DELETE FROM aut_registration_results');
        $cert = "(SELECT id FROM certifications WHERE code='{$this->fixtureCertification}')";
        $questions = "(SELECT id FROM questions WHERE certification_id=$cert)";
        $versions = "(SELECT id FROM question_versions WHERE question_id IN $questions)";
        $db->execute("DELETE FROM exam_question_domains WHERE exam_question_id IN
            (SELECT id FROM exam_questions WHERE question_id IN $questions)");
        $db->execute("DELETE FROM exam_questions WHERE question_id IN $questions");
        $db->execute("DELETE FROM question_choices WHERE question_version_id IN $versions");
        $db->execute("DELETE FROM question_version_sources WHERE question_version_id IN $versions");
        $db->execute("DELETE FROM question_versions WHERE question_id IN $questions ORDER BY version_no DESC");
        $db->execute("DELETE FROM questions WHERE certification_id=$cert");
    }

    private function removeApprovalFixture(Connection $db): void
    {
        $admin = "(SELECT id FROM admins WHERE login_id='aut006-owner')";
        $reviews = "(SELECT id FROM quality_reviews WHERE review_type='AUT_PREREGISTRATION')";
        $db->execute("UPDATE question_versions SET approved_quality_review_id=NULL
            WHERE approved_quality_review_id IN $reviews");
        $db->execute("DELETE FROM quality_review_items WHERE quality_review_id IN $reviews");
        $db->execute("DELETE FROM quality_reviews WHERE review_type='AUT_PREREGISTRATION'");
        $db->execute("DELETE FROM publication_events WHERE admin_id IN $admin");
        $db->execute("DELETE FROM admin_audit_logs WHERE admin_id IN $admin
            OR (target_type='admin' AND target_id IN $admin)");
        $db->execute("DELETE FROM admin_sessions WHERE admin_id IN $admin");
        $db->execute("DELETE FROM admins WHERE login_id='aut006-owner'");
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testBatchRegistersVerifiedQuestions(bool $allPass): void
    {
        $this->fixture(seed: false);
        $this->fixtureCertification = AutQualityRule::CERTIFICATION;
        $replacements = ['FIXTURE-CERT' => AutQualityRule::CERTIFICATION, 'FIXTURE-EXAM' => AutQualityRule::EXAM];
        $this->documents['content.json'] = json_decode(
            strtr(self::encode($this->documents['content.json']), $replacements),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $this->seedMasters();
        $sandbox = $this->work . '/formal';
        self::assertTrue(mkdir($sandbox, 0700));
        $db = $this->db;
        $projection = ['format' => 'aut-comparison-2', 'cutoff' => BatchQueue::now(), 'counts' => [], 'rows' => []];
        $support = SupportArchive::create($db, $sandbox, 'staging', self::LIMIT, $projection);
        SupportReceipts::confirm($this->work, $support);
        $fixture = $sandbox . '/fixture';
        self::assertTrue(mkdir($fixture, 0700));
        $script = ROOT . '/tools/content/tests/aut007_acceptance.py';
        $option = $allPass ? '--batch-full-fixture' : '--batch-fixture';
        exec('python3 -B ' . escapeshellarg($script) . ' ' . $option . ' ' . escapeshellarg($sandbox . '/support.zip')
            . ' ' . escapeshellarg($fixture) . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
        if (!$allPass) {
            $this->checkPairedHeld($fixture . '/paired', $db, $support);
        }
        $queue = QueueDocument::decode(file_get_contents($fixture . '/queue.json'));
        $request = $queue['request'];
        $path = $fixture . '/completion.zip';
        $pkg = AutContentPackage::verify(
            $path,
            'staging',
            AutQualityRule::CERTIFICATION,
            AutQualityRule::EXAM,
            $support,
            rule: AutQualityRule::BATCH,
        );
        $zip = new ZipArchive();
        self::assertTrue($zip->open($sandbox . '/support.zip'));
        $data = ['authoring' => QueueDocument::decode($zip->getFromName(SupportArchive::AUTHORING)),
            'coverage' => QueueDocument::decode($zip->getFromName(SupportArchive::COVERAGE)), 'projection' => $projection];
        $zip->close();
        $archive = new QueueEvidenceArchive($fixture . '/evidence.zip', self::LIMIT);
        $proof = BatchEvidence::verify($archive, $request, $data, $queue['official_examples'], $pkg);
        $archive->close();
        if (!$allPass) {
            $common = QueueDocument::decode(file_get_contents($fixture . '/common/queue.json'));
            $archive = new QueueEvidenceArchive($fixture . '/common/evidence.zip', self::LIMIT);
            $held = BatchEvidence::verify($archive, $common['request'], $data, $common['official_examples'], null);
            self::assertTrue($held->report['batch_hold']);
            self::assertNull($held->submission['completion']);
            self::assertSame(47, $held->report['unproduced']);
            $archive->close();
            $this->checkBatchMutations($fixture, $queue, $data, $pkg);
            $this->checkMixedAttempts($fixture, $queue, $data);
        }
        self::assertNull($proof->supportVersion);
        self::assertSame($allPass ? 0 : 2, $proof->report['quality_summary']['detected_major_defects']);
        self::assertSame(
            ['passed' => 0, 'registration' => null, 'publication' => null],
            $proof->report['quality_summary']['residual_major_defects'],
        );
        $rule = getenv('AUT_QUALITY_APPROVED_RULE_V2');
        $config = ['version' => AutQualityRule::BATCH, 'enabled' => true, 'approval_ref' => AutQualityRule::BATCH_APPROVAL,
            'environment' => 'staging', 'certification' => AutQualityRule::CERTIFICATION, 'exam' => AutQualityRule::EXAM,
            'media' => 'NONE', 'masters' => 'EXISTING_ONLY', 'starts_at' => $support['acquired_at'],
            'skill_commit' => $request['skill_commit'], 'publication_holds' => [], 'required_checks' => AutQualityRule::REQUIRED];
        try {
            putenv('AUT_QUALITY_APPROVED_RULE_V2=' . self::encode($config));
            $process = function (string $path, AutContentPackage $pkg, BatchEvidence $proof) use ($request, $support, $db) {
                $file = ['id' => $proof->submission['completion']['id'], 'version' => '1', 'size' => $pkg->zipSize,
                    'sha256Checksum' => $pkg->zipSha256, 'mimeType' => DriveSettings::ZIP];
                $trusted = new AutRegistrationRequest(
                    'staging',
                    $request['request_id'],
                    $request['run_id'],
                    $request['certification'],
                    $request['exam'],
                    50,
                    AutQualityRule::BATCH,
                    $proof->submission['completion']['id'],
                    '1',
                    $pkg->zipSha256,
                    $support['snapshot_id'],
                    evidenceVerification: $proof,
                );

                return AutRegistration::process(
                    $db,
                    $this->work,
                    $path,
                    'staging',
                    $file,
                    static fn() => $trusted,
                    static function (): void {
                    },
                );
            };
            $run = new DriveRun($this->private, 'staging');
            $registered = $run->exclusive(function () use ($run, $process, $path, $pkg, $proof) {
                $this->failure('busy', fn() => $run->exclusive(static fn() => $process($path, $pkg, $proof)));

                return $process($path, $pkg, $proof);
            });
            self::assertSame('REGISTERED', $registered['status'], self::encode($registered));
            self::assertSame($allPass ? 50 : 48, $registered['counts']['registered']);
            self::assertSame($registered, $process($path, $pkg, $proof));
            if ($allPass) {
                self::assertSame(50, $this->reviewCount());
                $this->checkBatchDailyResultRecovery($fixture, $request, $registered, $run);

                return;
            }
            $otherPath = $fixture . '/alternate/completion.zip';
            $other = AutContentPackage::verify(
                $otherPath,
                'staging',
                AutQualityRule::CERTIFICATION,
                AutQualityRule::EXAM,
                $support,
                rule: AutQualityRule::BATCH,
            );
            $archive = new QueueEvidenceArchive($fixture . '/alternate/evidence.zip', self::LIMIT);
            $alternate = BatchEvidence::verify($archive, $request, $data, $queue['official_examples'], $other);
            self::assertSame('3', $alternate->supportVersion);
            $archive->close();
            self::assertNotSame($proof->submission['attempt_id'], $alternate->submission['attempt_id']);
            self::assertSame('request_registered', $process($otherPath, $other, $alternate)['error']);
            self::assertSame(1, (int)$db->execute(
                'SELECT COUNT(*) FROM aut_registration_results WHERE registered_request_id=?',
                [$request['request_id']],
            )->fetchColumn(0));
            self::assertSame(48, $this->reviewCount());
            $this->checkBatchProjection($fixture, $request, $registered, $db);
            $auth = new AdminAuth($db);
            $this->ownsApprovalAdmin = true;
            $temporary = $auth->provision('init', 'aut006-owner');
            $password = bin2hex(random_bytes(24));
            $auth->change($auth->login('aut006-owner', $temporary), $temporary, $password);
            $token = $auth->login('aut006-owner', $password);
            putenv('APP_ENV=staging');
            $page = (new AutPublication($db))->dashboard((int)$registered['result_id'], PHP_INT_MAX, 1, true);
            self::assertSame(48, $page['counts']['pending'], self::encode(array_column($page['rows'], 'blocked')));
            $payload = ['result' => $registered['result_id']];
            foreach ($page['rows'] as $row) {
                $id = $row['question_version_id'];
                self::assertArrayNotHasKey('score', $row['basis']);
                self::assertSame(AutPublication::BATCH, $row['basis']['contract']);
                $payload['selected'][] = $id . ':' . $row['basis']['revision'];
                $payload['parents'][$id] = '1';
            }
            $config['skill_commit'] = str_repeat('a', 40);
            $config['previous_skills'] = [[
                'skill_commit' => $request['skill_commit'], 'starts_at' => $config['starts_at'],
                'stops_at' => BatchQueue::now(),
            ]];
            $config['starts_at'] = BatchQueue::now();
            $history = $config['previous_skills'];
            foreach ([[], [$history[0], $history[0]], [['stops_at' => $pkg->manifest['created_at']] + $history[0]]] as $bad) {
                putenv('AUT_QUALITY_APPROVED_RULE_V2=' . self::encode(['previous_skills' => $bad] + $config));
                $page = (new AutPublication($db))->dashboard((int)$registered['result_id'], PHP_INT_MAX, 1, true);
                self::assertSame(48, $page['counts']['held']);
            }
            putenv('AUT_QUALITY_APPROVED_RULE_V2=' . self::encode($config));
            try {
                AutQualityRule::requireActive($pkg->manifest, new DateTimeImmutable(), 'staging');
                self::fail('Historical SHA authorized a new submission');
            } catch (AdminDenied $denied) {
                self::assertSame(422, $denied->getCode());
            }
            $rotated = (new AutPublication($db))->dashboard((int)$registered['result_id'], PHP_INT_MAX, 1, true);
            self::assertSame(48, $rotated['counts']['pending']);
            $config['enabled'] = false;
            $config['publication_holds'] = [$registered['package_id']];
            putenv('AUT_QUALITY_APPROVED_RULE_V2=' . self::encode($config));
            $blocked = (new AutPublication($db))->dashboard((int)$registered['result_id'], PHP_INT_MAX, 1, true);
            self::assertSame(48, $blocked['counts']['held']);
            $config['publication_holds'] = [];
            putenv('AUT_QUALITY_APPROVED_RULE_V2=' . self::encode($config));
            $approved = $auth->importOperation(
                $token,
                'quality-aut-publish',
                static fn(int $admin) => (new Publication($db))->approveAut($payload, $admin),
                password: $password,
                targetType: 'publication_event',
                ownerOnly: true,
            );
            self::assertNotEmpty($approved['group']);
            self::assertCount(48, (new ExplanationService($db))->ready(array_keys($payload['parents'])));
            $version = array_key_first($payload['parents']);
            $adopted = (int)$db->execute(
                'SELECT approved_quality_review_id FROM question_versions WHERE id=?',
                [$version],
            )->fetchColumn(0);
            $db->execute("UPDATE question_versions SET status='SUSPENDED' WHERE id=?", [$version]);
            $publication = new Publication($db);
            $owner = (int)$db->execute("SELECT id FROM admins WHERE login_id='aut006-owner'")->fetchColumn(0);
            $db->transactional(static fn() => $publication->change('republish', [
                'selected' => [$adopted], 'revision' => [$adopted => $publication->autMaintenance($adopted)['revision']],
                'reason' => 'fixture',
            ], $owner, true));
            self::assertSame($adopted, (int)$db->execute("SELECT approved_quality_review_id FROM question_versions
                WHERE id=? AND status='PUBLISHED'", [$version])->fetchColumn(0));
        } finally {
            putenv('APP_ENV=dev004-isolated');
            putenv($rule === false ? 'AUT_QUALITY_APPROVED_RULE_V2' : 'AUT_QUALITY_APPROVED_RULE_V2=' . $rule);
        }
    }

    /**
     * @param array<string,mixed> $request
     * @param array<string,mixed> $result
     */
    private function checkBatchDailyResultRecovery(string $fixture, array $request, array $result, DriveRun $run): void
    {
        $this->comparisonQueue($request);
        $config = QueueDocument::read($this->private . '/drive.json');
        $this->profile(['registration_enabled' => '1', 'max_attempts' => '1'] + $config);
        $settings = DriveSettings::load($this->private, 'staging');
        $profile = QueueProfile::load($this->private, $settings);
        $batch = new BatchQueue($this->private, $profile, true);
        $id = $request['request_id'];
        $attempt = $this->batchAttempt($fixture);
        $completion = $this->batchFile($fixture . '/completion.zip', $attempt, $result['drive_file_id']);
        $completion['version'] = $result['drive_version'];
        $evidence = $this->batchFile($fixture . '/evidence.zip', $attempt, 'evidence-one');
        $journal = $this->private . '/aut-batch-state.json';
        QueueDocument::save($journal, [
            'active' => $id,
            'last_day' => (new DateTimeImmutable('yesterday', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d'),
            'waiting' => [$id => 0, 'next-request' => 1],
            'entries' => [$id => [
                'request' => $request, 'profile' => $profile->digest, 'state' => 'RECEIVED', 'published' => true,
                'attempt_id' => $attempt, 'package_id' => $result['package_id'], 'counts' => $result['counts'],
                'completion' => $completion, 'evidence' => $evidence, 'attempts' => [],
                'db_resolution_required' => true, 'results_pending' => false, 'sheet_pending' => true,
            ]],
        ] + $batch->state());

        $queue = '{}';
        $queueVersion = 1;
        $rows = [['values' => array_map(static fn($value) => [
            'userEnteredValue' => ['stringValue' => $value],
        ], BatchQueue::HEADER)]];
        $fault = 'artifact';
        $queueWrites = $sheetWrites = 0;
        $this->override = function (RequestInterface $http) use (
            $completion,
            $evidence,
            $fixture,
            $request,
            &$queue,
            &$queueVersion,
            &$rows,
            &$fault,
            &$queueWrites,
            &$sheetWrites,
        ): ?array {
            $id = basename($http->getUri()->getPath());
            $media = str_contains($http->getUri()->getQuery(), 'alt=media');
            if (in_array($id, ['evidence', 'requests'], true)) {
                return [200, ['id' => $id, 'trashed' => false, 'parents' => ['exchange'], 'mimeType' => DriveSettings::FOLDER]];
            }
            if ($id === $completion['id'] || $id === $evidence['id']) {
                $role = $id === $completion['id'] ? 'completion' : 'evidence';
                $file = $role === 'completion' ? $completion : $evidence;
                if ($media) {
                    return $fault === 'artifact' ? [503, 'private response'] : [200, file_get_contents("$fixture/$role.zip")];
                }

                return [200, [
                    'parents' => [$role === 'completion' ? 'pending' : 'evidence'], 'trashed' => false,
                    'name' => $request['run_id'] . '-' . $file['attempt'] . '-' . $role . '.zip',
                    'createdTime' => $file['submitted_at'], 'size' => (string)$file['size'],
                    'owners' => [['emailAddress' => 'worker@example.invalid']],
                    'lastModifyingUser' => ['emailAddress' => 'worker@example.invalid'],
                ] + $file];
            }
            if ($id === 'fixed-queue') {
                if ($http->getMethod() === 'PATCH') {
                    $queue = (string)$http->getBody();
                    $queueVersion++;
                    $queueWrites++;
                }

                return $media ? [200, $queue] : [200, [
                    'id' => $id, 'trashed' => false, 'parents' => ['requests'], 'name' => 'queue.json',
                    'mimeType' => DriveSettings::JSON, 'version' => (string)$queueVersion, 'size' => (string)strlen($queue),
                    'sha256Checksum' => hash('sha256', $queue),
                ]];
            }
            if ($id === 'display:batchUpdate') {
                $rows = QueueDocument::decode((string)$http->getBody())['requests'][0]['updateCells']['rows'];
                $sheetWrites++;

                return [503, 'lost response'];
            }
            if ($id === 'display') {
                if ($http->getUri()->getHost() === 'sheets.googleapis.com') {
                    return [200, ['sheets' => [['properties' => ['sheetId' => 42, 'title' => 'ResultsV2'],
                        'data' => [['rowData' => $rows]]]]]];
                }

                return [200, ['id' => $id, 'trashed' => false, 'parents' => ['requests'],
                    'mimeType' => 'application/vnd.google-apps.spreadsheet', 'version' => '4',
                    'owners' => [['emailAddress' => 'owner@example.invalid']], 'capabilities' => ['canEdit' => true]]];
            }
            if ($id === 'results' && $fault === 'result_readback' && $http->getMethod() === 'GET' && $this->patches > 0) {
                return [503, 'private response'];
            }

            return null;
        };
        QueueDocument::save($this->work . '/queue-publication.json', [
            'generation' => 'prior', 'environment' => 'staging',
            'confirmed' => ['id' => 'fixed-queue', 'version' => '1', 'sha256Checksum' => hash('sha256', $queue)],
        ]);
        $daily = fn(string $command) => $run->exclusive(fn() => (new QueueCommands(
            $this->private,
            $this->work,
            $settings,
            $run,
            $this->client(...),
            fn() => $this->db,
        ))->execute($command, []));
        self::assertTrue($this->failure('transport', fn() => $daily('queue-register'))->retryable);
        self::assertTrue(QueueDocument::read($journal)['entries'][$id]['db_resolution_required']);
        self::assertSame(0, $this->patches);

        $fault = null;
        $original = $this->work . '/in-batch-' . $completion['sha256Checksum'] . '.zip';
        $this->write($original, 'modified original');
        self::assertFalse($this->failure('evidence_hash', fn() => $daily('queue-tick'))->retryable);
        self::assertSame('modified original', file_get_contents($original));
        self::assertTrue(QueueDocument::read($journal)['entries'][$id]['db_resolution_required']);
        $this->write($original, file_get_contents($fixture . '/completion.zip'));

        $fault = 'result_readback';
        $this->disconnect = true;
        $failure = $this->failure('transport', fn() => $daily('queue-tick'));
        self::assertTrue($failure->retryable && $failure->updateUnconfirmed);
        $saved = QueueDocument::read($journal)['entries'][$id];
        self::assertSame('DONE', $saved['state']);
        self::assertFalse($saved['db_resolution_required']);
        self::assertTrue($saved['results_pending']);

        $fault = null;
        $this->disconnect = false;
        self::assertTrue($this->failure('transport', fn() => $daily('queue-register'))->updateUnconfirmed);
        self::assertSame('transport', QueueDocument::read($journal)['sheet_error']);
        $recovered = $daily('queue-tick');
        self::assertSame($result, $recovered['result']);
        self::assertFalse($recovered['results_pending']);
        self::assertFalse($recovered['sheet_pending']);
        $final = QueueDocument::read($journal);
        self::assertNull($final['active']);
        self::assertArrayNotHasKey('outbox', $final);
        self::assertArrayNotHasKey('next-request', $final['entries']);
        self::assertSame(1, $this->patches);
        self::assertSame(1, $queueWrites);
        self::assertSame(1, $sheetWrites);
        self::assertSame(50, $this->reviewCount());
        self::assertSame(1, (int)$this->db->execute('SELECT COUNT(*) FROM aut_registration_results')->fetchColumn(0));
    }

    /**
     * @param array<string,mixed> $queue
     * @param array<string,mixed> $data
     */
    private function checkBatchMutations(string $fixture, array $queue, array $data, AutContentPackage $pkg): void
    {
        foreach (['score', 'ratings', 'unrounded'] as $field) {
            $reviews = $pkg->reviews;
            $reviews['reviews'][0][$field] = 100;
            try {
                AutContentArchive::document(self::encode($reviews), 'aut-reviews-2');
                self::fail('An old scoring field passed the new schema');
            } catch (AdminDenied $error) {
                self::assertStringContainsString('Schema', $error->getMessage());
            }
        }
        foreach (
            ['batch_independence', 'batch_process', 'evidence_hash', 'batch_quality', 'attempt_counts',
            'worker', 'zip_size', 'zip_sha256', 'version', 'batch_reason'] as $category
        ) {
            $path = $fixture . '/' . $category . '.zip';
            copy($fixture . '/evidence.zip', $path);
            $zip = new ZipArchive();
            self::assertTrue($zip->open($path));
            $index = QueueDocument::decode($zip->getFromName('external-evidence.json'));
            $ref = $index['deliveries']['delivery-1-0'];
            if ($category === 'batch_independence') {
                $index['deliveries']['delivery-1-1'] = $ref;
                $category = 'batch_process';
            } elseif ($category === 'batch_process') {
                $object = QueueDocument::decode($zip->getFromName('objects/' . $ref['reference']));
                $object['work_launch']['inherited_context'] = 'AUTHOR';
                $raw = self::encode($object);
                $sha = hash('sha256', $raw);
                $index['deliveries']['delivery-1-0'] = [
                    'sha256' => $sha, 'reference' => 'sha-' . $sha, 'size' => strlen($raw),
                ] + $ref;
                $zip->addFromString('objects/sha-' . $sha, $raw);
            } elseif ($category === 'batch_reason') {
                $dispositions = QueueDocument::decode($zip->getFromName('dispositions.json'));
                unset($dispositions['reasons']['P0001']);
                $zip->addFromString('dispositions.json', self::encode($dispositions));
            } elseif ($category === 'evidence_hash') {
                $zip->addFromString('objects/' . $ref['reference'], '{}');
            } elseif (in_array($category, ['worker', 'zip_size', 'zip_sha256', 'version'], true)) {
                $index['observation'][$category] = 'other';
                $category = 'batch_support';
            } else {
                $report = QueueDocument::decode($zip->getFromName('result.json'));
                if ($category === 'attempt_counts') {
                    $report['counts']['passed']++;
                } else {
                    $report['quality_summary']['detected_major_defects'] = 0;
                }
                $zip->addFromString('result.json', self::encode($report));
            }
            $zip->addFromString('external-evidence.json', self::encode($index));
            $zip->close();
            $archive = new QueueEvidenceArchive($path, self::LIMIT);
            $this->failure($category, static fn() => BatchEvidence::verify(
                $archive,
                $queue['request'],
                $data,
                $queue['official_examples'],
                $pkg,
            ));
            $archive->close();
        }
    }

    /** @return array<string,mixed> */
    private function batchFile(string $path, string $attempt, string $id): array
    {
        $bytes = file_get_contents($path);
        $sha = hash('sha256', $bytes);
        $this->write($this->work . '/in-batch-' . $sha . '.zip', $bytes);

        return ['id' => $id, 'mimeType' => DriveSettings::ZIP, 'sha256Checksum' => $sha,
            'size' => strlen($bytes), 'version' => '3', 'attempt' => $attempt, 'submitted_at' => BatchQueue::now()];
    }

    /**
     * @param array<string,mixed> $queue
     * @param array<string,mixed> $data
     */
    private function checkMixedAttempts(string $fixture, array $queue, array $data): void
    {
        $first = $this->batchAttempt($fixture);
        $next = $this->batchAttempt($fixture . '/alternate');
        $files = new BatchFiles($this->work, $this->client(), self::LIMIT);
        $entry = ['request' => $queue['request'], 'attempts' => [
            $first => ['completion' => ['completion' => $this->batchFile($fixture . '/completion.zip', $first, 'completion')]],
            $next => ['completion' => ['alternate' => $this->batchFile($fixture . '/alternate/completion.zip', $next, 'alternate')],
                'evidence' => ['second' => $this->batchFile($fixture . '/alternate/evidence.zip', $next, 'second')]],
        ]];
        $official = $queue['official_examples'];
        foreach (['evidence_pending', 'attempt_counts', 'batch_reason', 'batch_process', 'evidence_hash'] as $reason) {
            if ($reason !== 'evidence_pending') {
                $bad = $this->batchFile($fixture . '/' . $reason . '.zip', $first, 'first');
                $entry['attempts'][$first]['evidence'] = ['first' => $bad];
                self::assertFileExists($this->work . '/in-batch-' . $bad['sha256Checksum'] . '.zip');
            }
            if (in_array($reason, ['batch_process', 'evidence_hash'], true)) {
                $this->failure($reason, static fn() => $files->select($entry, $data, $official));
                continue;
            }
            $selected = $files->select($entry, $data, $official);
            self::assertSame($next, $selected[0]->submission['attempt_id']);
            self::assertSame($reason, $entry['attempts'][$first]['error']);
            if ($reason === 'attempt_counts') {
                $fixed = ['attempt_id' => $first, 'evidence' => $bad] + $entry;
                $this->failure($reason, static fn() => $files->select($fixed, $data, $official));
            }
        }
        $original = $entry['attempts'][$next]['evidence']['second'];
        $pending = ['request' => $queue['request'], 'attempts' => [$next => $entry['attempts'][$next]]];
        unlink($this->work . '/in-batch-' . $original['sha256Checksum'] . '.zip');
        $unavailable = true;
        $run = $queue['request']['run_id'];
        $this->override = static function (RequestInterface $http) use ($original, $fixture, $run, &$unavailable): ?array {
            return match (basename($http->getUri()->getPath())) {
                'evidence' => [200, ['id' => 'evidence', 'trashed' => false, 'parents' => ['exchange'],
                    'mimeType' => DriveSettings::FOLDER]],
                'second' => str_contains($http->getUri()->getQuery(), 'alt=media')
                    ? ($unavailable ? [503, 'private response'] : [200, file_get_contents("$fixture/alternate/evidence.zip")])
                    : [200, [
                        'parents' => ['evidence'], 'trashed' => false,
                        'name' => $run . '-' . $original['attempt'] . '-evidence.zip',
                        'createdTime' => $original['submitted_at'], 'size' => (string)$original['size'],
                        'owners' => [['emailAddress' => 'worker@example.invalid']],
                        'lastModifyingUser' => ['emailAddress' => 'worker@example.invalid'],
                    ] + $original],
                default => null,
            };
        };
        $receive = fn() => $files->select($pending, $data, $official);
        self::assertTrue($this->failure('transport', $receive)->retryable);
        $unavailable = false;
        self::assertSame($next, $receive()[0]->submission['attempt_id']);
        $this->override = null;
    }

    /** @param array<string,mixed> $request */
    private function comparisonQueue(array $request): QueueProfile
    {
        $this->profile([
            'results_sheet_id' => 'display', 'results_tab_id' => '42',
            'queue_enabled' => '1', 'queue_file_id' => 'fixed-queue', 'queue_sheet_id' => 'owner-sheet',
            'queue_worker_email' => 'worker@example.invalid', 'queue_owner_email' => 'owner@example.invalid',
            'request_folder_id' => 'requests', 'evidence_folder_id' => 'evidence', 'processed_folder_id' => 'processed',
        ]);
        QueueDocument::save($this->private . '/aut-queue-profile.json', [
            'format' => 'aut-queue-profile-3', 'environment' => 'staging', 'generation' => 'fixture',
            'worker' => 'work', 'method' => 'WORK_PROCESS', 'evidence_rule' => QueueProfile::EVIDENCE_RULE,
            'official_mode' => 'RETAINED_ORIGINAL', 'official_index_sha256' => str_repeat('b', 64),
            'rule_version' => AutQualityRule::BATCH, 'approval_ref' => AutQualityRule::BATCH_APPROVAL,
            'skill_commit' => $request['skill_commit'], 'max_requested' => 50,
            'allocation' => [['weight' => 1] + $request['plan']['P0001']],
        ]);
        QueueDocument::save($this->private . '/aut-queue-state.json', [
            'format' => 'aut-production-queue-1', 'generation' => 'prior', 'environment' => 'staging',
            'active' => null, 'last_day' => null, 'entries' => [],
        ]);

        return QueueProfile::load($this->private);
    }

    /**
     * @param array<string,mixed> $request
     * @param array<string,mixed> $result
     */
    private function checkBatchProjection(string $fixture, array $request, array $result, Connection $db): void
    {
        $policy = $this->comparisonQueue($request);
        $file = $this->batchFile($fixture . '/evidence.zip', $this->batchAttempt($fixture), 'evidence-one');
        $sha = $file['sha256Checksum'];
        $this->override = static function (RequestInterface $http) use ($file, $request): ?array {
            $id = basename($http->getUri()->getPath());
            if ($id === 'evidence') {
                return [200, ['id' => $id, 'trashed' => false, 'parents' => ['exchange'], 'mimeType' => DriveSettings::FOLDER]];
            }
            if ($id === 'files') {
                return [200, ['files' => [[
                    'parents' => ['evidence'], 'name' => $request['run_id'] . '-' . $file['attempt'] . '-evidence.zip',
                    'createdTime' => $file['submitted_at'], 'size' => (string)$file['size'], 'trashed' => false,
                    'owners' => [['emailAddress' => 'worker@example.invalid']],
                    'lastModifyingUser' => ['emailAddress' => 'worker@example.invalid'],
                ] + $file]]];
            }

            return null;
        };
        $batch = new BatchQueue($this->private, $policy, !is_file($this->private . '/aut-batch-state.json'));
        QueueDocument::save($this->private . '/aut-batch-state.json', ['entries' => [
            $request['request_id'] => [
                'state' => 'DONE', 'request' => $request, 'result' => $result, 'counts' => $result['counts'],
                'evidence' => $file, 'attempt_id' => $file['attempt'],
                'attempts' => [$file['attempt'] => ['evidence' => [$file['id'] => $file]]],
            ],
        ]] + $batch->state());
        $batch = new BatchQueue($this->private, $policy);
        $files = new BatchFiles($this->work, $this->client(), self::LIMIT);
        $projection = $files->projection($batch, $db);
        self::assertSame(48, $projection['mapped_count']);
        self::assertSame(['FAIL' => 2], $projection['counts']);
        self::assertSame($sha, $projection['rows'][0]['original']['sha256']);
        $next = $fixture . '/next';
        mkdir($next, 0700);
        $manifest = SupportArchive::create($db, $next, 'staging', self::LIMIT, $projection);
        self::assertSame(48, $manifest['projection']['mapped_count']);
        self::assertGreaterThanOrEqual(48, $manifest['counts']['questions']);
        $reader = 'import sys,contract; contract.read_support(open(sys.argv[1],"rb").read(),"staging",batch=True)';
        exec('cd ' . escapeshellarg(ROOT . '/tools/content/skills/shikakumo-preregistration')
            . ' && python3 -B -c ' . escapeshellarg($reader) . ' ' . escapeshellarg($next . '/support.zip')
            . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
        $this->failure('capacity', static fn() => SupportArchive::verify($next . '/support.zip', 'staging', 100));
        $this->write($this->work . '/in-batch-' . $sha . '.zip', 'changed');
        $this->failure('evidence_hash', static fn() => $files->projection($batch, $db));
        $this->checkPartial($fixture, $request, $db, $batch, $policy);
        $this->override = null;
    }

    /** @param array<string,mixed> $support */
    private function checkPairedHeld(string $fixture, Connection $db, array $support): void
    {
        $request = QueueDocument::decode(file_get_contents($fixture . '/queue.json'))['request'];
        $policy = $this->comparisonQueue($request);
        $batch = new BatchQueue($this->private, $policy, true);
        $attempt = $this->batchAttempt($fixture);
        $completion = $this->batchFile($fixture . '/completion.zip', $attempt, 'completion');
        $evidence = $this->batchFile($fixture . '/evidence.zip', $attempt, 'paired-evidence');
        $id = $request['request_id'];
        $entry = ['state' => 'HELD', 'error' => 'batch_invalid', 'db_resolution_required' => false, 'request' => $request,
            'attempts' => [$attempt => ['completion' => ['completion' => $completion],
                'evidence' => ['paired-evidence' => $evidence]]]];
        $journal = $this->private . '/aut-batch-state.json';
        QueueDocument::save($journal, ['entries' => [$id => $entry]] + $batch->state());
        $late = false;
        $this->override = static function (RequestInterface $http) use (
            &$completion,
            &$evidence,
            &$late,
            $request,
            $fixture,
        ): ?array {
            $id = basename($http->getUri()->getPath());
            $query = $http->getUri()->getQuery();
            if (in_array($id, ['pending', 'evidence'], true)) {
                return [200, ['id' => $id, 'trashed' => false, 'parents' => ['exchange'], 'mimeType' => DriveSettings::FOLDER]];
            }
            if (!in_array($id, ['files', 'completion', 'paired-evidence', 'late'], true)) {
                return null;
            }
            $pending = $id === 'completion' || str_contains($query, 'pending');
            $role = $pending ? 'completion' : 'evidence';
            $file = $pending ? $completion : $evidence;
            if (str_contains($query, 'alt=media')) {
                return [200, file_get_contents($fixture . '/' . $role . '.zip')];
            }
            $metadata = [
                'parents' => [$pending ? 'pending' : 'evidence'],
                'name' => $request['run_id'] . '-' . $file['attempt'] . '-' . $role . '.zip',
                'createdTime' => $file['submitted_at'], 'size' => (string)$file['size'], 'trashed' => false,
                'owners' => [['emailAddress' => 'worker@example.invalid']],
                'lastModifyingUser' => ['emailAddress' => 'worker@example.invalid'],
            ] + $file;

            if ($id !== 'files') {
                return [200, $id === 'late' ? ['id' => 'late'] + $metadata : $metadata];
            }

            return [200, ['files' => !$pending && $late ? [$metadata, ['id' => 'late'] + $metadata] : [$metadata]]];
        };
        $files = new BatchFiles($this->work, $this->client(), self::LIMIT);
        $project = fn() => $files->projection(new BatchQueue($this->private, $policy), $db);
        $completion['id'] = 'other-completion';
        $wrong = $entry;
        $wrong['attempts'][$attempt]['completion'] = ['other-completion' => $completion];
        QueueDocument::save($journal, ['entries' => [$id => $wrong]] + $batch->state());
        $this->failure('comparison_hash', $project);
        $completion['id'] = 'completion';
        QueueDocument::save($journal, ['entries' => [$id => $entry]] + $batch->state());
        try {
            AutContentPackage::verify($fixture . '/completion.zip', ...[
                'staging', $request['certification'], $request['exam'], $support,
            ], rule: AutQualityRule::BATCH);
            self::fail('The mismatched review must still fail registration validation');
        } catch (AdminDenied $error) {
            self::assertStringContainsString('根拠資料', $error->getMessage());
            self::assertSame('reference_tuple_missing_or_repeated', $error->validationCondition);
        }
        $this->write($this->private . '/aut-queue.stop', 'stop');
        $commands = new QueueCommands(
            $this->private,
            $this->work,
            DriveSettings::load($this->private, 'staging'),
            new DriveRun($this->private, 'staging'),
            $this->client(...),
            static fn() => throw new RuntimeException('Comparison approval must not open a DB connection'),
        );
        $input = ['request_id' => $id, 'reason' => 'owner_checked'];
        $review = $commands->execute('queue-hold', $input + ['partial' => 'inspect']);
        self::assertNull($review['scope'][0]['missing']);
        self::assertEquals(['completion' => $completion], $review['scope'][0]['completion_originals']);
        self::assertEquals(['paired-evidence' => $evidence], $review['scope'][0]['originals']);
        self::assertCount(50, $review['scope'][0]['recovered']);
        self::assertSame([], $review['scope'][0]['unconfirmed']);
        $this->failure('comparison_missing', $project);
        $commands->execute('queue-hold', $input + ['partial' => $review['sha256']]);
        $projection = $project();
        self::assertSame(['HELD' => 50], $projection['counts']);
        self::assertSame(0, $projection['mapped_count']);
        self::assertSame($review['scope'], $projection['incomplete']);
        self::assertSame($evidence['sha256Checksum'], $projection['rows'][0]['original']['sha256']);
        $rows = array_column($projection['rows'], null, 'production_id');
        self::assertSame('HELD', $rows['P0001']['state']);
        self::assertSame('HELD', $rows['P0025']['state']);
        self::assertSame(2, $rows['P0025']['revision']);
        $saved = QueueDocument::read($journal, 8388608)['entries'][$id];
        self::assertSame(ImportPackage::digest($entry), ImportPackage::digest(array_diff_key($saved, ['partial' => true])));
        self::assertSame(0, (int)$db->execute('SELECT COUNT(*) FROM aut_registration_results')->fetchColumn(0));
        self::assertSame(0, (int)$db->execute('SELECT COUNT(*) FROM aut_preregistration_reviews')->fetchColumn(0));

        $completion['version'] = '4';
        $evidence['version'] = '4';
        self::assertSame($projection['rows'], $project()['rows']);
        $late = true;
        $this->failure('comparison_changed', $project);
        $late = false;
        $path = $this->work . '/in-batch-' . $completion['sha256Checksum'] . '.zip';
        unlink($path);
        $this->failure('comparison_missing', $project);
        $this->write($path, 'changed');
        $this->failure('evidence_hash', $project);
        $this->write($path, file_get_contents($fixture . '/completion.zip'));
        $evidence['sha256Checksum'] = str_repeat('c', 64);
        $this->failure('queue_artifact_changed', $project);
        unlink($this->private . '/aut-queue.stop');
        $this->override = null;
    }

    /** @param array<string,mixed> $request */
    private function checkPartial(
        string $fixture,
        array $request,
        Connection $db,
        BatchQueue $batch,
        QueueProfile $policy,
    ): void {
        $attempt = $this->batchAttempt($fixture);
        $other = $this->batchAttempt($fixture . '/alternate');
        $first = $this->batchFile($fixture . '/completion.zip', $attempt, 'completion');
        $second = $this->batchFile($fixture . '/alternate/evidence.zip', $other, 'second');
        $id = $request['request_id'];
        $entry = ['state' => 'HELD', 'db_resolution_required' => false, 'request' => $request,
            'attempts' => [$attempt => ['completion' => ['completion' => $first], 'error' => 'evidence_pending'],
                $other => ['evidence' => ['second' => $second], 'error' => 'completion_pending']]];
        QueueDocument::save($this->private . '/aut-batch-state.json', ['entries' => [$id => $entry]] + $batch->state());
        $this->override = static function (RequestInterface $http) use (&$first, $second, $request, $fixture): ?array {
            $id = basename($http->getUri()->getPath());
            if (in_array($id, ['pending', 'evidence'], true)) {
                return [200, ['id' => $id, 'trashed' => false, 'parents' => ['exchange'], 'mimeType' => DriveSettings::FOLDER]];
            }
            if ($id === 'completion' && str_contains($http->getUri()->getQuery(), 'alt=media')) {
                return [200, file_get_contents($fixture . '/completion.zip')];
            }
            if ($id !== 'files' && $id !== 'completion') {
                return null;
            }
            $pending = $id === 'completion' || str_contains($http->getUri()->getQuery(), 'pending');
            $file = $pending ? $first : $second;
            $name = $request['run_id'] . '-' . $file['attempt'] . ($pending ? '-completion.zip' : '-evidence.zip');

            $metadata = [
                'parents' => [$pending ? 'pending' : 'evidence'], 'name' => $name,
                'createdTime' => $file['submitted_at'], 'size' => (string)$file['size'], 'trashed' => false,
                'owners' => [['emailAddress' => 'worker@example.invalid']],
                'lastModifyingUser' => ['emailAddress' => 'worker@example.invalid'],
            ] + $file;

            return [200, $id === 'files' ? ['files' => [$metadata]] : $metadata];
        };
        $this->write($this->private . '/aut-queue.stop', 'stop');
        $commands = new QueueCommands(
            $this->private,
            $this->work,
            DriveSettings::load($this->private, 'staging'),
            new DriveRun($this->private, 'staging'),
            $this->client(...),
            static fn() => $db,
        );
        $files = new BatchFiles($this->work, $this->client(), self::LIMIT);
        $project = fn() => $files->projection(new BatchQueue($this->private, $policy), $db);
        $this->failure('comparison_missing', $project);
        $input = ['request_id' => $id, 'reason' => 'owner_checked'];
        $review = $commands->execute('queue-hold', $input + ['partial' => 'inspect']);
        self::assertSame(['P0001', 'P0002'], $review['scope'][0]['unconfirmed']);
        self::assertSame('completion', $review['scope'][1]['missing']);
        $this->failure('comparison_missing', $project);
        $this->failure('comparison_changed', static fn() => $commands->execute(
            'queue-hold',
            $input + ['partial' => str_repeat('b', 64)],
        ));
        $commands->execute('queue-hold', $input + ['partial' => $review['sha256']]);
        $projection = $project();
        self::assertSame(['HELD' => 98], $projection['counts']);
        self::assertSame($review['scope'], $projection['incomplete']);
        self::assertSame($first['sha256Checksum'], $projection['rows'][0]['original']['sha256']);
        $next = $fixture . '/after-partial';
        mkdir($next, 0700);
        $manifest = SupportArchive::create($db, $next, 'staging', self::LIMIT, $projection);
        self::assertSame(['HELD' => 98], $manifest['projection']['counts']);
        $reader = 'import sys,contract; data=contract.read_support(open(sys.argv[1],"rb").read(),"staging",batch=True);'
            . 'assert len(data[3]["rows"])==98 and len(data[3]["incomplete"][0]["unconfirmed"])==2';
        exec('cd ' . escapeshellarg(ROOT . '/tools/content/skills/shikakumo-preregistration')
            . ' && python3 -B -c ' . escapeshellarg($reader) . ' ' . escapeshellarg($next . '/support.zip')
            . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
        $first['version'] = '4';
        self::assertSame($projection['rows'], $project()['rows']);
        $first['version'] = '3';
        $this->failure('queue_artifact_changed', $project);
        $first['version'] = '4';
        $first['sha256Checksum'] = str_repeat('c', 64);
        $this->failure('queue_artifact_changed', $project);
        unlink($this->private . '/aut-queue.stop');
    }

    /** Read the actual attempt UUID from the Work fixture. */
    private function batchAttempt(string $fixture): string
    {
        $zip = new QueueEvidenceArchive($fixture . '/evidence.zip', self::LIMIT);
        $submission = QueueDocument::decode($zip->member('submission.json', 16384));
        $zip->close();

        return $submission['attempt_id'];
    }

    public function testFormalRegistrationNeedsVerifiedEvidenceAndOwnerPublication(): void
    {
        $this->fixture(seed: false);
        $this->fixtureCertification = AutQualityRule::CERTIFICATION;
        $replacements = ['FIXTURE-CERT' => AutQualityRule::CERTIFICATION, 'FIXTURE-EXAM' => AutQualityRule::EXAM];
        $this->documents['content.json'] = json_decode(
            strtr(self::encode($this->documents['content.json']), $replacements),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $this->seedMasters();
        $sandbox = $this->work . '/formal';
        self::assertTrue(mkdir($sandbox, 0700));
        $support = SupportArchive::create($this->db, $sandbox, 'staging', self::LIMIT);
        SupportReceipts::confirm($this->work, $support);
        $script = ROOT . '/tools/content/tests/aut007_acceptance.py';
        $command = 'python3 -B ' . escapeshellarg($script) . ' --mysql-fixture '
            . escapeshellarg($sandbox . '/support.zip') . ' ' . escapeshellarg($sandbox . '/fixture');
        self::assertTrue(mkdir($sandbox . '/fixture', 0700));
        exec($command . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
        $fixture = json_decode(file_get_contents($sandbox . '/fixture/receiver.json'), true, flags: JSON_THROW_ON_ERROR);
        $run = $sandbox . '/fixture/ledger/run-one';
        $path = $run . '/complete/completion.zip';
        $package = AutContentPackage::verify(
            $path,
            'staging',
            AutQualityRule::CERTIFICATION,
            AutQualityRule::EXAM,
            $support,
            rule: AutQualityRule::VERSION,
        );
        $proof = AutEvidenceVerification::verify(
            $package,
            $fixture['intake'],
            self::encode($fixture['index']),
            static function (string $reference, string $version) use ($fixture, $run): array {
                self::assertSame('1', $version);
                $bytes = file_get_contents("$run/objects/$reference");
                self::assertIsString($bytes);
                $origin = $fixture['fixture_origins'][$reference];
                self::assertIsString($origin);

                return ['bytes' => $bytes, 'origin' => $origin];
            },
        );
        $binding = $fixture['intake']['binding'];
        $file = [
            'id' => $binding['drive_file_id'], 'version' => $binding['drive_version'],
            'size' => $package->zipSize, 'sha256Checksum' => $package->zipSha256, 'mimeType' => 'application/zip',
        ];
        $db = $this->db;
        $process = fn(AutRegistrationRequest|AutEvidenceVerification|null $evidence): array => AutRegistration::process(
            $db,
            $this->work,
            $path,
            'staging',
            $file,
            static fn() => $evidence instanceof AutRegistrationRequest ? $evidence : new AutRegistrationRequest(
                'staging',
                $binding['request_id'],
                $binding['run_id'],
                AutQualityRule::CERTIFICATION,
                AutQualityRule::EXAM,
                $binding['requested'],
                AutQualityRule::VERSION,
                $file['id'],
                $file['version'],
                $file['sha256Checksum'],
                $binding['snapshot_id'],
                externalEvidenceVerified: true,
                evidenceVerification: $evidence,
            ),
            static function (): void {
            },
        );
        $rule = getenv('AUT_QUALITY_APPROVED_RULE');
        try {
            putenv('AUT_QUALITY_APPROVED_RULE');
            self::assertSame('external_evidence', $process(null)['error']);
            self::assertSame('rule_inactive', $process($proof)['error']);
            putenv('AUT_QUALITY_APPROVED_RULE=' . self::encode([
                'version' => AutQualityRule::VERSION, 'enabled' => true, 'approval_ref' => AutQualityRule::APPROVAL,
                'environment' => 'staging', 'certification' => AutQualityRule::CERTIFICATION,
                'exam' => AutQualityRule::EXAM, 'media' => 'NONE', 'masters' => 'EXISTING_ONLY',
                'starts_at' => $support['acquired_at'], 'required_checks' => Cnt122QualityRule::CHECKS,
            ]));
            $trusted = $this->verifyQueueFixture($sandbox, $run, $fixture, $support, $package, $file);
            $this->profile([
                'registration_enabled' => '1', 'queue_enabled' => '1', 'queue_file_id' => 'fixed-queue',
                'queue_sheet_id' => 'owner-sheet', 'queue_owner_email' => 'owner@example.invalid',
                'queue_worker_email' => 'worker@example.invalid', 'request_folder_id' => 'requests',
                'evidence_folder_id' => 'evidence', 'processed_folder_id' => 'processed',
            ]);
            $queueRun = 'run-' . str_repeat('a', 32);
            $current = ['version' => '10'] + $file;
            $remoteVersion = '11';
            $raw = file_get_contents($path);
            self::assertIsString($raw);
            $this->override = static function (RequestInterface $request) use ($file, $raw, $queueRun, &$remoteVersion): ?array {
                if ($request->getUri()->getPath() !== '/drive/v3/files/' . $file['id']) {
                    return null;
                }
                if (str_starts_with($request->getUri()->getQuery(), 'alt=media')) {
                    return [200, $raw];
                }

                return [200, ['parents' => ['pending'], 'name' => $queueRun . '-completion.zip', 'trashed' => false,
                    'owners' => [['emailAddress' => 'worker@example.invalid']],
                    'lastModifyingUser' => ['emailAddress' => 'worker@example.invalid'],
                    'size' => (string)$file['size'], 'version' => $remoteVersion] + $file];
            };
            $driveRun = new DriveRun($this->private, 'staging');
            $settings = DriveSettings::load($this->private, 'staging');
            $adopted = $file;
            $register = function () use ($driveRun, $settings, $file, $db, $trusted, $queueRun, &$current, &$adopted): array {
                return $driveRun->exclusive(fn(): array => RegistrationDrive::register(
                    $settings,
                    $driveRun,
                    $this->work,
                    $file['id'],
                    static fn(): Connection => $db,
                    $this->client(...),
                    static fn() => $trusted,
                    static function (): void {
                    },
                    expected: $adopted,
                    current: $current,
                    queueRun: $queueRun,
                ));
            };
            $adopted = ['version' => '8'] + $file;
            $remoteVersion = '9';
            $this->failure('changed', $register);
            $adopted = $file;
            $remoteVersion = '11';
            $response = $register();
            $audit = QueueDocument::read($this->work . '/registration-observation-' . $file['id'] . '-'
                . '11.json');
            self::assertSame($file, $audit['expected']);
            self::assertSame('11', $audit['observed']['version']);
            $remoteVersion = '12';
            $this->failure('changed', $register);
            $current = ['version' => '11'] + $file;
            $remoteVersion = '10';
            $this->failure('changed', $register);
            self::assertSame($audit, QueueDocument::read($this->work . '/registration-observation-'
                . $file['id'] . '-11.json'));
            $current = ['version' => '12'] + $file;
            $remoteVersion = '12';
            self::assertSame($response['registration'], $register()['registration']);
            $registered = $response['registration'];
            self::assertSame('REGISTERED', $registered['status'], self::encode($registered));
            self::assertSame($registered, $process($trusted));
            $results = json_decode($this->results, true, flags: JSON_THROW_ON_ERROR)['results'];
            self::assertSame($registered, end($results));
            $auth = new AdminAuth($db);
            $this->ownsApprovalAdmin = true;
            $temporary = $auth->provision('init', 'aut006-owner');
            $password = bin2hex(random_bytes(24));
            $auth->change($auth->login('aut006-owner', $temporary), $temporary, $password);
            $token = $auth->login('aut006-owner', $password);
            putenv('APP_ENV=staging');
            $page = (new AutPublication($db))->dashboard((int)$registered['result_id'], PHP_INT_MAX, 1, true);
            self::assertSame(
                ['published' => 0, 'pending' => 1, 'held' => 0],
                $page['counts'],
                self::encode(array_column($page['rows'], 'blocked')),
            );
            $row = $page['rows'][0];
            $version = $row['question_version_id'];
            $payload = [
                'result' => $registered['result_id'],
                'selected' => [$version . ':' . $row['basis']['revision']],
                'parents' => [$version => '1'],
            ];
            $approve = static fn(string $current) => $auth->importOperation(
                $token,
                'quality-aut-publish',
                static fn(int $admin) => (new Publication($db))->approveAut($payload, $admin),
                password: $current,
                targetType: 'publication_event',
                ownerOnly: true,
            );
            try {
                $approve('incorrect');
                self::fail('Incorrect password');
            } catch (AdminDenied) {
                self::assertSame('DRAFT', $db->execute(
                    'SELECT status FROM question_versions WHERE id=?',
                    [$version],
                )->fetchColumn(0));
            }
            self::assertNotEmpty($approve($password)['group']);
            self::assertSame(AutQualityRule::VERSION, $db->execute(
                "SELECT r.rule_version FROM question_versions v JOIN quality_reviews r ON r.id=v.approved_quality_review_id
                WHERE v.id=? AND v.status='PUBLISHED'",
                [$version],
            )->fetchColumn(0));
        } finally {
            putenv('APP_ENV=dev004-isolated');
            putenv($rule === false ? 'AUT_QUALITY_APPROVED_RULE' : 'AUT_QUALITY_APPROVED_RULE=' . $rule);
        }
    }

    public function testAsyncTickDoesNotAdmitPartialOrUngrantableSubmissions(): void
    {
        $this->fixture(seed: false);
        $this->profile([
            'queue_enabled' => '1', 'queue_file_id' => 'fixed-queue', 'queue_sheet_id' => 'owner-sheet',
            'queue_owner_email' => 'owner@example.invalid', 'queue_worker_email' => 'worker@example.invalid',
            'request_folder_id' => 'requests', 'evidence_folder_id' => 'evidence', 'processed_folder_id' => 'processed',
        ]);
        $now = new DateTimeImmutable();
        $time = $now->format('Y-m-d\TH:i:s.u\Z');
        $fixtureSource = 'fictional reviewed empty source';
        $originalHash = hash('sha256', $fixtureSource);
        $index = [
            'format' => 'aut-official-example-index-1', 'status' => 'VERIFIED',
            'certification' => AutQualityRule::CERTIFICATION, 'exam' => AutQualityRule::EXAM,
            'basis' => 'fixture', 'acquired_at' => $time, 'count' => 0,
            'sources' => [[
                'url' => 'https://fixture.invalid/examples', 'edition' => 'test', 'terms' => 'test',
                'acquired_at' => $time, 'original' => 'sha-' . $originalHash, 'sha256' => $originalHash,
                'size' => strlen($fixtureSource), 'count' => 0, 'examples' => [],
            ]],
        ];
        self::assertTrue(mkdir($this->private . '/aut-official', 0700));
        $this->write($this->private . '/aut-official/sha-' . $originalHash, $fixtureSource);
        QueueDocument::save($this->private . '/aut-official/index.json', $index);
        QueueDocument::save($this->private . '/aut-queue-profile.json', [
            'format' => 'aut-queue-profile-1', 'environment' => 'staging', 'generation' => 'fixture-generation',
            'worker' => 'fixture-worker', 'observer' => 'fixture-platform', 'method' => 'PLATFORM',
            'observer_email' => 'exporter@example.invalid', 'skill_commit' => str_repeat('a', 40),
            'official_index_sha256' => ImportPackage::digest($index), 'max_requested' => 5,
            'allocation' => [[
                'knowledge' => 'fixture', 'domains' => ['fixture'], 'difficulty' => 'BASIC',
                'choice_count' => 4, 'learning_goal' => 'fixture', 'syllabus_ids' => ['fixture'], 'weight' => 1,
            ]],
        ]);
        $settings = DriveSettings::load($this->private, 'staging');
        $profile = QueueProfile::load($this->private, $settings);
        $rows = [ProductionQueue::INPUTS,
            ['request-one', 0, AutQualityRule::CERTIFICATION, AutQualityRule::EXAM, 1, '', true]];
        $rule = getenv('AUT_QUALITY_APPROVED_RULE');
        putenv('AUT_QUALITY_APPROVED_RULE=' . self::encode([
            'version' => AutQualityRule::VERSION, 'enabled' => true, 'approval_ref' => AutQualityRule::APPROVAL,
            'environment' => 'staging', 'certification' => AutQualityRule::CERTIFICATION,
            'exam' => AutQualityRule::EXAM, 'media' => 'NONE', 'masters' => 'EXISTING_ONLY',
            'starts_at' => $now->modify('-1 minute')->format('Y-m-d\TH:i:s.u\Z'),
            'required_checks' => Cnt122QualityRule::CHECKS,
        ]));
        try {
            $queue = new ProductionQueue($this->private . '/aut-queue-state.json', $profile, initialize: true);
            $entry = $queue->claim($rows, 'server', $now);
            $scope = ['certification' => AutQualityRule::CERTIFICATION, 'exam' => AutQualityRule::EXAM,
                'knowledge' => 'fixture'];
            $entry = $queue->plan($entry, [
                'manifest' => ['snapshot_id' => str_repeat('b', 32), 'comparison_digest' => str_repeat('c', 64),
                    'environment' => 'staging', 'acquired_at' => $time],
                'drive_file_id' => 'support', 'drive_parent_id' => 'support-folder', 'drive_version' => '1',
                'mime_type' => DriveSettings::ZIP, 'zip_sha256' => str_repeat('d', 64), 'zip_size' => 10,
            ], [
                'exam_knowledge' => [$scope + ['active_inclusions' => 0]],
                'domain_knowledge' => [$scope + ['domain' => 'fixture']],
            ], $now);
            $this->exerciseAsyncTick($settings, $profile, $rows, $entry);
        } finally {
            putenv($rule === false ? 'AUT_QUALITY_APPROVED_RULE' : 'AUT_QUALITY_APPROVED_RULE=' . $rule);
        }
    }

    /**
     * @param list<list<mixed>> $rows
     * @param array<string,mixed> $entry
     */
    private function exerciseAsyncTick(DriveSettings $settings, QueueProfile $profile, array $rows, array $entry): void
    {
        $run = $entry['request']['run_id'];
        $media = ['fixed-queue' => '{}'];
        $version = 1;
        $files = [];
        $worker = 'worker@example.invalid';
        $put = static function (
            string $id,
            string $name,
            string $parent,
            string $mime,
            string $raw,
            string $principal,
        ) use (
            &$files,
            &$media,
): void {
            $media[$id] = $raw;
            $files[$id] = ['id' => $id, 'name' => $name, 'parents' => [$parent], 'mimeType' => $mime,
                'size' => (string)strlen($raw), 'sha256Checksum' => hash('sha256', $raw), 'version' => '7',
                'trashed' => false, 'owners' => [['emailAddress' => $principal]],
                'lastModifyingUser' => ['emailAddress' => $principal]];
        };
        $this->override = static function (RequestInterface $request) use (&$media, &$version, &$files, $rows): ?array {
            $uri = $request->getUri();
            $id = basename($uri->getPath());
            parse_str($uri->getQuery(), $query);
            if ($uri->getHost() === 'sheets.googleapis.com') {
                return [200, ['values' => $rows]];
            }
            if (isset($query['q']) && $id === 'files') {
                preg_match("/name (=|contains) '([^']+)'/", $query['q'], $match);
                preg_match("/^'([^']+)' in parents/", $query['q'], $parent);

                return [200, ['files' => array_values(array_filter($files, static fn(array $file): bool => $file['parents'] === [$parent[1]] && ($match[1] === '='
                        ? $file['name'] === $match[2] : str_starts_with($file['name'], $match[2]))))]];
            }
            if ($request->getMethod() === 'PATCH' && $id === 'fixed-queue') {
                $media[$id] = (string)$request->getBody();
                $version++;

                return [200, '{}'];
            }
            if (isset($media[$id]) && ($query['alt'] ?? null) === 'media') {
                return [200, $media[$id]];
            }
            if (isset($files[$id])) {
                return [200, $files[$id]];
            }
            $metadata = ['id' => $id, 'trashed' => false];

            return match ($id) {
                'fixed-queue' => [200, $metadata + [
                    'name' => 'queue.json', 'parents' => ['requests'], 'mimeType' => DriveSettings::JSON,
                    'size' => (string)strlen($media[$id]), 'sha256Checksum' => hash('sha256', $media[$id]),
                    'version' => (string)$version,
                ]],
                'requests', 'evidence', 'processed' => [200, $metadata + [
                    'parents' => ['exchange'], 'mimeType' => DriveSettings::FOLDER,
                ]],
                'owner-sheet' => [200, $metadata + [
                    'parents' => ['requests'], 'mimeType' => 'application/vnd.google-apps.spreadsheet',
                    'version' => '2', 'owners' => [['emailAddress' => 'owner@example.invalid']],
                    'capabilities' => ['canEdit' => false],
                ]],
                default => null,
            };
        };
        $driveRun = new DriveRun($this->private, 'staging');
        $commands = new QueueCommands(
            $this->private,
            $this->work,
            $settings,
            $driveRun,
            $this->client(...),
            fn(): Connection => $this->db,
        );
        $tick = fn(): array => $driveRun->exclusive(fn() => $commands->execute('queue-tick', []));
        self::assertArrayNotHasKey('grant', $tick());
        $projection = QueueDocument::decode($media['fixed-queue']);
        $execution = 'work-' . str_repeat('1', 32);
        $claim = [
            'format' => 'aut-drive-claim-1', 'environment' => 'staging', 'generation' => $profile->generation,
            'run_id' => $run, 'package_id' => $entry['request']['package_id'], 'execution' => $execution,
        ];
        $put(
            'claim-older',
            $run . '-claim-' . $execution . '.json',
            'evidence',
            DriveSettings::JSON,
            self::encode($claim + ['number' => 0, 'queue_sha256' => str_repeat('0', 64)]),
            $worker,
        );
        self::assertArrayNotHasKey('grant', $tick());
        $claimBytes = self::encode($claim + ['number' => $projection['number'],
            'queue_sha256' => hash('sha256', $media['fixed-queue'])]);
        $put(
            'claim-current',
            $run . '-claim-' . $execution . '.json',
            'evidence',
            DriveSettings::JSON,
            $claimBytes,
            $worker,
        );
        self::assertSame('claim-current', $tick()['grant']['file']['id']);
        $raw = 'fictional-media';
        $put('completion', $run . '-completion.zip', 'pending', DriveSettings::ZIP, $raw, $worker);
        self::assertSame('PRODUCING', $tick()['state']);
        $archivePath = $this->work . '/async-evidence.zip';
        $archive = new ZipArchive();
        self::assertTrue($archive->open($archivePath, ZipArchive::CREATE | ZipArchive::EXCL));
        self::assertTrue($archive->addFromString('result.json', self::encode([
            'counts' => ['requested' => 1, 'produced' => 1, 'passed' => 1, 'held' => 0, 'failed' => 0],
            'zip_sha256' => hash('sha256', $raw),
        ])));
        self::assertTrue($archive->addFromString('submission.json', self::encode([
            'format' => 'aut-drive-submission-1', 'environment' => 'staging', 'generation' => $profile->generation,
            'run_id' => $run, 'package_id' => $entry['request']['package_id'], 'execution' => $execution,
            'claim_sha256' => hash('sha256', $claimBytes), 'request_sha256' => ImportPackage::digest($entry['request']),
            'completion_id' => 'completion',
        ])));
        self::assertTrue($archive->close());
        $put('archive', $run . '-evidence.zip', 'evidence', DriveSettings::ZIP, file_get_contents($archivePath), $worker);
        $completion = $files['completion'];
        unset($files['completion']);
        self::assertSame('PRODUCING', $tick()['state']);
        $files['completion'] = $completion;
        self::assertSame('observation_pending', $tick()['error']);
        $put(
            'observation',
            $run . '-observation.json',
            'evidence',
            DriveSettings::JSON,
            '{"transport_only":true}',
            'exporter@example.invalid',
        );
        self::assertSame('REGISTRATION_WAIT', $tick()['state']);
        self::assertSame('completion', $tick()['completion']['id']);
        $this->failure('registration_disabled', fn() => $driveRun->exclusive(
            fn() => $commands->execute('queue-register', []),
        ));
    }

    /**
     * Exercise the receiver adapter on the real four-member archive and the existing DB fixture's original evidence.
     *
     * @param array<string,mixed> $fixture
     * @param array<string,mixed> $support
     * @param array<string,mixed> $file
     */
    private function verifyQueueFixture(
        string $sandbox,
        string $run,
        array $fixture,
        array $support,
        AutContentPackage $package,
        array $file,
    ): AutRegistrationRequest {
        $intake = $fixture['intake'];
        $request = QueueDocument::read($run . '/run.json')['request'];
        unset($request['support']['downloaded_at']);
        $official = reset($intake['populations']['official_examples']);
        $population = QueueDocument::read($run . '/objects/' . $official['reference']);
        $original = 'Fictional source inventory with no official examples';
        $digest = hash('sha256', $original);
        $home = $sandbox . '/aut-official';
        self::assertTrue(mkdir($home, 0700));
        $this->write($home . '/sha-' . $digest, $original);
        $index = [
            'format' => 'aut-official-example-index-1', 'status' => 'VERIFIED',
            'certification' => $population['certification'], 'exam' => $population['exam'],
            'basis' => $population['basis'], 'acquired_at' => $population['acquired_at'], 'count' => 0,
            'sources' => [[
                'url' => 'https://fictional.invalid/examples', 'edition' => 'fictional-revision-1',
                'terms' => 'fixture only', 'acquired_at' => $population['acquired_at'],
                'original' => 'sha-' . $digest, 'sha256' => $digest, 'size' => strlen($original),
                'count' => 0, 'examples' => [],
            ]],
        ];
        QueueDocument::save($home . '/index.json', $index);
        $intake['method'] = 'PLATFORM';
        $policy = [
            'observer_email' => 'native-export@example.invalid',
            'format' => 'aut-queue-profile-1', 'environment' => 'staging', 'generation' => 'fake-generation',
            'worker' => 'fixture-worker', 'observer' => $intake['observer'], 'method' => $intake['method'],
            'skill_commit' => $request['skill_commit'], 'official_index_sha256' => ImportPackage::digest($index),
            'max_requested' => 5,
            'allocation' => [[
                'knowledge' => 'fixture', 'domains' => ['fixture'], 'difficulty' => 'BASIC',
                'choice_count' => 4, 'learning_goal' => 'fixture', 'syllabus_ids' => ['fixture'], 'weight' => 1,
            ]],
        ];
        QueueDocument::save($sandbox . '/aut-queue-profile.json', $policy);
        $profile = QueueProfile::load($sandbox);
        $issuance = $intake['support']['issuance'];
        SupportReceipts::confirmIssuance($this->work, $support, [
            'id' => $issuance['drive_file_id'], 'version' => $issuance['drive_version'],
            'size' => $issuance['zip_size'], 'sha256Checksum' => $issuance['zip_sha256'],
            'mimeType' => $issuance['mime_type'],
        ], $issuance['drive_parent_id']);
        unset($intake['support']['issuance']);
        $execution = 'work-' . str_repeat('c', 32);
        $claim = str_repeat('a', 64);
        $origins = array_map(
            static fn(string $origin) => ['origin' => $origin, 'version' => '1'],
            $fixture['fixture_origins'],
        );
        $archivePath = $sandbox . '/evidence.zip';
        $archive = new ZipArchive();
        self::assertTrue($archive->open($archivePath, ZipArchive::CREATE | ZipArchive::EXCL));
        self::assertTrue($archive->addFromString('external-evidence.json', self::encode($fixture['index'])));
        foreach ($intake['items'] as $id => &$revisions) {
            foreach ($revisions as $revision => &$observationEntry) {
                $keys = ['events', 'inherited_context', 'author_context_id', 'reviewer_context_id',
                    'author_id', 'reviewer_id', 'launched_at', 'disclosure_sent_at'];
                $capture = self::encode(array_intersect_key($observationEntry, array_flip($keys)) + [
                    'format' => 'aut-execution-capture-1', 'method' => 'PLATFORM', 'run_id' => $request['run_id'],
                    'production_id' => $id, 'revision' => (int)$revision, 'capture_id' => 'fixture-native-export',
                    'event_sources' => [
                        'target_fixed' => 'PROCESS', 'distributed' => 'PLATFORM', 'answer_received' => 'PLATFORM',
                        'answer_fixed' => 'PROCESS', 'disclosed' => 'PLATFORM', 'reviewed' => 'PLATFORM',
                    ],
                ]);
                $hash = hash('sha256', $capture);
                $ref = 'sha-' . $hash;
                $observationEntry['execution_capture'] = ['reference' => $ref, 'version' => '1', 'sha256' => $hash];
                $origins[$ref] = ['origin' => 'platform', 'version' => '1'];
                self::assertTrue($archive->addFromString('objects/' . $ref, $capture));
            }
            unset($observationEntry);
        }
        unset($revisions);
        $document = [
            'format' => 'aut-receiver-observation-2', 'generation' => $profile->generation,
            'worker' => $profile->worker, 'request_sha256' => ImportPackage::digest($request),
            'execution' => $execution, 'claim_sha256' => $claim, 'intake' => $intake, 'objects' => $origins,
        ];
        $observation = self::encode($document);
        foreach (glob($run . '/objects/sha-*') as $path) {
            self::assertTrue($archive->addFile($path, 'objects/' . basename($path)));
        }
        self::assertTrue($archive->close());
        $provider = new QueueEvidence(
            $sandbox,
            $this->work,
            $profile,
            self::LIMIT,
            $intake['parent_id'],
            $issuance['drive_parent_id'],
            $issuance['drive_file_id'],
        );
        $entry = [
            'request' => $request, 'completion' => $file, 'evidence' => ['id' => 'fictional-evidence-id'],
            'session' => $execution, 'grant' => ['file' => ['sha256Checksum' => $claim]],
            'counts' => $package->manifest['counts'], 'approval_sha256' => $profile->digest,
        ];
        $identify = static fn(string $raw): array => [
            'id' => 'fixture-observation-id', 'version' => '2', 'size' => strlen($raw),
            'sha256Checksum' => hash('sha256', $raw),
        ];
        $verify = static fn(string $raw, array $pin): AutRegistrationRequest => $provider->verify(
            $entry + ['observation' => $pin],
            $archivePath,
            $run . '/complete/completion.zip',
            $raw,
        );
        // A Work-only archive or replacement of the independently read bytes is insufficient.
        $this->failure('evidence_observation', fn() => $verify($observation, []));
        $this->failure('evidence_observation', fn() => $verify($observation . ' ', $identify($observation)));
        $altered = $document;
        $first = array_key_first($altered['intake']['items']);
        $altered['intake']['items'][$first][1]['inherited_context'] = 'WORK';
        $changed = self::encode($altered);
        $this->failure('evidence_capture', fn() => $verify($changed, $identify($changed)));
        $verified = $verify($observation, $identify($observation));
        self::assertNotNull($verified->evidenceVerification);
        self::assertFileExists($this->work . '/verification-' . $request['run_id'] . '.json');
        $this->write($home . '/sha-' . $digest, str_repeat('x', strlen($original)));
        $this->failure('official_original', fn() => $verify($observation, $identify($observation)));

        return $verified;
    }

    public function testOwnerPublicationUsesOriginalsAndRollsBackTheWholeSet(): void
    {
        if (getenv('AUT006_BROWSER_FIXTURE') === 'successor') {
            $this->fixture(seed: false);
            $source = $this->db->execute("SELECT q.code FROM questions q JOIN question_versions v ON v.question_id=q.id
                JOIN aut_preregistration_reviews a ON a.question_version_id=v.id WHERE v.status='PUBLISHED'
                AND a.production_id='PRODUCTION-1'")->fetchColumn(0);
            self::assertIsString($source);
            $this->prepareSuccessor($source, 'SCORING');
            $this->pack();
            self::assertSame('REGISTERED', $this->registerPackage()['registration']['status']);
            $this->db = null;

            return;
        }
        $this->fixture();
        $original = $this->pack();
        $result = $this->registerPackage()['registration'];
        self::assertSame('REGISTERED', $result['status']);
        if (getenv('AUT006_BROWSER_FIXTURE') === '1') {
            // The runner uses this one fixture to feed the same isolated database to the HTTP process.
            $this->db = null;

            return;
        }
        $db = $this->db;
        $auth = new AdminAuth($db);
        $this->ownsApprovalAdmin = true;
        $temporary = $auth->provision('init', 'aut006-owner');
        $password = bin2hex(random_bytes(24));
        $auth->change($auth->login('aut006-owner', $temporary), $temporary, $password);
        $token = $auth->login('aut006-owner', $password);
        $aut = static fn() => new AutPublication($db, static fn(array $r): bool => self::SCOPE === [$r['environment'], $r['certification'], $r['exam']]
            && $r['rule_version'] === AutContentPackage::RULE_VERSION);
        $page = static fn() => $aut()->dashboard((int)$result['result_id'], PHP_INT_MAX, 1, true);
        $dashboard = $page();
        self::assertSame(['published' => 0, 'pending' => 2, 'held' => 0], $dashboard['counts'], json_encode(
            array_column($dashboard['rows'], 'blocked'),
            JSON_UNESCAPED_UNICODE,
        ));
        $rows = $dashboard['rows'];
        $ids = array_map('intval', array_column($rows, 'question_version_id'));
        $choices = array_map(static fn($row) => $row['question_version_id'] . ':' . $row['basis']['revision'], $rows);
        $input = ['result' => $result['result_id'], 'selected' => $choices, 'parents' => [$ids[0] => '1']];
        $approval = static fn(array $payload, bool $fixture = true) => $auth->importOperation(
            $token,
            'quality-aut-publish',
            static fn(int $admin) => (new Publication($db, $fixture ? $aut() : null))->approveAut($payload, $admin),
            password: $password,
            targetType: 'publication_event',
            ownerOnly: true,
        );
        $denial = static function (string $message, Closure $work): void {
            try {
                $work();
                self::fail('Publication unexpectedly succeeded.');
            } catch (AdminDenied $error) {
                self::assertSame(409, $error->getCode(), $error->getMessage());
                self::assertStringContainsString($message, $error->getMessage());
            }
        };
        $denial('資格・試験版', static fn() => $approval($input));
        self::assertSame(0, (int)$db->execute('SELECT COUNT(*) FROM publication_events')->fetchColumn(0));
        self::assertSame(0, (int)$db->execute("SELECT COUNT(*) FROM quality_reviews WHERE review_type='AUT_PREREGISTRATION'")
            ->fetchColumn(0));
        self::assertSame(1, (int)$db->execute("SELECT COUNT(*) FROM admin_audit_logs WHERE action='quality-aut-publish'
            AND result='DENIED'")->fetchColumn(0));
        $denial('環境', static fn() => $approval($input, false));

        // Settings alone cannot approve the candidate, even when the environment label agrees.
        $appEnv = getenv('APP_ENV');
        $oldRules = getenv('QUALITY_APPROVED_RULES');
        putenv('APP_ENV=staging');
        putenv('QUALITY_APPROVED_RULES=' . json_encode(['FIXTURE-CERT' => ['FIXTURE-EXAM' => [
            'version' => AutContentPackage::RULE_VERSION, 'required_checks' => Cnt122QualityRule::CHECKS,
        ]]], JSON_THROW_ON_ERROR));
        try {
            $denial('正式ルールが未承認', static fn() => $approval($input, false));
        } finally {
            putenv('APP_ENV=' . $appEnv);
            putenv($oldRules === false ? 'QUALITY_APPROVED_RULES' : 'QUALITY_APPROVED_RULES=' . $oldRules);
        }
        $first = ['result' => $input['result'], 'selected' => [$choices[0]], 'parents' => [$ids[0] => '1']];
        $changed = static function (
            string $field,
            Closure $mutate,
            string $message,
        ) use (
            $db,
            $result,
            $original,
            $denial,
            $approval,
            $first,
        ): void {
            $bytes = $original[$field . '.json'];
            $altered = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
            $mutate($altered);
            $update = static fn(string $value) => $db->execute(
                "UPDATE aut_registration_results SET $field=? WHERE id=?",
                [$value, $result['result_id']],
            );
            $update(self::encode($altered));
            try {
                $denial($message, static fn() => $approval($first));
            } finally {
                $update($bytes);
            }
        };
        $changed('reviews', static function (&$doc): void {
            $doc['reviews'][0]['score'] = 89;
        }, '品質スコア');
        $changed('reviews', static function (&$doc): void {
            $doc['reviews'][0]['checks'][0]['result'] = 'WARN';
        }, '未解消WARN');
        $changed('reviews', static function (&$doc): void {
            $doc['reviews'][0]['critical_findings']['NG-01']['result'] = 'FOUND';
        }, 'NG-01〜10');

        $proof = json_decode($original['evidence.json'], true, flags: JSON_THROW_ON_ERROR);
        $assessment = json_decode($original['reviews.json'], true, flags: JSON_THROW_ON_ERROR);
        $item = &$proof['items'][0];
        $review = &$assessment['reviews'][0];
        $current = &$item['history'][0];
        $wrong = array_values(array_diff(array_column($item['blind']['choices'], 'id'), $item['fixed_answer']['ids']))[0];
        $item['fixed_answer']['ids'] = $review['independent_answer_ids'] = [$wrong];
        $current['answer_sha256'] = $review['answer_sha256'] = PreregistrationReview::answerDigest($review, $item, $current);
        $current['review_sha256'] = ImportPackage::digest($review);
        $db->execute(
            'UPDATE aut_registration_results SET reviews=?,evidence=? WHERE id=?',
            [self::encode($assessment), self::encode($proof), $result['result_id']],
        );
        try {
            $denial('正解集合', static fn() => $approval($first));
        } finally {
            $db->execute(
                'UPDATE aut_registration_results SET reviews=?,evidence=? WHERE id=?',
                [$original['reviews.json'], $original['evidence.json'], $result['result_id']],
            );
        }

        $db->execute("UPDATE question_versions SET explanation=CONCAT(explanation,'!') WHERE id=?", [$ids[0]]);
        try {
            $denial('問題内容', static fn() => $approval($first));
        } finally {
            $db->execute('UPDATE question_versions SET explanation=LEFT(explanation,CHAR_LENGTH(explanation)-1)
                WHERE id=?', [$ids[0]]);
        }
        $inclusion = $rows[0]['exam_question_id'];
        $db->execute('UPDATE exam_questions SET sort_order=sort_order+1 WHERE id=?', [$inclusion]);
        try {
            $denial('分野', static fn() => $approval($first));
        } finally {
            $db->execute('UPDATE exam_questions SET sort_order=sort_order-1 WHERE id=?', [$inclusion]);
        }
        $source = $db->execute("SELECT id,url FROM sources WHERE code='FIXTURE-SOURCE'")->fetch('assoc');
        $db->execute('UPDATE sources SET url=? WHERE id=?', ['https://changed.invalid/reference', $source['id']]);
        try {
            $denial('根拠資料', static fn() => $approval($first));
        } finally {
            $db->execute('UPDATE sources SET url=? WHERE id=?', [$source['url'], $source['id']]);
        }
        $other = $db->execute('SELECT body FROM question_versions WHERE id=?', [$ids[1]])->fetchColumn(0);
        $db->execute(
            'UPDATE question_versions a JOIN question_versions b ON b.id=? SET a.body=b.body WHERE a.id=?',
            [$ids[0], $ids[1]],
        );
        try {
            $denial('本文一致候補', static fn() => $approval($first));
        } finally {
            $db->execute('UPDATE question_versions SET body=? WHERE id=?', [$other, $ids[1]]);
        }
        $db->execute("INSERT INTO quality_reviews
            (question_version_id,review_type,rule_version,content_hash,reviewed_at,result,created)
            SELECT id,'INDEPENDENT_AI','FIXTURE',content_hash,UTC_TIMESTAMP(6),'FAIL',UTC_TIMESTAMP(6)
            FROM question_versions WHERE id=?", [$ids[0]]);
        try {
            $denial('後続のレビュー', static fn() => $approval($first));
        } finally {
            $db->execute("DELETE FROM quality_reviews WHERE question_version_id=? AND rule_version='FIXTURE'", [$ids[0]]);
        }
        $published = $approval($first);
        $group = $published['group'];
        self::assertSame(['published' => 1, 'pending' => 1, 'held' => 0], $page()['counts']);
        self::assertSame(['adopt-preregistration', 'verify', 'approve', 'publish'], array_column(
            $db->execute("SELECT action FROM publication_events WHERE target_type='question_versions'
                AND target_id=? AND approval_group_uuid=? ORDER BY id", [$ids[0], $group])->fetchAll('assoc'),
            'action',
        ));
        self::assertSame([$ids[0]], array_keys((new ExplanationService($db))->ready($ids)));
        $record = $db->execute(
            'SELECT q.* FROM question_versions v JOIN quality_reviews q ON q.id=v.approved_quality_review_id WHERE v.id=?',
            [$ids[0]],
        )->fetch('assoc');
        self::assertSame('AUT_PREREGISTRATION', $record['review_type']);
        self::assertNull($record['import_batch_id']);
        self::assertSame(
            AutContentPackage::instant($rows[0]['review']['reviewed_at'])->format('Y-m-d H:i:s.u'),
            $record['reviewed_at'],
        );
        self::assertSame($original['reviews.json'], $db->execute(
            'SELECT reviews FROM aut_registration_results WHERE id=?',
            [$result['result_id']],
        )->fetchColumn(0));
        $denial('PUBLISHED', static fn() => $approval($first));
        $denial('画面表示後', static fn() => $approval(array_replace($input, ['selected' => [$choices[1]]])));
        self::assertCount(1, (new Publication($db))->autResult($group)['members']);
        self::assertSame([], (new Publication($db))->dashboard(PHP_INT_MAX, PHP_INT_MAX, $group)['members']);
        self::assertSame([], (new Publication($db))->dashboard(PHP_INT_MAX, PHP_INT_MAX, null)['reviews']);
    }

    public function testPublishingAFullPageLeavesTheNextPageInDraft(): void
    {
        $mode = getenv('AUT006_BROWSER_FIXTURE');
        $batch = $mode === 'batch47';
        $additional = $mode === 'batch-additional';
        $browser = $batch || $additional;
        $this->fixture(seed: !$browser);
        if ($browser) {
            $this->documents = json_decode(strtr(self::encode($this->documents), [
                'FIXTURE-CERT' => 'FIXTURE-BATCH-CERT', 'FIXTURE-EXAM' => 'FIXTURE-BATCH-EXAM',
                'FIXTURE-SOURCE' => 'FIXTURE-BATCH-SOURCE',
                '架空の資格' => '架空の資格（50問制作）', '架空の試験版' => '2026年度版',
            ]), true, flags: JSON_THROW_ON_ERROR);
            $this->documents['manifest.json']['package_id'] = $batch
                ? 'ab22f55a-60ae-4bf3-8d3d-52fb9d311775' : 'ab22f55a-60ae-4bf3-8d3d-52fb9d311776';
            $this->documents['manifest.json']['request_id'] = $batch ? 'BATCH-47-REQUEST' : 'BATCH-ADDITIONAL-REQUEST';
            if ($batch) {
                $this->seedMasters();
                $this->captureSupport();
            }
        }
        $total = $batch ? 47 : ($additional ? 1 : 101);
        $manifest = &$this->documents['manifest.json'];
        $content = &$this->documents['content.json'];
        $reviews = &$this->documents['reviews.json']['reviews'];
        $items = &$this->documents['evidence.json']['items'];
        $manifest['counts'] = ['requested' => $batch ? 50 : $total, 'produced' => $batch ? 50 : $total,
            'passed' => $total, 'held' => $batch ? 2 : 0, 'failed' => $batch ? 1 : 0];
        $content['manifest']['expected_counts']['questions'] = $content['manifest']['expected_counts']['exam_questions'] = $total;
        for ($i = $browser ? 1 : 3; $i <= $total; $i++) {
            $local = "sample-page-$i";
            $production = "PRODUCTION-$i";
            $body = $additional ? '次回制作分の架空の問題。' : $content['questions'][0]['body'] . "\n\n隔離試験番号 $i";
            $index = $i - 1;
            $content['questions'][$index] = ['local_id' => $local, 'body' => $body] + $content['questions'][0];
            $content['exam_questions'][$index] = ['question' => $local, 'sort_order' => $i] + $content['exam_questions'][0];
            $review = $reviews[0];
            $review['target']['production_id'] = $production;
            $reviews[$index] = $review;
            $item = $items[0];
            $item['blind']['body'] = $body;
            $item['blind']['question_id'] = $item['neutral_mapping']['question_id'] = "neutral-page-$i";
            $item['neutral_mapping']['production_id'] = $production;
            $item['history'][0]['blind_sha256'] = ImportPackage::digest($item['blind']);
            $items[$index] = $item;
        }
        if ($additional) {
            $content['questions'] = array_slice($content['questions'], 0, 1);
            $content['exam_questions'] = array_slice($content['exam_questions'], 0, 1);
            $reviews = array_slice($reviews, 0, 1);
            $items = array_slice($items, 0, 1);
        }
        $this->pack();
        $result = $this->registerPackage($browser ? fn(array $record) => $this->request($record, [
            'certification' => 'FIXTURE-BATCH-CERT', 'exam' => 'FIXTURE-BATCH-EXAM',
        ]) : null)['registration'];
        self::assertSame('REGISTERED', $result['status'], $result['error'] ?? '');
        if ($browser) {
            $this->db = null;

            return;
        }
        $db = $this->db;
        $auth = new AdminAuth($db);
        $this->ownsApprovalAdmin = true;
        $temporary = $auth->provision('init', 'aut006-owner');
        $password = bin2hex(random_bytes(24));
        $auth->change($auth->login('aut006-owner', $temporary), $temporary, $password);
        $token = $auth->login('aut006-owner', $password);
        $aut = new AutPublication($db, static fn(array $r): bool => self::SCOPE === [$r['environment'], $r['certification'], $r['exam']]);
        $id = (int)$result['result_id'];
        $page1 = $aut->dashboard($id, PHP_INT_MAX, 1, true);
        $page2 = $aut->dashboard($id, PHP_INT_MAX, 2, true);
        self::assertSame(['published' => 0, 'pending' => 101, 'held' => 0], $page1['counts']);
        self::assertCount(100, $page1['rows']);
        self::assertCount(1, $page2['rows']);
        $ids = array_column($page1['rows'], 'question_version_id');
        $payload = ['result' => $id, 'parents' => array_fill_keys($ids, '1'), 'selected' => array_map(
            static fn($row) => $row['question_version_id'] . ':' . $row['basis']['revision'],
            $page1['rows'],
        )];
        $publication = new Publication($db, $aut);
        $group = $auth->importOperation(
            $token,
            'quality-aut-publish',
            static fn(int $admin) => $publication->approveAut($payload, $admin),
            password: $password,
            targetType: 'publication_event',
            ownerOnly: true,
        )['group'];
        self::assertCount(100, $publication->autResult($group)['members']);
        $unselected = $page2['rows'][0]['question_version_id'];
        self::assertSame('DRAFT', $db->execute('SELECT status FROM question_versions WHERE id=?', [$unselected])
            ->fetchColumn(0));
        self::assertSame('DRAFT', $db->execute('SELECT status FROM exam_questions WHERE question_version_id=?', [$unselected])
            ->fetchColumn(0));
    }

    public function testDraftsEvidenceIdempotencyAndDriveDeliveryFailure(): void
    {
        $this->fixture();
        $first = $this->pack();
        $db = $this->db;
        $old = $db->execute("SELECT id,HEX(content_hash) FROM question_versions WHERE status='PUBLISHED' ORDER BY id")
            ->fetchAll('num');
        $this->commit = false;
        $this->disconnect = true;
        self::assertTrue($this->failure('transport', fn() => $this->registerPackage())->updateUnconfirmed);
        $result = $this->audits[0];
        self::assertSame('REGISTERED', $result['status']);
        self::assertSame(2, $result['counts']['registered']);
        $saved = $db->execute('SELECT actor,reviews,evidence,duration_ms FROM aut_registration_results')->fetch('assoc');
        self::assertSame('content-drive', $saved['actor']);
        self::assertSame($first['reviews.json'], $saved['reviews']);
        self::assertSame($first['evidence.json'], $saved['evidence']);
        self::assertGreaterThanOrEqual(0, $saved['duration_ms']);

        $actual = $db->execute(
            'SELECT v.id, v.status, i.status AS inclusion, h.production_id, HEX(h.registered_version_hash) AS digest,
             HEX(v.content_hash) AS saved, HEX(h.registered_scope_hash) AS scope_hash, v.approved_quality_review_id
             FROM aut_preregistration_reviews h JOIN question_versions v ON v.id=h.question_version_id
             JOIN exam_questions i ON i.id=h.exam_question_id ORDER BY h.production_id',
        )->fetchAll('assoc');
        self::assertCount(2, $actual);
        foreach ($actual as $row) {
            self::assertSame('DRAFT', $row['status']);
            self::assertSame('DRAFT', $row['inclusion']);
            self::assertSame($row['saved'], $row['digest']);
            self::assertMatchesRegularExpression('/\A[A-F0-9]{64}\z/', $row['scope_hash']);
            self::assertNull($row['approved_quality_review_id']);
        }
        self::assertSame($old, $db->execute(
            "SELECT id,HEX(content_hash) FROM question_versions WHERE status='PUBLISHED' ORDER BY id",
        )->fetchAll('num'));

        $this->commit = true;
        $this->disconnect = false;
        $recovered = $this->registerPackage();
        self::assertSame($result, $recovered['registration']);
        self::assertSame('updated', $recovered['delivery']);
        self::assertSame('current', $this->resend()['result']);
        $remote = json_decode($this->results, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('aut-registration-results-1', $remote['format']);
        self::assertSame([$result], $remote['results']);
        self::assertSame($result, $this->registerPackage(static fn() => self::fail('No queue lookup on replay'))['registration']);
        self::assertSame(2, $this->patches);

        $this->pack(comment: 'Different compressed bytes');
        $this->commit = false;
        $this->disconnect = true;
        self::assertTrue($this->failure('transport', fn() => $this->registerPackage())->updateUnconfirmed);
        self::assertSame([$result], json_decode($this->results, true, flags: JSON_THROW_ON_ERROR)['results']);
        $this->commit = true;
        $this->disconnect = false;
        self::assertSame('updated', $this->resend()['result']);
        self::assertSame('package_collision', $this->registerPackage()['registration']['error']);
        $this->documents['manifest.json']['package_id'] = 'dc02920b-715f-4000-b50a-9e105ec88825';
        $this->pack();
        self::assertSame('request_registered', $this->registerPackage()['registration']['error']);
        $remote = json_decode($this->results, true, flags: JSON_THROW_ON_ERROR)['results'];
        self::assertSame($result, $remote[0]);
        self::assertSame(['REGISTERED', 'REJECTED', 'REJECTED'], array_column($remote, 'status'));
        self::assertSame(2, $this->reviewCount());

        // A restored DB older than its Drive mirror may not replace the unseen result.
        $remote[2]['request_id'] = 'NEWER-EXTERNAL-RESULT';
        $this->results = self::encode(['format' => 'aut-registration-results-1', 'environment' => 'staging', 'results' => $remote]);
        $this->failure('results_conflict', fn() => $this->resend());
    }

    public function testRestoredDatabaseRejectsBothOriginalAndNewPackageBeforeWrites(): void
    {
        $this->fixture();
        $db = $this->db;
        $this->pack();
        $before = $this->registrationCounts($db);
        self::assertSame('REGISTERED', $this->registerPackage()['registration']['status']);
        $remote = $this->results;
        $patches = $this->patches;

        // Restore the fixture's registered rows to their pre-registration state and keep Drive at its later state.
        $db->transactional($this->removeFixtureRegistrations(...));
        self::assertSame($before, $this->registrationCounts($db));
        $this->failure('results_conflict', fn() => $this->registerPackage());
        self::assertSame($before, $this->registrationCounts($db));

        $this->documents['manifest.json']['package_id'] = 'f2bce5e4-ed38-4660-b8e7-3434c75c0934';
        $this->documents['manifest.json']['request_id'] = 'NEW-REQUEST-AFTER-RESTORE';
        $this->pack();
        $this->failure('results_conflict', fn() => $this->registerPackage());
        self::assertSame($before, $this->registrationCounts($db));
        self::assertSame($remote, $this->results);
        self::assertSame($patches, $this->patches);
        self::assertCount(1, $this->audits);
    }

    public function testPreflightRejectsConflictingResultsAndInvalidEnvelopes(): void
    {
        $this->fixture();
        $this->pack();
        $original = $this->registerPackage()['registration'];
        $ledger = json_decode($this->results, true, flags: JSON_THROW_ON_ERROR);
        $before = $this->registrationCounts($this->db);
        $this->documents['manifest.json']['package_id'] = '2142240b-9cb3-4d3c-8d94-51d655d246c6';
        $this->documents['manifest.json']['request_id'] = 'NEW-REQUEST-WITH-CONFLICT';
        $this->pack();

        $changed = ['request_id' => 'ANOTHER-REQUEST'] + $original;
        $wrongListType = ['registered' => (object)$original['registered']] + $original;
        foreach (
            [
            self::encode(['results' => [$changed]] + $ledger),
            self::encode(['results' => [$wrongListType]] + $ledger),
            self::encode(['results' => [$original, $original]] + $ledger),
            self::encode(['results' => (object)[]] + $ledger),
            self::encode(['environment' => 'production'] + $ledger),
            self::encode(['format' => 'unknown-format'] + $ledger),
            '{"format":',
            ] as $remote
        ) {
            $this->results = $remote;
            $this->failure('results_conflict', fn() => $this->registerPackage());
            self::assertSame($before, $this->registrationCounts($this->db));
            self::assertSame($remote, $this->results);
        }
        self::assertSame(1, $this->patches);
        self::assertCount(1, $this->audits);
    }

    public function testDeliveryRechecksDriveAfterCommit(): void
    {
        $this->fixture();
        $this->pack();
        $changed = '{"format":"another-ledger"}';
        $this->failure('results_conflict', fn() => $this->registerPackage(afterRecord: function () use ($changed): void {
            $this->results = $changed;
        }));
        self::assertSame(2, $this->reviewCount());
        self::assertSame('REGISTERED', $this->audits[0]['status']);
        self::assertSame($changed, $this->results);
        self::assertSame(0, $this->patches);
    }

    public function testUntrustedScopeAndUnapprovedRuleAreRejectedBeforeContentWrites(): void
    {
        $this->fixture();
        foreach (
            [
            'environment' => ['production', 'request_mismatch'],
            'requestId' => ['OTHER-REQUEST', 'request_mismatch'],
            'runId' => ['OTHER-RUN', 'request_mismatch'],
            'certification' => ['OTHER-CERT', 'package_invalid'],
            'exam' => ['OTHER-EXAM', 'package_invalid'],
            'requested' => [3, 'request_mismatch'],
            'driveFileId' => ['package2', 'request_mismatch'],
            'driveVersion' => ['99', 'request_mismatch'],
            'zipSha256' => [str_repeat('0', 64), 'request_mismatch'],
            'rule' => ['UNAPPROVED', 'rule_unapproved'],
            'externalEvidenceVerified' => [false, 'external_evidence'],
            'snapshotId' => [str_repeat('0', 32), 'support_receipt'],
            ] as $field => [$value, $error]
        ) {
            $this->pack(comment: $field);
            $result = $this->registerPackage(fn($record) => $this->request($record, [$field => $value]))['registration'];
            self::assertSame($error, $result['error'], $field);
            self::assertSame(0, $result['counts']['registered']);
        }
        self::assertSame(0, $this->reviewCount());
        self::assertSame(0, $this->questionCount());
    }

    public function testMissingMastersAreHeld(): void
    {
        $this->fixture(seed: false);
        $this->pack();
        self::assertSame('draft_conflict', $this->registerPackage()['registration']['error']);
        self::assertSame(0, $this->questionCount());
        self::assertSame(0, $this->reviewCount());
    }

    #[TestWith(['certification'])]
    #[TestWith(['publication'])]
    #[TestWith(['version'])]
    public function testUnrelatedDatabaseChangesAllowLegacyRegistration(string $change): void
    {
        $this->fixture();
        $this->pack();
        $db = $this->db;
        $cert = $db->execute("SELECT id,name,description FROM certifications WHERE code='sample-ai'")->fetch('assoc');
        $question = $db->execute("SELECT q.id,q.status FROM questions q WHERE q.code='sample-1'
            AND q.certification_id=?", [$cert['id']])->fetch('assoc');
        $versionId = null;
        try {
            if ($change === 'certification') {
                $db->update('certifications', ['name' => '別資格の新名称', 'description' => '説明の更新'], ['id' => $cert['id']]);
            } elseif ($change === 'publication') {
                $db->update('questions', ['status' => 'SUSPENDED'], ['id' => $question['id']]);
            } else {
                $db->execute("INSERT INTO question_versions (question_id,version_no,knowledge_item_id,question_type,
                    body,explanation,difficulty,shuffle_enabled,content_hash,status,created,modified)
                    SELECT question_id,2,knowledge_item_id,question_type,'unrelated version',explanation,difficulty,
                    shuffle_enabled,UNHEX(SHA2('unrelated version',256)),'DRAFT',UTC_TIMESTAMP(),UTC_TIMESTAMP()
                    FROM question_versions WHERE question_id=? AND version_no=1", [$question['id']]);
                $versionId = $db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
            }
            $result = $this->registerPackage()['registration'];
            self::assertSame('REGISTERED', $result['status'], self::encode($result));
            self::assertSame(2, $result['counts']['registered']);
            self::assertSame(2, $this->reviewCount());
        } finally {
            $db->update('certifications', ['name' => $cert['name'], 'description' => $cert['description']], ['id' => $cert['id']]);
            $db->update('questions', ['status' => $question['status']], ['id' => $question['id']]);
            if ($versionId !== null) {
                $db->delete('question_versions', ['id' => $versionId]);
            }
        }
    }

    public function testMasterChangesAndMissingPersistedScopeLeaveNoDrafts(): void
    {
        $this->fixture();
        $certification = &$this->documents['content.json']['certifications'][0];
        $original = $certification['name'];
        $certification['name'] = '自動登録では更新不可';
        $certification['update'] = true;
        $this->pack();
        self::assertSame('draft_conflict', $this->registerPackage()['registration']['error']);
        self::assertSame($original, $this->db->execute(
            "SELECT name FROM certifications WHERE code='FIXTURE-CERT'",
        )->fetchColumn(0));

        $certification['name'] = $original;
        unset($certification['update']);
        $this->documents['manifest.json']['package_id'] = '4b0920e0-f9de-4bbc-8d93-17a740625fd3';
        $domain = &$this->documents['content.json']['exam_domains'][0];
        unset($domain['knowledge']);
        $this->db->execute("DELETE l FROM exam_domain_knowledge_items l
            JOIN exam_domains d ON d.id=l.exam_domain_id WHERE d.code='FIXTURE-DOMAIN'");
        $this->captureSupport();
        $this->pack();
        self::assertSame('draft_scope', $this->registerPackage()['registration']['error']);
        self::assertSame(0, $this->questionCount());
        self::assertSame(0, $this->reviewCount());
    }

    public function testOnlyTheNextVersionCanBeRegisteredAndPreviouslyPublishedVersionIsPreserved(): void
    {
        $this->fixture();
        $this->pack();
        $first = $this->registerPackage()['registration'];
        $code = $first['registered'][0]['question_code'];
        $db = $this->db;
        $db->execute("UPDATE questions SET status='PUBLISHED' WHERE code=?", [$code]);
        $db->execute("UPDATE question_versions v JOIN questions q ON q.id=v.question_id SET v.status='PUBLISHED'
            WHERE q.code=?", [$code]);
        $db->execute("UPDATE exam_questions i JOIN questions q ON q.id=i.question_id SET i.status='ACTIVE'
            WHERE q.code=?", [$code]);
        $published = $db->execute('SELECT v.* FROM question_versions v JOIN questions q ON q.id=v.question_id
            WHERE q.code=?', [$code])->fetch('assoc');
        $this->captureSupport();

        $this->prepareSuccessor($code, 'MINOR', 3);
        $manifest = &$this->documents['manifest.json'];
        $content = &$this->documents['content.json'];
        $question = &$content['questions'][0];
        $this->pack();
        self::assertSame('draft_conflict', $this->registerPackage()['registration']['error']);

        $manifest['package_id'] = '903dd10d-0d14-4ba6-8c46-a3811fed5c42';
        $question['version_no'] = $content['exam_questions'][0]['version_no'] = 2;
        $this->pack();
        $next = $this->registerPackage()['registration'];
        self::assertSame('REGISTERED', $next['status']);
        self::assertEquals([['version_no' => 2, 'question_code' => $code]], $next['registered']);
        self::assertSame($published, $db->execute('SELECT * FROM question_versions WHERE id=?', [$published['id']])
            ->fetch('assoc'));
        self::assertSame('ACTIVE', $db->execute(
            'SELECT status FROM exam_questions WHERE question_version_id=?',
            [$published['id']],
        )->fetchColumn(0));
        self::assertSame($published['id'], $db->execute('SELECT v.predecessor_version_id FROM question_versions v
            JOIN questions q ON q.id=v.question_id WHERE q.code=? AND v.version_no=2 AND v.status=\'DRAFT\'', [$code])
            ->fetchColumn(0));

        $this->captureSupport();
        $manifest['package_id'] = '84899c3b-abe0-4c7f-ba86-2fa44c40e2c8';
        $manifest['request_id'] = 'DIFFERENT-REQUEST';
        $this->pack();
        self::assertSame('draft_conflict', $this->registerPackage()['registration']['error']);
        self::assertSame(3, $this->reviewCount());
    }

    public function testFailureOnSecondEvidenceInsertRollsBackFirstDraftAndReceipt(): void
    {
        $this->fixture();
        $this->pack();
        $db = $this->db;
        $db->execute("ALTER TABLE aut_preregistration_reviews
            ADD CONSTRAINT ck_fixture_second CHECK (production_id <> 'PRODUCTION-2')");
        try {
            $this->failure('database_retry', fn() => $this->registerPackage());
            self::assertSame(0, $this->reviewCount());
            self::assertSame(0, $this->questionCount());
            self::assertSame(0, (int)$db->execute('SELECT COUNT(*) FROM aut_registration_results')->fetchColumn(0));
            self::assertSame(0, $this->patches);
        } finally {
            $db->execute('ALTER TABLE aut_preregistration_reviews DROP CHECK ck_fixture_second');
        }
        self::assertSame('REGISTERED', $this->registerPackage()['registration']['status']);
    }

    public function testLostCommitResponseIsReconciledAndContentWritersCannotInterleave(): void
    {
        $driver = new class ($this->config()) extends Mysql {
            public bool $loseCommit = false;
            public ?Closure $beforePlanning = null;

            public function execute(string $sql, array $params = [], array $types = []): StatementInterface
            {
                $statement = parent::execute($sql, $params, $types);
                if ($this->beforePlanning !== null && str_contains($sql, 'FROM question_version_media FORCE INDEX')) {
                    $check = $this->beforePlanning;
                    $this->beforePlanning = null;
                    $check();
                }

                return $statement;
            }

            public function commitTransaction(): bool
            {
                $result = parent::commitTransaction();
                if ($this->loseCommit) {
                    $this->loseCommit = false;
                    $this->disconnect();
                    throw new RuntimeException('Fixture disconnected after commit.');
                }

                return $result;
            }
        };
        $this->fixture(driver: $driver);
        $this->pack();
        $other = new Connection($this->config());
        $other->execute('SET SESSION innodb_lock_wait_timeout=1');
        $this->db->execute('SET SESSION innodb_lock_wait_timeout=1');
        $other->begin();
        $other->execute('SELECT id FROM aut_registration_results FORCE INDEX(PRIMARY) FOR UPDATE')->closeCursor();
        try {
            $this->failure('database_retry', fn() => $this->registerPackage());
        } finally {
            $other->rollback(true);
        }

        $blocked = [];
        $driver->beforePlanning = static function () use ($other, &$blocked): void {
            foreach (
                [
                "UPDATE exam_versions SET name='Concurrent admin update' WHERE code='FIXTURE-EXAM'",
                "INSERT INTO knowledge_items(code,name,status,created,modified)
                 VALUES ('CONCURRENT-MASTER','Race','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
                ] as $sql
            ) {
                try {
                    $other->execute($sql);
                    self::fail('Concurrent content write was allowed after the registration locks.');
                } catch (QueryException $failure) {
                    self::assertStringContainsString('Lock wait timeout exceeded', $failure->getMessage());
                    $blocked[] = $sql;
                }
            }
        };
        $driver->loseCommit = true;
        $saved = $this->registerPackage()['registration'];
        self::assertCount(2, $blocked);
        self::assertSame('REGISTERED', $saved['status']);
        self::assertSame($saved, $this->registerPackage()['registration']);
        self::assertSame(2, $this->reviewCount());
    }

    public function testTerminatedWorkerLeavesNoPartialRegistrationAndCanBeResent(): void
    {
        $this->fixture();
        $this->pack();
        $file = $this->upload + ['id' => 'package1', 'mimeType' => DriveSettings::ZIP];
        $file['size'] = (int)$file['size'];
        $request = $this->request($file);
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            require 'config/bootstrap.php';
            $config = Cake\Datasource\ConnectionManager::get('default')->config();
            $driver = new class ($config) extends Cake\Database\Driver\Mysql {
                public function execute(string $sql, array $params = [], array $types = []): Cake\Database\StatementInterface
                {
                    $result = parent::execute($sql, $params, $types);
                    if (str_contains($sql, 'INSERT INTO aut_preregistration_reviews')) {
                        fwrite(STDOUT, "draft and receipt written\n");
                        sleep(30);
                    }
                    return $result;
                }
            };
            $db = new Cake\Database\Connection(['driver' => $driver] + $config);
            $record = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
            $request = new App\Service\Content\AutRegistrationRequest(
                ...json_decode($argv[3], true, flags: JSON_THROW_ON_ERROR)
            );
            App\Service\Content\AutRegistration::process(
                $db, $argv[1], $argv[1] . '/completion.zip', 'staging', $record,
                static fn() => $request, static fn() => null
            );
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-r', $script, $this->work, self::encode($file), self::encode((array)$request)],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            ROOT,
        );
        self::assertIsResource($process);
        try {
            stream_set_timeout($pipes[1], 6);
            self::assertSame("draft and receipt written\n", fgets($pipes[1]));
            self::assertSame(0, $this->questionCount());
            self::assertSame(0, $this->reviewCount());
        } finally {
            proc_terminate($process, 9);
            fclose($pipes[1]);
            proc_close($process);
        }
        self::assertSame('REGISTERED', $this->registerPackage()['registration']['status']);
        self::assertSame(2, $this->reviewCount());
    }

    public function testCLIAdmissionStaysClosedAndMaintenanceStopsBeforeAnyHTTP(): void
    {
        $run = new DriveRun($this->private, 'staging');
        $register = fn() => $run->exclusive(fn() => RegistrationDrive::register(
            DriveSettings::load($this->private, 'staging'),
            $run,
            $this->work,
            'package1',
            static fn() => self::fail('No database may be contacted'),
            static fn() => self::fail('No Drive may be contacted'),
            null,
            static fn() => self::fail('No result may be recorded'),
        ));
        $this->failure('registration_disabled', $register);
        $this->profile(['registration_enabled' => '1']);
        $this->failure('registration_disabled', $register);
        $this->write($this->private . '/write-window', '');
        $this->failure('maintenance', $register);
        self::assertSame([], $this->history);
    }

    /** @return array<string,mixed> */
    private function config(): array
    {
        $socket = getenv('DEV004_MYSQL_SOCKET');
        self::assertSame('dev004-isolated', getenv('APP_ENV'));
        self::assertMatchesRegularExpression('~\A/tmp/dev008-ci\.[A-Za-z0-9]+/socket/mysql\.sock\z~', $socket ?: '');

        return [
            'driver' => Mysql::class, 'database' => 'dev004_sandbox', 'username' => 'dev004_sandbox',
            'password' => getenv('DEV004_MYSQL_PASSWORD'), 'persistent' => false, 'unix_socket' => $socket,
            'timezone' => 'UTC',
        ];
    }

    private function fixture(bool $seed = true, ?Mysql $driver = null): void
    {
        $this->db = new Connection(($driver !== null ? ['driver' => $driver] : []) + $this->config());
        AutRegistration::requireIsolatedDatabase($this->db);
        $archive = AutContentArchive::read(ROOT . '/tools/content/examples/aut-004/completion.zip');
        $this->documents = array_map(static fn($bytes) => json_decode($bytes, true, flags: JSON_THROW_ON_ERROR), $archive['files']);
        if ($seed) {
            $this->seedMasters();
        }
        $this->captureSupport();
        $this->profile(['registration_enabled' => '1']);
    }

    private function captureSupport(): void
    {
        $dir = $this->work . '/snapshot-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($dir, 0700));
        $support = SupportArchive::create($this->db, $dir, 'staging', self::LIMIT);
        // Replay the synthetic AUT-004 review timeline against a fixture snapshot of the current DB.
        $this->support = array_intersect_key($this->documents['manifest.json']['support'], [
            'acquired_at' => true, 'generated_at' => true,
        ]) + $support;
        SupportReceipts::confirm($this->work, $this->support);
    }

    private function seedMasters(): void
    {
        $content = $this->documents['content.json'];
        $content['manifest']['expected_counts']['questions'] = 0;
        $content['manifest']['expected_counts']['exam_questions'] = 0;
        $content['questions'] = $content['exam_questions'] = [];
        $this->db->transactional(static function (Connection $db) use ($content): void {
            $plan = new ImportPlan($db, ImportPackage::readJson(self::encode($content)));
            self::assertSame([], $plan->issues);
            $plan->apply();
        });
        $this->ownsMasters = true;
    }

    private function prepareSuccessor(string $code, string $change, int $version = 2): void
    {
        $manifest = &$this->documents['manifest.json'];
        $manifest['package_id'] = 'ab22f55a-60ae-4bf3-8d3d-52fb9d311773';
        $manifest['request_id'] = 'SUCCESSOR-REQUEST';
        $manifest['counts'] = ['requested' => 1, 'produced' => 1, 'passed' => 1, 'held' => 0, 'failed' => 0];
        $content = &$this->documents['content.json'];
        $content['questions'] = [$content['questions'][0]];
        $content['exam_questions'] = [$content['exam_questions'][0]];
        $content['manifest']['expected_counts']['questions'] = $content['manifest']['expected_counts']['exam_questions'] = 1;
        $this->documents['reviews.json']['reviews'] = [$this->documents['reviews.json']['reviews'][0]];
        $this->documents['evidence.json']['items'] = [$this->documents['evidence.json']['items'][0]];
        $question = &$content['questions'][0];
        unset($question['local_id']);
        $question['code'] = $content['exam_questions'][0]['question'] = $code;
        $question['update'] = true;
        $question['change_type'] = $change;
        $question['change_reason'] = '架空の解説を追記。';
        $question['explanation'] .= "\n\n架空の追記。";
        $question['version_no'] = $content['exam_questions'][0]['version_no'] = $version;
    }

    /** @return array<string,string> Exact archived documents. */
    private function pack(string $comment = ''): array
    {
        $docs = $this->documents;
        $manifest = &$docs['manifest.json'];
        $content = &$docs['content.json'];
        $content['manifest']['package_id'] = $manifest['package_id'];
        $manifest['support'] = array_intersect_key($this->support, $manifest['support']) + $manifest['support'];
        $source = $this->support['files'][SupportArchive::AUTHORING]['sha256'];
        $coverage = $this->support['files'][SupportArchive::COVERAGE]['sha256'];
        $count = $this->support['counts']['questions'];
        $identity = array_intersect_key($manifest, $docs['reviews.json']);
        $docs['reviews.json'] = $identity + $docs['reviews.json'];
        $docs['reviews.json']['format'] = 'aut-reviews-1';
        $docs['evidence.json'] = $identity + $docs['evidence.json'];
        $docs['evidence.json']['format'] = 'aut-evidence-1';
        $docs['evidence.json']['support'] = [
            'identity' => $manifest['support'], 'environment' => 'staging',
            'authoring_sha256' => $source, 'coverage_sha256' => $coverage, 'registered_versions' => $count,
        ];
        foreach ($docs['reviews.json']['reviews'] as $index => &$review) {
            $question = $content['questions'][$index];
            $review['target']['import_id'] = $question['local_id'] ?? $question['code'];
            $review['target']['import_version_no'] = $question['version_no'];
            $review['target']['content_hash'] = QuestionContent::registrationDigest($question);
            $review['target']['scope_hash'] = AutContentPackage::scopeDigest(
                AutContentPackage::masterDigest($content),
                $question,
                $content['exam_questions'][$index],
                $manifest,
            );
            $item = &$docs['evidence.json']['items'][$index];
            $item['target'] = $review['target'];
            $item['duplicate_checks']['registered']['sha256'] = $source;
            $item['duplicate_checks']['registered']['count'] = $count;
            $history = &$item['history'][0];
            $history['scope_hash'] = $review['target']['scope_hash'];
            $history['content_hash'] = $review['target']['content_hash'];
            $history['support_sha256'] = ImportPackage::digest($manifest['support']);
            $history['answer_sha256'] = $review['answer_sha256'] = PreregistrationReview::answerDigest($review, $item, $history);
            $history['review_sha256'] = ImportPackage::digest($review);
            $history['disclosure_sha256'] = PreregistrationReview::disclosureDigest($review, $item, $question);
        }
        unset($review, $item, $history);
        $files = array_map(self::encode(...), array_diff_key($docs, ['manifest.json' => true]));
        $manifest['files'] = array_map(static fn($bytes) => ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], $files);
        $files = ['manifest.json' => self::encode($manifest)] + $files;
        $path = $this->work . '/completion.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($files as $name => $bytes) {
            self::assertTrue($zip->addFromString($name, $bytes));
        }
        self::assertTrue($zip->setArchiveComment($comment));
        self::assertTrue($zip->close());

        $bytes = file_get_contents($path);
        self::assertIsString($bytes);
        $this->upload = [
            'size' => (string)strlen($bytes), 'sha256Checksum' => hash('sha256', $bytes), 'version' => '9',
        ];
        $this->override = function (RequestInterface $request) use ($bytes): ?array {
            self::assertFalse($this->db->inTransaction());
            self::assertFalse($this->db->getWriteDriver()->inTransaction());
            if ($request->getMethod() !== 'GET' || basename($request->getUri()->getPath()) !== 'package1') {
                return null;
            }

            return [200, str_contains($request->getUri()->getQuery(), 'alt=media')
                ? $bytes : $this->upload + $this->record('package1')];
        };

        return $files;
    }

    private function registerPackage(?Closure $request = null, ?Closure $afterRecord = null): array
    {
        $settings = DriveSettings::load($this->private, 'staging');
        $run = new DriveRun($this->private, 'staging');

        return $run->exclusive(fn() => RegistrationDrive::register(
            $settings,
            $run,
            $this->work,
            'package1',
            fn() => $this->db,
            $this->client(...),
            $request ?? $this->request(...),
            function (array $result) use ($afterRecord): void {
                self::assertFalse($this->db->inTransaction());
                $this->audits[] = $result;
                $afterRecord?->__invoke();
            },
        ));
    }

    private function resend(): array
    {
        $run = new DriveRun($this->private, 'staging');

        return $run->exclusive(fn() => RegistrationDrive::resend(
            DriveSettings::load($this->private, 'staging'),
            $this->db,
            $this->client(),
            $this->work,
        ));
    }

    private function request(array $record, array $changes = []): AutRegistrationRequest
    {
        return new AutRegistrationRequest(...$changes + [
            'environment' => self::SCOPE[0],
            'certification' => self::SCOPE[1],
            'exam' => self::SCOPE[2],
            'requestId' => $this->documents['manifest.json']['request_id'],
            'runId' => $this->documents['manifest.json']['run_id'],
            'requested' => $this->documents['manifest.json']['counts']['requested'],
            'rule' => AutContentPackage::RULE_VERSION,
            'driveFileId' => $record['id'],
            'driveVersion' => $record['version'],
            'zipSha256' => $record['sha256Checksum'],
            'snapshotId' => $this->support['snapshot_id'],
            'externalEvidenceVerified' => true,
        ]);
    }

    /** @return array<string,int> */
    private function registrationCounts(Connection $db): array
    {
        $counts = [];
        foreach (
            [
            'questions', 'question_versions', 'question_choices', 'question_version_sources', 'exam_questions',
            'exam_question_domains', 'aut_preregistration_reviews', 'aut_registration_results',
            ] as $table
        ) {
            $counts[$table] = (int)$db->execute("SELECT COUNT(*) FROM $table")->fetchColumn(0);
        }

        return $counts;
    }

    private function reviewCount(): int
    {
        return (int)$this->db->execute('SELECT COUNT(*) FROM aut_preregistration_reviews')->fetchColumn(0);
    }

    private function questionCount(): int
    {
        return (int)$this->db->execute(
            "SELECT COUNT(*) FROM questions q JOIN certifications c ON c.id=q.certification_id WHERE c.code='FIXTURE-CERT'",
        )->fetchColumn(0);
    }

    private static function encode(array $array): string
    {
        return json_encode($array, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
