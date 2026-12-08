<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Release;

use App\Service\Release\GuestDatabase;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GuestDatabaseTest extends TestCase
{
    private const RESTORE = 'heibon-salaryman_workbooks_rst';
    private const ACCOUNT = '`heibon-salaryman_workbooks_rst`@`%`';
    private const USAGE = 'GRANT USAGE ON *.* TO ' . self::ACCOUNT;
    private const ALL = 'GRANT ALL PRIVILEGES ON `' . self::RESTORE . '`.* TO ' . self::ACCOUNT;

    /** Match exactly the dedicated Sakura account on the fixed server. */
    public function testApprovedSharedRestoreAcceptsExactGrantInEitherOrder(): void
    {
        $grants = [self::USAGE, self::ALL];
        GuestDatabase::verifyGrants($this->profile($grants), $grants, false);
        GuestDatabase::verifyGrants($this->profile($grants), array_reverse($grants), false);
        $this->addToAssertionCount(2);
    }

    /** Keep literal and escaped grants usable with the exception disabled. */
    public function testOrdinaryRestoreGrantDoesNotNeedException(): void
    {
        $literal = [self::USAGE, self::ALL];
        $scope = str_replace('_', '\\_', self::RESTORE);
        $escaped = [self::USAGE, "GRANT ALL PRIVILEGES ON `$scope`.* TO " . self::ACCOUNT];
        GuestDatabase::verifyGrants($this->profile($literal, 'no'), $literal, true);
        GuestDatabase::verifyGrants($this->profile($escaped, 'no'), $escaped, false);
        $this->addToAssertionCount(2);
    }

    /** A changed profile must never enable the wildcard rule on a different server or account. */
    public function testSharedRestoreNeedsExplicitApprovalAndMatchingIdentity(): void
    {
        $grants = [self::USAGE, self::ALL];
        $profile = $this->profile($grants);
        foreach (
            [
            ['allow_unescaped_grant' => 'no'],
            ['user' => 'heibon-salaryman_workbooks'],
            ['account' => self::RESTORE . '@localhost'],
            ['host' => 'example.invalid'],
            ['uuid' => '00000000-0000-0000-0000-000000000000'],
            ['database' => 'heibon-salaryman_workbooks_stg'],
            ['grants' => str_repeat('0', 64)],
            ] as $change
        ) {
            $this->assertRejected($change + $profile, $grants);
        }
    }

    /** Reject different rights even when the supplied digest matches the altered grants. */
    public function testSharedRestoreAcceptsNoOtherPrivileges(): void
    {
        foreach (
            [
            [self::USAGE, self::ALL . ' WITH GRANT OPTION'],
            [self::USAGE, str_replace('ALL PRIVILEGES', 'SELECT', self::ALL)],
            [self::ALL, 'GRANT SELECT ON *.* TO ' . self::ACCOUNT],
            [self::USAGE, self::ALL, 'GRANT SELECT ON `heibon-salaryman_workbooks`.* TO ' . self::ACCOUNT],
            [self::USAGE, self::ALL, 'GRANT SELECT ON `heibon-salaryman_workbooks_stg`.* TO ' . self::ACCOUNT],
            ] as $grants
        ) {
            $this->assertRejected($this->profile($grants), $grants);
        }
    }

    /**
     * Build the independently hashed profile used by the grant verifier.
     *
     * @param list<string> $grants Observed grant statements.
     * @param string $approval Whether the owner approved the wildcard spelling.
     * @return array<string,string>
     */
    private function profile(array $grants, string $approval = 'yes'): array
    {
        sort($grants, SORT_STRING);

        return [
            'database' => self::RESTORE, 'user' => self::RESTORE, 'account' => self::RESTORE . '@%',
            'host' => 'mysql3120.db.sakura.ne.jp', 'uuid' => 'a8cb78c3-e172-11f1-a547-5254008f6afc',
            'allow_unescaped_grant' => $approval, 'grants' => hash('sha256', implode("\n", $grants) . "\n"),
        ];
    }

    /**
     * Assert a fail-closed decision without making a database connection.
     *
     * @param array<string,string> $profile Approved identity.
     * @param list<string> $grants Observed grant statements.
     */
    private function assertRejected(array $profile, array $grants): void
    {
        try {
            GuestDatabase::verifyGrants($profile, $grants, false);
        } catch (RuntimeException $error) {
            $this->assertSame('Guest database grants mismatch.', $error->getMessage());

            return;
        }
        $this->fail('An unapproved restore grant was accepted.');
    }
}
