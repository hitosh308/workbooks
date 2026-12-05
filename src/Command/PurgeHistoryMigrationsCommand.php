<?php
declare(strict_types=1);

namespace App\Command;

use App\Service\Deletion\MemberAdmission;
use App\Service\Deletion\WithdrawalMaintenance;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Datasource\ConnectionManager;
use Throwable;

final class PurgeHistoryMigrationsCommand extends Command
{
    private const EXPIRED = 'expires_at <= UTC_TIMESTAMP(6)';
    private const BATCH_SIZE = 250;
    private const MAX_BATCHES = 20;

    /** Count expired rows by default and delete only after an explicit apply. */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $removed = 0;
        try {
            $db = ConnectionManager::get('default');
            if (!$db instanceof Connection || !$db->getWriteDriver() instanceof Mysql) {
                $io->err('History migration purge requires MySQL.');

                return self::CODE_ERROR;
            }
            if (MemberAdmission::required()) {
                $apply = (bool)$args->getOption('apply');
                $count = (new WithdrawalMaintenance())->purge($db, true, $apply);
                $mode = $apply ? 'Removed' : 'Eligible';
                $io->out("$mode history migrations: $count");

                return self::CODE_SUCCESS;
            }
            if (!$args->getOption('apply')) {
                $eligible = (int)$db->execute('SELECT COUNT(*) FROM history_migrations WHERE ' . self::EXPIRED)
                    ->fetchColumn(0);
                $io->out("Eligible history migrations: $eligible");

                return self::CODE_SUCCESS;
            }
            for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
                $count = $db->execute(
                    'DELETE FROM history_migrations WHERE ' . self::EXPIRED
                    . ' ORDER BY id LIMIT ' . self::BATCH_SIZE,
                )->rowCount();
                $removed += $count;
                if ($count < self::BATCH_SIZE) {
                    break;
                }
            }
        } catch (Throwable) {
            $io->err("History migration purge failed. Committed deletions before failure: $removed");

            return self::CODE_ERROR;
        }
        $io->out("Removed history migrations: $removed");

        return self::CODE_SUCCESS;
    }

    /** @inheritDoc */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription('Purge expired guest history migration records in bounded batches.')
            ->addOption('apply', ['boolean' => true, 'help' => 'Delete eligible history migration records.']);
    }
}
