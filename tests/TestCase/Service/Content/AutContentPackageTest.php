<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Content;

use App\Service\Admin\AdminDenied;
use App\Service\Content\AutContentArchive;
use App\Service\Content\AutContentPackage;
use App\Service\Content\ImportPackage;
use App\Service\Content\PreregistrationReview;
use App\Service\Content\QuestionContent;
use App\Service\Drive\SupportArchive;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class AutContentPackageTest extends TestCase
{
    private const EXAMPLES = ROOT . '/tools/content/examples/aut-004';
    private const SCOPE = ['staging', 'FIXTURE-CERT', 'FIXTURE-EXAM'];
    private const ZIP_NAMES = ['manifest.json', 'content.json', 'reviews.json', 'evidence.json'];

    private string $directory;
    private array $documents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/aut004-' . bin2hex(random_bytes(16));
        self::assertTrue(mkdir($this->directory, 0700));
        $archive = AutContentArchive::read(self::EXAMPLES . '/completion.zip');
        $this->documents = array_map(static fn($bytes) => json_decode($bytes, true, flags: JSON_THROW_ON_ERROR), $archive['files']);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    public function testFictionalArchiveAndOriginalSupportWithS050Compatibility(): void
    {
        $archivePath = self::EXAMPLES . '/completion.zip';
        $support = $this->support();
        $result = $this->verify($archivePath, $support);
        self::assertSame(hash_file('sha256', $archivePath), $result->zipSha256);
        self::assertSame(2, $result->manifest['counts']['passed']);
        self::assertSame([100, 90], array_column($result->reviews['reviews'], 'score'));
        self::assertSame([], $result->content->images);
        $jsonPath = $this->directory . '/content.json';
        file_put_contents($jsonPath, AutContentArchive::read($archivePath)['files']['content.json']);
        $s050 = ImportPackage::read($jsonPath);
        self::assertSame($s050->hash, $result->content->hash);
        self::assertSame($s050->data, $result->content->data);
        self::assertSame($result->zipSha256, $this->verify($archivePath)->zipSha256);
    }

    public function testCliValidatesSchemasBeforeLoadingTheDatabaseBootstrap(): void
    {
        $manifest = array_replace($this->documents['manifest.json'], [
            'format' => 'aut-content-2',
            'rule_version' => 'AUT012-PRE-1.0',
            'approval_ref' => 'AUT010-J18',
            'skill_commit' => str_repeat('a', 40),
            'generation' => 'fixture-generation',
            'attempt_id' => '352fde12-ccdd-4fd8-a9b9-f84d893e09d5',
            'request_sha256' => str_repeat('b', 64),
        ]);
        $manifest['counts']['requested'] = 50;
        $manifest['support'] += ['format' => 'support-2', 'projection_sha256' => str_repeat('c', 64)];
        $script = <<<'PHP'
            use App\Service\Admin\AdminDenied;
            use App\Service\Content\AutContentArchive;
            use App\Service\Content\ImportPackage;
            use Cake\Datasource\ConnectionManager;

            $root = $argv[1];
            require $root . '/vendor/autoload.php';
            require $root . '/config/environment.php';
            if (defined('ROOT')) {
                throw new RuntimeException('The CLI fixture must start without application paths.');
            }
            $manifest = AutContentArchive::document(stream_get_contents(STDIN), 'aut-content-2');
            $archive = AutContentArchive::read($root . '/tools/content/examples/aut-004/completion.zip');
            ImportPackage::readJson($archive['files']['content.json']);
            ImportPackage::readReview($root . '/tools/content/examples/output/review.json');
            $manifest['counts']['requested'] = 49;
            try {
                AutContentArchive::document(json_encode($manifest, JSON_THROW_ON_ERROR), 'aut-content-2');
                throw new RuntimeException('The CLI accepted an invalid batch manifest.');
            } catch (AdminDenied $error) {
                if ($error->getCode() !== 422) {
                    throw $error;
                }
            }

            define('WORKBOOKS_TEST_BOOTSTRAP', true);
            require $root . '/config/bootstrap.php';
            if (ROOT !== $root || (int)ConnectionManager::get('test')->execute('SELECT 1')->fetchColumn(0) !== 1) {
                throw new RuntimeException('The application bootstrap did not open the isolated test database.');
            }
            echo "ok\n";
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-r', $script, ROOT],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->directory,
        );
        self::assertIsResource($process);
        fwrite($pipes[0], self::encode($manifest));
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), (string)$errors);
        self::assertSame('', $errors);
        self::assertSame("ok\n", $output);
    }

    public static function scopes(): array
    {
        return [
            'environment' => ['production', 'FIXTURE-CERT', 'FIXTURE-EXAM'],
            'certification' => ['staging', 'OTHER-CERT', 'FIXTURE-EXAM'],
            'exam' => ['staging', 'FIXTURE-CERT', 'OTHER-EXAM'],
        ];
    }

    #[DataProvider('scopes')]
    public function testCallerScopeMustMatch(string $environment, string $certification, string $exam): void
    {
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('依頼の環境・資格・試験版');
        AutContentPackage::verify(self::EXAMPLES . '/completion.zip', $environment, $certification, $exam);
    }

    public static function originalSupportChanges(): array
    {
        return [
            'snapshot id' => ['snapshot_id', str_repeat('8', 32)],
            'generated at' => ['generated_at', '2026-01-01T00:00:59.000000Z'],
        ];
    }

    #[DataProvider('originalSupportChanges')]
    public function testTrustedOriginalSupportMustMatch(string $field, string $value): void
    {
        $support = $this->support();
        $support[$field] = $value;
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('検証済みsupport.zip');
        $this->verify(self::EXAMPLES . '/completion.zip', $support);
    }

    public function testExactlyThirtySixHoursIsValidDuringLaterReverification(): void
    {
        $this->bindSupportTimes(['acquired_at' => '2025-12-30T12:01:30.000000Z']);
        $archive = $this->pack();
        $first = $this->verify($archive);
        $resend = AutContentPackage::verify($archive, ...self::SCOPE, now: new DateTimeImmutable('2026-02-01Z'));
        self::assertSame($first->zipSha256, $resend->zipSha256);
        self::assertSame(2, $resend->manifest['counts']['passed']);
    }

    public function testAcquisitionToUseStartBeyondThirtySixHoursIsRejected(): void
    {
        $this->bindSupportTimes(['acquired_at' => '2025-12-30T12:01:29.999999Z']);
        $archive = $this->pack();
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('36時間');
        $this->verify($archive);
    }

    public static function invalidSupportTimes(): array
    {
        return [
            'generation before acquisition' => [['generated_at' => '2025-12-31T23:59:59Z'], '時系列'],
            'verification before generation' => [['verified_at' => '2026-01-01T00:00:59Z'], '時系列'],
            'use before verification' => [['use_started_at' => '2026-01-01T00:01:14.999999Z'], '時系列'],
            'use after initial fixation' => [['use_started_at' => '2026-01-01T00:02:00.000001Z'], '初回制作対象'],
            'acquisition after initial fixation' => [[
                'acquired_at' => '2026-01-01T00:02:01.000000Z',
                'generated_at' => '2026-01-01T00:02:02.000000Z',
                'verified_at' => '2026-01-01T00:02:03Z',
                'use_started_at' => '2026-01-01T00:02:04Z',
            ], '初回制作対象'],
        ];
    }

    #[DataProvider('invalidSupportTimes')]
    public function testSupportTimelinesRejectInvalidTimesEvenBeforeLatestRevision(array $times, string $message): void
    {
        $this->revise();
        $this->bindSupportTimes($times);
        $archive = $this->pack();
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage($message);
        $this->verify($archive);
    }

    public function testOriginalSupportBindingIsCheckedOnEarlierRevisions(): void
    {
        $this->revise();
        $this->sealReview();
        $this->documents['evidence.json']['items'][0]['history'][0]['support_sha256'] = str_repeat('a', 64);
        $archive = $this->pack();
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('利用開始日時が改訂の固定証跡');
        $this->verify($archive);
    }

    public static function documentChanges(): array
    {
        return [
            'package id' => ['content', ['manifest', 'package_id'], '00000000-0000-0000-0000-000000000000', 'package_id'],
            'content certification' => ['content', ['questions', 0, 'certification'], 'OTHER', '収録範囲'],
            'content exam' => ['content', ['exam_questions', 0, 'exam'], 'OTHER', '収録範囲'],
            'other master exam' => ['content', ['exam_domains', 0, 'exam'], 'OTHER', '依頼範囲'],
            'content changed' => ['content', ['questions', 0, 'explanation'], '改訂した解説', '内容ハッシュ'],
            'inclusion changed' => ['content', ['exam_questions', 0, 'sort_order'], 9, '収録範囲'],
            'master changed' => ['content', ['exam_domains', 0, 'name'], '改訂した分野', '収録範囲'],
            'review target' => ['reviews', ['reviews', 0, 'target', 'import_id'], 'OTHER', 'レビュー対象'],
            'evidence target' => ['evidence', ['items', 0, 'target', 'production_revision'], 2, '証跡とレビューの対象'],
            'registration receipt' => ['reviews', ['reviews', 0, 'registered_at'], '2026-01-01T00:07:00Z', 'Schema不一致'],
            'review envelope' => ['reviews', ['run_id'], 'OTHER', 'run_id'],
            'review required count' => ['reviews', ['reviews', 1], null, '件数が一致しません'],
            'evidence required count' => ['evidence', ['items', 1], null, '件数が一致しません'],
            'support mismatch' => ['evidence', ['support', 'identity', 'snapshot_id'], str_repeat('a', 32), '識別情報'],
            'support hash mismatch' => ['evidence', ['support', 'coverage_sha256'], str_repeat('a', 64), 'comparison_digest'],
            'missing support verification time' => ['manifest', ['support', 'verified_at'], null, 'Schema不一致'],
            'support use not bound to scope' => [
                'manifest', ['support', 'use_started_at'], '2026-01-01T00:01:31Z', '識別情報',
            ],
            'registered corpus count' => ['evidence', ['items', 0, 'duplicate_checks', 'registered', 'count'], 1, '重複照合の範囲'],
            'missing official examples' => ['evidence', ['items', 0, 'duplicate_checks', 'official_examples'], null, 'Schema不一致'],
            'duplicate warning' => ['evidence', ['items', 0, 'duplicate_checks', 'work_in_progress', 'result'], 'WARN', '重複照合に'],
            'missing source' => ['evidence', ['items', 0, 'sources'], [], 'Schema不一致'],
            'wrong source location' => ['evidence', ['items', 0, 'sources', 0, 'reference_location'], '別の箇所', '参照箇所'],
            'wrong source URL' => ['evidence', ['items', 0, 'sources', 0, 'url'], 'https://example.invalid/wrong', '参照箇所'],
            'missing rights' => ['evidence', ['items', 0, 'sources', 0, 'rights'], null, 'Schema不一致'],
            'unknown rights' => ['evidence', ['items', 0, 'authorship_rights', 'status'], 'NOT_CHECKED', '権利・利用条件'],
            'agent proof missing' => ['evidence', ['items', 0, 'execution', 'run', 'artifact'], null, 'Schema不一致'],
            'same reviewer' => ['reviews', ['reviews', 0, 'reviewer', 'id'], 'fixture-author', '担当分離'],
            'same conversation' => ['reviews', ['reviews', 0, 'reviewer', 'context_id'], 'fixture-author-chat', '担当分離'],
            'answer disclosure attestation' => ['evidence', ['items', 0, 'attestation', 'answer_hidden_until_fixed'], false, '非開示'],
            'answer embedded in blind' => ['evidence', ['items', 0, 'blind', 'explanation'], '正解の解説', 'Schema不一致'],
            'blind changed' => ['evidence', ['items', 0, 'blind', 'body'], '別の問題文', '正解非開示データ'],
            'answer original' => ['evidence', ['items', 0, 'fixed_answer', 'ids'], ['choice-11'], '固定原票'],
            'fixed answer reviewer context' => [
                'evidence', ['items', 0, 'fixed_answer', 'reviewer_context_id'], 'another-context', '固定原票',
            ],
            'latest history reviewer id' => [
                'evidence', ['items', 0, 'history', 0, 'reviewer_id'], 'another-reviewer', '担当・会話識別子',
            ],
            'latest history reviewer context' => [
                'evidence', ['items', 0, 'history', 0, 'reviewer_context_id'], 'another-context', '担当・会話識別子',
            ],
            'missing history reviewer context' => [
                'evidence', ['items', 0, 'history', 0, 'reviewer_context_id'], null, 'Schema不一致',
            ],
            'bad answer digest' => ['evidence', ['items', 0, 'history', 0, 'answer_sha256'], str_repeat('a', 64), '固定記録'],
            'bad disclosure digest' => ['evidence', ['items', 0, 'history', 0, 'disclosure_sha256'], str_repeat('a', 64), '開示記録'],
            'bad review digest' => ['evidence', ['items', 0, 'history', 0, 'review_sha256'], str_repeat('a', 64), '固定記録'],
            'third correction' => ['reviews', ['reviews', 0, 'target', 'production_revision'], 4, 'Schema不一致'],
            'bad history count' => ['reviews', ['reviews', 0, 'target', 'production_revision'], 2, '証跡とレビューの対象'],
            'timeline inversion' => ['evidence', ['items', 0, 'history', 0, 'received_at'], '2026-01-01T00:02:00Z', '時系列'],
            'future created' => ['manifest', ['created_at'], '2099-01-01T00:08:00Z', '作成日時'],
            'future source checks' => ['evidence', ['items', 0, 'sources', 0, 'checked_at'], '2099-01-01T00:08:00Z', '確認日時'],
            'non-UTC' => ['manifest', ['created_at'], '2026-01-01T09:08:00+09:00', 'Schema不一致'],
            'unknown rule' => ['manifest', ['rule_version'], 'CNT122-1.0', 'Schema不一致'],
            'zero passed' => ['manifest', ['counts', 'passed'], 0, 'Schema不一致'],
            'counts reconciliation' => ['manifest', ['counts', 'failed'], 1, '制作件数'],
            'score mismatch' => ['reviews', ['reviews', 0, 'score'], 91, '品質スコア'],
            'coefficient outside scale' => ['reviews', ['reviews', 0, 'ratings', 'accuracy', 'coefficient'], 0.7, 'Schema不一致'],
            'major defect' => ['reviews', ['reviews', 0, 'major_defects'], ['重大不備あり'], '重大不備'],
            'incomplete critical finding' => ['reviews', ['reviews', 0, 'critical_findings', 'NG-01'], null, 'Schema不一致'],
            'critical finding' => ['reviews', ['reviews', 0, 'critical_findings', 'NG-01', 'result'], 'FOUND', 'NG-01〜10'],
            'unknown critical finding' => ['reviews', ['reviews', 0, 'critical_findings', 'NG-01', 'result'], 'NOT_CHECKED', 'NG-01〜10'],
            'unchecked' => ['reviews', ['reviews', 0, 'checks', 0, 'result'], 'NOT_CHECKED', '正式チェック'],
            'unresolved warn' => ['reviews', ['reviews', 0, 'checks', 0, 'result'], 'WARN', '正式チェック'],
            'system reserved' => ['reviews', ['reviews', 0, 'checks', 0, 'check_code'], 'SYSTEM_BODY_MATCH', '予約コード'],
            'duplicate official check' => ['reviews', ['reviews', 0, 'checks', 0, 'check_code'], 'ANSWER_UNIQUENESS', '重複'],
            'non-media N/A' => ['reviews', ['reviews', 0, 'checks', 0, 'result'], 'N/A', '正式チェック'],
            'missing N/A reason' => ['reviews', ['reviews', 0, 'checks', 13, 'reason'], null, '理由欠落'],
            'held in completed' => ['reviews', ['reviews', 0, 'decision'], 'HELD', '最終判定'],
            'failed in completed' => ['reviews', ['reviews', 0, 'decision'], 'FAIL', '最終判定'],
            'incorrect type' => ['reviews', ['reviews', 0, 'score'], '100', 'Schema不一致'],
        ];
    }

    #[DataProvider('documentChanges')]
    public function testDocumentChangesAreRejected(string $document, array $path, mixed $value, string $error): void
    {
        $field = array_pop($path);
        $row = &$this->documents["$document.json"];
        foreach ($path as $segment) {
            $row = &$row[$segment];
        }
        if ($value === null) {
            unset($row[$field]);
        } else {
            $row[$field] = $value;
        }
        $archive = $this->pack();
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage($error);
        $this->verify($archive);
    }

    public function testRewrappingInADifferentRunDoesNotReuseReview(): void
    {
        foreach (['manifest.json', 'reviews.json', 'evidence.json'] as $name) {
            $this->documents[$name]['run_id'] = 'ANOTHER-RUN';
        }
        $archive = $this->pack();
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('収録範囲');
        $this->verify($archive);
    }

    public function testRejectsDuplicateAndMissingTargetsWithUnchangedCounts(): void
    {
        $this->documents['reviews.json']['reviews'][1] = $this->documents['reviews.json']['reviews'][0];
        $archive = $this->pack();
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('識別子の行が重複');
        $this->verify($archive);
    }

    public function testRejectsCorrectlyRecalculatedScoreBelowNinety(): void
    {
        $review = &$this->documents['reviews.json']['reviews'][0];
        $review['ratings']['accuracy']['coefficient'] = 0.8;
        $review['ratings']['clarity']['coefficient'] = 0.8;
        $review['ratings']['difficulty']['coefficient'] = 0.5;
        $review['score'] = 89;
        $this->sealReview();
        $archive = $this->pack();
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('品質スコア');
        $this->verify($archive);
    }

    public function testRejectsWrongAnswerEvenWithRecomputedDigests(): void
    {
        $this->documents['reviews.json']['reviews'][1]['independent_answer_ids'] = ['choice-10', 'choice-11'];
        $this->sealReview(1);
        $archive = $this->pack();
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('独立解答の正解集合');
        $this->verify($archive);
    }

    public function testRejectsDisclosureAtAnswerFixationEvenWithRecomputedDigests(): void
    {
        $review = &$this->documents['reviews.json']['reviews'][0];
        $review['disclosed_at'] = $review['answered_at'];
        $this->sealReview();
        $archive = $this->pack();
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('時系列');
        $this->verify($archive);
    }

    public function testRevisionTwoWithNewReviewStillUsesS050VersionOne(): void
    {
        $this->revise();
        $this->sealReview();
        $result = $this->verify($this->pack());
        $target = $result->reviews['reviews'][0]['target'];
        $item = $result->evidence['items'][0];
        self::assertSame(2, $target['production_revision']);
        self::assertSame(1, $target['import_version_no']);
        self::assertSame(['fixture-reviewer', 'fixture-reviewer'], array_column($item['history'], 'reviewer_id'));
        self::assertSame(['fixture-review-chat', 'new-review-chat'], array_column($item['history'], 'reviewer_context_id'));
        self::assertSame('new-review-chat', $item['fixed_answer']['reviewer_context_id']);
    }

    public static function reusedContexts(): array
    {
        return [
            'previous reviewer' => ['fixture-review-chat', '正解開示済み'],
            'previous reviewer in different case' => ['FIXTURE-REVIEW-CHAT', '正解開示済み'],
            'prior author after current author starts a new conversation' => ['fixture-author-chat', '改訂履歴の作問・レビューの会話分離'],
        ];
    }

    #[DataProvider('reusedContexts')]
    public function testRevisionRejectsReusedContextDespiteFreshAnswerAndDigests(string $context, string $message): void
    {
        $this->revise();
        $review = &$this->documents['reviews.json']['reviews'][0];
        $review['author']['context_id'] = 'new-author-chat';
        $review['reviewer']['context_id'] = $context;
        $this->sealReview();
        $archive = $this->pack();
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage($message);
        $this->verify($archive);
    }

    public function testThirdRevisionCannotReuseTheFirstReviewConversation(): void
    {
        $this->revise();
        $this->sealReview();
        $this->revise();
        $this->documents['reviews.json']['reviews'][0]['reviewer']['context_id'] = 'fixture-review-chat';
        $this->sealReview();
        $archive = $this->pack();
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('正解開示済み');
        $this->verify($archive);
    }

    public function testSupportUseStartIsBoundIntoScopeHash(): void
    {
        $support = &$this->documents['manifest.json']['support'];
        $support['use_started_at'] = '2026-01-01T00:01:31Z';
        $this->documents['evidence.json']['support']['identity'] = $support;
        $archive = $this->pack();
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('収録範囲');
        $this->verify($archive);
    }

    public function testExistingQuestionUsesExplicitS050SuccessorFields(): void
    {
        $content = &$this->documents['content.json'];
        $review = &$this->documents['reviews.json']['reviews'][0];
        $question = &$content['questions'][0];
        $inclusion = &$content['exam_questions'][0];
        unset($question['local_id']);
        $question['code'] = $inclusion['question'] = 'EXISTING-Q';
        $question['version_no'] = $inclusion['version_no'] = 3;
        $question['update'] = true;
        $question['change_type'] = 'MINOR';
        $question['change_reason'] = '解説の表現を明確化。';
        $review['target']['import_id'] = $question['code'];
        $review['target']['import_version_no'] = $question['version_no'];
        $review['target']['scope_hash'] = AutContentPackage::scopeDigest(
            AutContentPackage::masterDigest($content),
            $question,
            $inclusion,
            $this->documents['manifest.json'],
        );
        $this->documents['evidence.json']['items'][0]['target'] = $review['target'];
        $this->sealReview();
        $result = $this->verify($this->pack());
        self::assertSame('EXISTING-Q', $result->content->data['questions'][0]['code']);
        self::assertSame(1, $result->reviews['reviews'][0]['target']['production_revision']);
        self::assertSame(3, $result->reviews['reviews'][0]['target']['import_version_no']);
    }

    public function testRejectsRevisedTargetWithPreviousReview(): void
    {
        $this->revise();
        $this->sealReview();
        $history = &$this->documents['evidence.json']['items'][0]['history'];
        $history[1]['review_sha256'] = $history[0]['review_sha256'];
        $archive = $this->pack();
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('固定記録');
        $this->verify($archive);
    }

    public function testRejectsReusedBlindDistributionWithNewReview(): void
    {
        $this->revise();
        $item = &$this->documents['evidence.json']['items'][0];
        $item['blind']['question_id'] = 'neutral-paper-1';
        $item['neutral_mapping']['question_id'] = 'neutral-paper-1';
        $this->sealReview();
        $archive = $this->pack();
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('時系列');
        $this->verify($archive);
    }

    public function testHeldAndFailedCountsCanBeRecordedWithoutAddingRows(): void
    {
        $this->documents['manifest.json']['counts'] = ['requested' => 5, 'produced' => 4, 'passed' => 2, 'held' => 1, 'failed' => 1];
        self::assertSame(4, $this->verify($this->pack())->manifest['counts']['produced']);
    }

    public function testSeparateDispositionDocumentCanRecordHeldAndFailedEvidence(): void
    {
        $identity = $this->documents['reviews.json'];
        $reviews = $identity['reviews'];
        unset($identity['reviews']);
        $document = [
            'format' => 'aut-dispositions-1', 'created_at' => '2026-01-01T00:08:00Z',
            'items' => [
                ['target' => $reviews[0]['target'], 'decision' => 'HELD', 'reason' => '根拠確認待ち',
                 'review' => ['reference' => 'fixture:held-review', 'sha256' => str_repeat('a', 64)],
                 'evidence' => ['reference' => 'fixture:held-evidence', 'sha256' => str_repeat('b', 64)]],
                ['target' => $reviews[1]['target'], 'decision' => 'FAIL', 'reason' => '独立解答と不一致',
                 'review' => ['reference' => 'fixture:failed-review', 'sha256' => str_repeat('c', 64)],
                 'evidence' => ['reference' => 'fixture:failed-evidence', 'sha256' => str_repeat('d', 64)]],
            ],
        ] + $identity;
        self::assertSame($document, AutContentArchive::document(self::encode($document), 'aut-dispositions-1'));
    }

    public static function zipMembers(): array
    {
        return [
            'missing' => [['manifest.json', 'content.json', 'reviews.json'], '規定の4ファイル'],
            'extra' => [[...self::ZIP_NAMES, 'extra.json'], '規定の4ファイル'],
            'wrong name' => [['manifest.json', 'content.json', 'reviews.json', 'result.json'], 'ファイル名'],
            'parent path' => [['manifest.json', 'content.json', '../reviews.json', 'evidence.json'], 'ファイル名'],
            'windows path' => [['manifest.json', 'content.json', '..\\reviews.json', 'evidence.json'], 'ファイル名'],
            'nested' => [['manifest.json', 'items/content.json', 'reviews.json', 'evidence.json'], 'ファイル名'],
        ];
    }

    #[DataProvider('zipMembers')]
    public function testZipMemberNamesAreExact(array $names, string $message): void
    {
        $files = array_fill_keys($names, 'fixture');
        $zip = $this->writeZip($files);
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage($message);
        $this->verify($zip);
    }

    public function testDuplicateZipMemberIsRejected(): void
    {
        $zip = $this->writeZip(array_fill_keys(['manifest.json', 'content.json', 'evidence.json', 'duplicate.log'], 'fixture'));
        file_put_contents($zip, str_replace('duplicate.log', 'evidence.json', (string)file_get_contents($zip)));
        $this->expectException(AdminDenied::class);
        $this->verify($zip);
    }

    public function testZipSymlinkIsRejected(): void
    {
        $zip = $this->writeZip(array_fill_keys(self::ZIP_NAMES, 'fixture'), static function (ZipArchive $archive): void {
            self::assertTrue($archive->setExternalAttributesName('content.json', ZipArchive::OPSYS_UNIX, 0120777 << 16));
        });
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('項目形式');
        $this->verify($zip);
    }

    public function testEncryptedZipMemberIsRejected(): void
    {
        $zip = $this->writeZip(array_fill_keys(self::ZIP_NAMES, 'fixture'), static function (ZipArchive $archive): void {
            self::assertTrue($archive->setEncryptionName('content.json', ZipArchive::EM_AES_256, 'fixture-only'));
        });
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('暗号化');
        $this->verify($zip);
    }

    public function testInvalidZipIsRejected(): void
    {
        $path = $this->directory . '/invalid.zip';
        file_put_contents($path, "PK\x03\x04fixture");
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('ZIPの形式');
        $this->verify($path);
    }

    public function testCompressedSizeIsBounded(): void
    {
        $path = $this->directory . '/large.zip';
        $file = fopen($path, 'wb');
        self::assertTrue(ftruncate($file, AutContentArchive::MAX_ZIP + 1));
        fclose($file);
        $this->expectException(AdminDenied::class);
        $this->expectExceptionCode(413);
        $this->verify($path);
    }

    public static function expandedSizes(): array
    {
        return [
            'manifest' => [8193, 1, 1, 1],
            'content' => [1, 2097153, 1, 1],
            'reviews' => [1, 1, 2097153, 1],
            'evidence' => [1, 1, 1, 12582913],
            'combined' => [1, 2097152, 2097152, 12582912],
        ];
    }

    #[DataProvider('expandedSizes')]
    public function testExpandedZipAndIndividualSizesAreBounded(int ...$sizes): void
    {
        $zip = $this->writeZip(array_combine(self::ZIP_NAMES, array_map(static fn($size) => str_repeat('x', $size), $sizes)));
        $this->expectException(AdminDenied::class);
        $this->expectExceptionCode(413);
        $this->verify($zip);
    }

    public static function invalidJson(): array
    {
        return [
            'malformed' => ['{"broken":', 'JSONを読み取れません'],
            'duplicate escaped key' => ['{"nested":[{"example":1,"\\u0065xample":2}]}', '重複するキー'],
            'tokens' => ['[' . str_repeat('0,', 500001) . '0]', 'JSON構造が上限'],
            'wrong root type' => ['[]', '形式識別子'],
        ];
    }

    #[DataProvider('invalidJson')]
    public function testInvalidOrAmbiguousJsonIsRejected(string $json, string $message): void
    {
        $archive = $this->pack(['reviews.json' => $json]);
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage($message);
        $this->verify($archive);
    }

    public function testFractionalEncodingOfS050SelectionCountIsRejectedAsInputError(): void
    {
        $content = self::encode($this->documents['content.json']);
        $archive = $this->pack(['content.json' => str_replace(
            '"required_selection_count":2',
            '"required_selection_count":2.0',
            $content,
        )]);
        $this->expectException(AdminDenied::class);
        $this->expectExceptionCode(422);
        $this->expectExceptionMessage('指定選択数');
        $this->verify($archive);
    }

    public function testSha256MismatchIsRejected(): void
    {
        $archive = $this->pack(overrides: ['sha256' => str_repeat('0', 64)]);
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('サイズまたはSHA-256');
        $this->verify($archive);
    }

    public function testManifestSizeMismatchIsRejected(): void
    {
        $archive = $this->pack(overrides: ['size' => 1]);
        $this->expectException(AdminDenied::class);
        $this->expectExceptionMessage('サイズまたはSHA-256');
        $this->verify($archive);
    }

    private function revise(): void
    {
        $r = &$this->documents['reviews.json']['reviews'][0];
        $item = &$this->documents['evidence.json']['items'][0];
        $question = &$this->documents['content.json']['questions'][0];
        $revision = count($item['history']) + 1;
        $minute = $revision === 2 ? '1' : '2';
        $prior = &$item['history'][$revision - 2];
        $prior['archive'] = ['reference' => "fixture:previous-evidence-$revision", 'sha256' => ImportPackage::digest($item)];
        $question['explanation'] = "架空資料に基づいて補足した解説（改訂{$revision}）。";
        $r['target']['production_revision'] = $revision;
        $r['target']['content_hash'] = QuestionContent::registrationDigest($question);
        $item['target'] = $r['target'];
        $item['blind']['question_id'] = "revised-neutral-paper-$revision";
        $item['neutral_mapping']['question_id'] = $item['blind']['question_id'];
        $r['reviewer']['context_id'] = $revision === 2 ? 'new-review-chat' : 'third-review-chat';
        $r['answered_at'] = "2026-01-01T00:{$minute}5:00Z";
        $r['disclosed_at'] = "2026-01-01T00:{$minute}6:00Z";
        $r['reviewed_at'] = "2026-01-01T00:{$minute}7:00Z";
        $item['rights_checked_at'] = $r['reviewed_at'];
        $item['history'][] = [
            'revision' => $revision, 'reason' => '解説を補足したため再固定した。',
            'fixed_at' => "2026-01-01T00:{$minute}0:00Z", 'distributed_at' => "2026-01-01T00:{$minute}2:00Z",
            'received_at' => "2026-01-01T00:{$minute}4:00Z", 'support_sha256' => $prior['support_sha256'],
            'decision' => 'PASS',
        ];
        $this->documents['manifest.json']['created_at'] = "2026-01-01T00:{$minute}8:00Z";
    }

    private function sealReview(int $i = 0): void
    {
        $review = &$this->documents['reviews.json']['reviews'][$i];
        $item = &$this->documents['evidence.json']['items'][$i];
        $history = &$item['history'][array_key_last($item['history'])];
        foreach (['content_hash', 'scope_hash'] as $key) {
            $history[$key] = $review['target'][$key];
        }
        foreach (['answered_at', 'disclosed_at', 'reviewed_at'] as $key) {
            $history[$key] = $review[$key];
        }
        $history['blind_sha256'] = ImportPackage::digest($item['blind']);
        foreach (['author', 'reviewer'] as $role) {
            $history[$role . '_id'] = $review[$role]['id'];
            $history[$role . '_context_id'] = $review[$role]['context_id'];
        }
        $item['fixed_answer'] = [
            'ids' => $review['independent_answer_ids'],
            'reviewer_id' => $review['reviewer']['id'],
            'reviewer_context_id' => $review['reviewer']['context_id'],
        ];
        $review['answer_sha256'] = PreregistrationReview::answerDigest($review, $item, $history);
        $history['answer_sha256'] = $review['answer_sha256'];
        $history['review_sha256'] = ImportPackage::digest($review);
        $history['disclosure_sha256'] = PreregistrationReview::disclosureDigest(
            $review,
            $item,
            $this->documents['content.json']['questions'][$i],
        );
    }

    private function bindSupportTimes(array $times): void
    {
        $manifest = &$this->documents['manifest.json'];
        $evidence = &$this->documents['evidence.json'];
        $content = $this->documents['content.json'];
        $manifest['support'] = $times + $manifest['support'];
        $evidence['support']['identity'] = $manifest['support'];
        $digest = ImportPackage::digest($manifest['support']);
        $masters = AutContentPackage::masterDigest($content);
        foreach ($this->documents['reviews.json']['reviews'] as $i => &$review) {
            $review['target']['scope_hash'] = AutContentPackage::scopeDigest(
                $masters,
                $content['questions'][$i],
                $content['exam_questions'][$i],
                $manifest,
            );
            $item = &$evidence['items'][$i];
            $item['target'] = $review['target'];
            $item['duplicate_checks']['registered']['acquired_at'] = $manifest['support']['acquired_at'];
            foreach ($item['history'] as &$revision) {
                $revision['support_sha256'] = $digest;
            }
            unset($revision);
            $this->sealReview($i);
        }
    }

    private function support(): array
    {
        $path = $this->directory . '/support.zip';
        self::assertTrue(copy(self::EXAMPLES . '/support.zip', $path));
        self::assertTrue(chmod($path, 0600));

        return SupportArchive::verify($path, 'staging', 32768);
    }

    private function verify(string $path, ?array $support = null): AutContentPackage
    {
        return AutContentPackage::verify($path, ...self::SCOPE, trustedSupport: $support, now: new DateTimeImmutable('2026-01-02Z'));
    }

    private function pack(array $raw = [], array $overrides = []): string
    {
        $manifest = $this->documents['manifest.json'];
        $files = $raw + array_map(self::encode(...), array_diff_key($this->documents, ['manifest.json' => true]));
        $manifest['files'] = array_map(static fn($bytes) => ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], $files);
        $manifest['files']['content.json'] = $overrides + $manifest['files']['content.json'];

        return $this->writeZip(['manifest.json' => self::encode($manifest)] + $files);
    }

    private function writeZip(array $files, ?callable $configure = null): string
    {
        $path = $this->directory . '/test.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($files as $name => $bytes) {
            self::assertTrue($zip->addFromString($name, $bytes));
        }
        if ($configure !== null) {
            $configure($zip);
        }
        self::assertTrue($zip->close());

        return $path;
    }

    private static function encode(array $document): string
    {
        return json_encode($document, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
