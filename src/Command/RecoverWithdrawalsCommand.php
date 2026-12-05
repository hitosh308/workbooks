<?php
declare(strict_types=1);

namespace App\Command;

use App\Service\Deletion\DeletionRecord;
use App\Service\Deletion\WithdrawalRecovery;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Throwable;

final class RecoverWithdrawalsCommand extends Command
{
    /** Inspect by default. The isolated operator uses the deployment's private OS account. */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $apply = (bool)$args->getOption('apply');
        try {
            $db = ConnectionManager::get('default');
            $root = getenv('WITHDRAWAL_ADMISSION_ROOT');
            $owner = is_string($root) ? fileowner($root) : false;
            if (
                PHP_SAPI !== 'cli' || !$db instanceof Connection || !function_exists('posix_geteuid')
                || $owner === false || $owner !== posix_geteuid()
            ) {
                return self::CODE_ERROR;
            }
            $filter = $args->getOption('target');
            $after = $args->getOption('after');
            foreach ([$filter, $after] as $uuid) {
                if (is_string($uuid)) {
                    DeletionRecord::validateUuid($uuid);
                }
            }
            $limit = filter_var($args->getOption('limit'), FILTER_VALIDATE_INT);
            if ($limit === false) {
                return self::CODE_ERROR;
            }
            $io->err('Withdrawal recovery audit: ' . gmdate(DATE_ATOM) . ' uid=' . $owner
                . ($apply ? ' apply' : ' inspect'));
            $results = (new WithdrawalRecovery())->run(
                $db,
                $limit,
                is_string($filter) ? $filter : null,
                $apply,
                is_string($after) ? $after : null,
                (bool)$args->getOption('cleanup-receipts'),
            );
            foreach ($results as $row) {
                $io->out(json_encode($row, JSON_THROW_ON_ERROR));
            }
            $io->err('Withdrawal recovery checked: ' . count($results));

            return self::CODE_SUCCESS;
        } catch (Throwable) {
            $io->err('Withdrawal recovery unavailable.');

            return self::CODE_ERROR;
        }
    }

    /** @inheritDoc */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->addOption('apply', ['boolean' => true, 'help' => 'Retry verified isolated withdrawals.'])
            ->addOption('cleanup-receipts', ['boolean' => true, 'help' => 'Inspect or clean completed receipts.'])
            ->addOption('target', ['help' => 'Operation or registration generation UUID.'])
            ->addOption('after', ['help' => 'Continue after this registration generation UUID.'])
            ->addOption('limit', ['default' => '25', 'help' => 'Maximum records to process, from 1 to 100.']);
    }
}
