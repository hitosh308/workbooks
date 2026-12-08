<?php
declare(strict_types=1);

namespace App\Command;

use App\Service\Deletion\MemberAdmission;
use App\Service\Deletion\WithdrawalMaintenance;
use App\Service\Practice\OperationContext;
use App\Service\Release\ReleaseMode;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Datasource\ConnectionManager;
use Throwable;

final class PurgeOperationReceiptsCommand extends Command
{
    private const ELIGIBLE = 'expires_at <= UTC_TIMESTAMP(6) - INTERVAL 5 MINUTE';
    private const BATCH_SIZE = 250;
    private const MAX_BATCHES = 20;

    /** Dry-run by default; an operator explicitly enables physical expiry deletion after cutover. */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $removed = 0;
        try {
            $db = ConnectionManager::get('default');
            if (!$db instanceof Connection || !$db->getDriver() instanceof Mysql) {
                $io->err('Operation receipt purge requires MySQL.');

                return self::CODE_ERROR;
            }
            $guest = ReleaseMode::productionGuest();
            if (!$guest && MemberAdmission::required()) {
                $apply = (bool)$args->getOption('apply');
                if ($apply && getenv('OPERATION_RECEIPT_PURGE') !== '1') {
                    return self::CODE_ERROR;
                }
                (new OperationContext($db))->configuration();
                $count = (new WithdrawalMaintenance())->purge($db, false, $apply);
                $mode = $apply ? 'Removed' : 'Eligible';
                $io->out("$mode operation receipts: $count");

                return self::CODE_SUCCESS;
            }
            $scope = self::ELIGIBLE;
            if ($guest) {
                $scope .= ' AND admin_id IS NOT NULL AND member_id IS NULL'
                    . " AND BINARY operation_type IN ('content-import','review-import')";
            }
            if (!$args->getOption('apply')) {
                $eligible = (int)$db->execute('SELECT COUNT(*) FROM operation_receipts WHERE ' . $scope)
                    ->fetchColumn(0);
                $io->out("Eligible operation receipts: $eligible");

                return self::CODE_SUCCESS;
            }
            if (getenv('OPERATION_RECEIPT_PURGE') !== '1') {
                $io->err('Operation receipt purge is disabled.');

                return self::CODE_ERROR;
            }
            (new OperationContext($db))->configuration();
            for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
                $count = $db->transactional(static function (Connection $db) use ($scope): int {
                    $ids = array_column($db->execute(
                        'SELECT id FROM operation_receipts WHERE ' . $scope
                        . ' ORDER BY expires_at, id LIMIT ' . self::BATCH_SIZE . ' FOR UPDATE SKIP LOCKED',
                    )->fetchAll('num'), 0);
                    if ($ids === []) {
                        return 0;
                    }
                    $marks = implode(',', array_fill(0, count($ids), '?'));

                    return $db->execute(
                        "DELETE FROM operation_receipts WHERE id IN ($marks) AND " . $scope,
                        $ids,
                    )->rowCount();
                });
                $removed += $count;
                if ($count < self::BATCH_SIZE) {
                    break;
                }
            }
        } catch (Throwable) {
            $io->err("Operation receipt purge failed. Committed deletions before failure: $removed");

            return self::CODE_ERROR;
        }
        $io->out("Removed operation receipts: $removed");

        return self::CODE_SUCCESS;
    }

    /** @inheritDoc */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription('Purge expired operation receipts in bounded batches.')
            ->addOption('apply', ['boolean' => true, 'help' => 'Delete eligible receipts after cutover.']);
    }
}
