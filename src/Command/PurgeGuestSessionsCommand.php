<?php
declare(strict_types=1);

namespace App\Command;

use App\Service\Deletion\MemberAdmission;
use App\Service\Practice\GuestStore;
use App\Service\Release\GuestAdmission;
use App\Service\Release\ReleaseMode;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use RuntimeException;
use Throwable;

final class PurgeGuestSessionsCommand extends Command
{
    /** Count eligible guest sessions by default. The console runner holds the restore permit. */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        if (!ReleaseMode::guest() && MemberAdmission::required() && !MemberAdmission::drainRequired()) {
            $io->err('Restore admission unavailable.');

            return self::CODE_ERROR;
        }

        $apply = (bool)$args->getOption('apply');
        try {
            if (ReleaseMode::guarded()) {
                $db = ConnectionManager::get('default');
                if (!$db instanceof Connection) {
                    throw new RuntimeException('Admission database unavailable.');
                }
                GuestAdmission::requirePermit($db);
            }
            $result = GuestStore::purgeExpired($apply);
        } catch (Throwable) {
            $io->err('Guest session purge outcome unknown.');

            return self::CODE_ERROR;
        }

        $mode = $apply ? 'Processed' : 'Eligible';
        $io->out("$mode guest session records: {$result['records']}");
        if ($apply) {
            $io->out("Removed abandoned staging files: {$result['pending']}");
        }
        if ($result['failed'] > 0) {
            $io->err("Guest session records with unconfirmed outcome: {$result['failed']}");

            return self::CODE_ERROR;
        }

        return self::CODE_SUCCESS;
    }

    /** @inheritDoc */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription('Purge guest learning data using the stored idle and absolute deadlines.')
            ->addOption('apply', ['boolean' => true, 'help' => 'Apply cleanup under the guest session locks.']);
    }
}
