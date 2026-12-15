<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Content;

use App\Service\Admin\AdminDenied;
use App\Service\Content\AutQualityRule;
use App\Service\Content\Queue\ProductionApprovals;
use App\Service\Content\Queue\ProductionQueue;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Content\Queue\QueueProfile;
use App\Service\Drive\DriveFailure;
use Closure;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ProductionApprovalsTest extends TestCase
{
    private string $private;
    private string|false $environment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->private = sys_get_temp_dir() . '/aut016-' . bin2hex(random_bytes(16));
        self::assertTrue(mkdir($this->private, 0700));
        $this->environment = getenv('APP_ENV');
        putenv('APP_ENV=staging');
    }

    protected function tearDown(): void
    {
        putenv($this->environment === false ? 'APP_ENV' : 'APP_ENV=' . $this->environment);
        foreach (glob($this->private . '/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->private);
        parent::tearDown();
    }

    public function testResolvesExactPairsAndBindsEachApproval(): void
    {
        $first = self::approval();
        $second = ['exam' => '2028', 'skill_commit' => str_repeat('b', 40), 'approval_ref' => 'FIXTURE-SECOND'] + $first;
        $other = ['certification' => 'CERT-B', 'exam' => '2028', 'official_index_sha256' => str_repeat('c', 64),
            'official_mode' => QueueProfile::RETAINED_ORIGINAL] + $second;
        $this->write([$first, $second, $other]);
        $catalog = ProductionApprovals::load($this->private);
        self::assertSame([$first + ['environment' => 'staging'], $second + ['environment' => 'staging'],
            $other + ['environment' => 'staging']], $catalog->active());
        foreach ($catalog->active() as $approval) {
            self::assertSame($approval, $catalog->requireMatch($approval, $approval));
        }
        $this->failure('approval_scope', fn() => $catalog->requireActive('CERT-B', '2027-02'));
        $this->failure('approval_scope', fn() => $catalog->requireActive('UNAPPROVED', '2028'));
        $this->failure('approval_scope', fn() => $catalog->requireActive('CERT-A', 'unapproved'));
        $this->failure('approval_scope', fn() => $catalog->requireActive('cert-a', '2028'));
        $this->failure('approval_scope', fn() => $catalog->requireActive('CERT-A:2027-02', '2028'));

        // The queue can parse the pair while the existing ZIP contract still has its own scope gate.
        $input = ProductionQueue::parseInput(['fixture', 0, 'CERT-A', '2028', 50, '', true], 50);
        self::assertSame(['CERT-A', '2028'], [$input['certification'], $input['exam']]);
        $this->expectException(AdminDenied::class);
        AutQualityRule::requireScope($catalog->requireActive('CERT-A', '2028'));
    }

    public function testRejectsStoppedAndOutOfWindowPairs(): void
    {
        $first = self::approval();
        $this->write([
            $first,
            ['exam' => 'DISABLED', 'enabled' => false] + $first,
            ['exam' => 'FUTURE', 'starts_at' => '2999-01-01T00:00:00Z'] + $first,
            ['exam' => 'EXPIRED', 'stops_at' => '2000-01-02T00:00:00Z'] + $first,
        ]);
        $catalog = ProductionApprovals::load($this->private);
        self::assertSame([$first + ['environment' => 'staging']], $catalog->active());
        foreach (['DISABLED', 'FUTURE', 'EXPIRED'] as $exam) {
            $this->failure('approval_scope', fn() => $catalog->requireActive('CERT-A', $exam));
        }
        self::assertTrue(touch($this->private . '/aut-queue.stop'));
        $this->failure('queue_stopped', fn() => $catalog->active());
        $this->failure('queue_stopped', fn() => $catalog->requireActive('CERT-A', '2027-02'));
    }

    public function testRejectsMismatchedPinsAndEnvironment(): void
    {
        $this->write([self::approval()]);
        $catalog = ProductionApprovals::load($this->private);
        $row = $catalog->requireActive('CERT-A', '2027-02');
        $mismatches = [
            'approval_ref' => 'OTHER', 'rule_version' => AutQualityRule::VERSION, 'skill_commit' => str_repeat('b', 40),
        ];
        foreach ($mismatches as $key => $mismatch) {
            $this->failure('approval_identity', fn() => $catalog->requireMatch([$key => $mismatch] + $row, $row));
        }
        $this->failure('approval_environment', fn() => $catalog->requireMatch(['environment' => 'production'] + $row, $row));
        $this->failure('approval_official_index', fn() => $catalog->requireMatch($row, ['official_index_sha256' =>
            str_repeat('b', 64)] + $row));
        $this->failure('approval_official_index', fn() => $catalog->requireMatch($row, ['official_mode' =>
            QueueProfile::RETAINED_ORIGINAL] + $row));
        putenv('APP_ENV=production');
        $this->failure('approval_environment', fn() => ProductionApprovals::load($this->private));
        $this->write([self::approval()], 'production');
        $catalog = ProductionApprovals::load($this->private);
        self::assertSame('production', $catalog->requireActive('CERT-A', '2027-02')['environment']);
    }

    #[TestWith([['starts_at' => '2000-02-30T00:00:00Z']])]
    #[TestWith([['stops_at' => '2000-01-01T00:00:00Z']])]
    #[TestWith([['required_checks' => ['REQUIRED_ANSWER_ACCURACY']]])]
    #[TestWith([['required_checks' => [...AutQualityRule::REQUIRED, 'REQUIRED_ANSWER_ACCURACY']]])]
    #[TestWith([['required_checks' => []]])]
    #[TestWith([['media' => 'ALLOW']])]
    #[TestWith([['masters' => 'NEW_ALLOWED']])]
    #[TestWith([['skill_commit' => 'aabbccdd']])]
    #[TestWith([['official_index_sha256' => 'short']])]
    #[TestWith([['official_mode' => 'UNVERIFIED']])]
    #[TestWith([['enabled' => 'true']])]
    #[TestWith([['environment' => 'staging']])]
    #[TestWith([['exam' => '../2027-02']])]
    public function testRejectsInvalidApproval(array $overrides): void
    {
        $this->write([$overrides + self::approval()]);
        $this->failure('approval_configuration', fn() => ProductionApprovals::load($this->private));
    }

    public function testRejectsAmbiguousOrNonPrivateCatalogs(): void
    {
        $this->failure('approval_configuration', fn() => ProductionApprovals::load($this->private));
        $approval = self::approval();
        $this->write([$approval, ['enabled' => false] + $approval]);
        $this->failure('approval_configuration', fn() => ProductionApprovals::load($this->private));
        $this->write((object)[$approval]);
        $this->failure('approval_configuration', fn() => ProductionApprovals::load($this->private));
        $this->write([['required_checks' => (object)AutQualityRule::REQUIRED] + $approval]);
        $this->failure('approval_configuration', fn() => ProductionApprovals::load($this->private));
        $this->write([]);
        self::assertSame([], ProductionApprovals::load($this->private)->active());
        $path = $this->private . '/' . ProductionApprovals::FILE;
        file_put_contents($path, '{"format":"aut-production-approvals-1","environment":"staging",'
            . '"approvals":[],"approvals":[]}');
        $this->failure('approval_configuration', fn() => ProductionApprovals::load($this->private));
        $this->write([$approval]);
        chmod($path, 0644);
        $this->failure('approval_configuration', fn() => ProductionApprovals::load($this->private));
    }

    /** @return array<string,mixed> */
    private static function approval(): array
    {
        return [
            'certification' => 'CERT-A', 'exam' => '2027-02', 'enabled' => true, 'approval_ref' => 'FIXTURE-A',
            'rule_version' => AutQualityRule::BATCH, 'skill_commit' => str_repeat('a', 40),
            'starts_at' => '2000-01-01T00:00:00Z', 'stops_at' => null,
            'required_checks' => AutQualityRule::REQUIRED, 'media' => 'NONE', 'masters' => 'EXISTING_ONLY',
            'official_mode' => QueueProfile::PUBLIC_REFERENCE, 'official_index_sha256' => str_repeat('a', 64),
        ];
    }

    /** @param list<array<string,mixed>>|object $rows */
    private function write(array|object $rows, string $environment = 'staging'): void
    {
        QueueDocument::save($this->private . '/' . ProductionApprovals::FILE, [
            'format' => 'aut-production-approvals-1', 'environment' => $environment, 'approvals' => $rows,
        ]);
    }

    private function failure(string $category, Closure $run): void
    {
        try {
            $run();
            self::fail("Expected $category");
        } catch (DriveFailure $error) {
            self::assertSame($category, $error->category);
        }
    }
}
