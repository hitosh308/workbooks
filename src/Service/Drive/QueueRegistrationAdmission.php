<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Service\Content\AutRegistration;
use Cake\Database\Connection;
use Throwable;
use WorkbooksStaging;

/** The explicit staging route is separate from the candidate-only sandbox admission. */
final readonly class QueueRegistrationAdmission
{
    /** Enforce the separate staging switch and deployed checkout before any DB use. */
    public function __construct(private DriveSettings $settings, private bool $isolated = false)
    {
        $settings->requireQueueRegistration();
        if ($this->isolated && defined('WORKBOOKS_TEST_BOOTSTRAP')) {
            return;
        }
        if (
            PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'staging' || !defined('WORKBOOKS_STAGING_ROOT')
            || getcwd() !== WORKBOOKS_STAGING_ROOT
        ) {
            throw new DriveFailure('registration_disabled');
        }
    }

    /** Verify the write/read identities and grants, including after reconnecting to resolve a lost commit. */
    public function verify(Connection $db): void
    {
        $this->settings->requireQueueRegistration();
        if ($this->isolated && defined('WORKBOOKS_TEST_BOOTSTRAP')) {
            AutRegistration::requireIsolatedDatabase($db, stagingFixture: true);

            return;
        }
        if ($db->inTransaction() || $db->getWriteDriver()->inTransaction()) {
            throw new DriveFailure('database_unconfirmed', retryable: true);
        }
        $db->getWriteDriver()->disableQueryLogging();
        try {
            WorkbooksStaging::database($db, WorkbooksStaging::profile(), checkGrants: true);
        } catch (Throwable) {
            throw new DriveFailure('environment');
        }
    }
}
