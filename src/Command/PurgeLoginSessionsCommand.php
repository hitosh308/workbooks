<?php
declare(strict_types=1);

namespace App\Command;

use App\Service\Account\LoginSessionFiles;
use App\Service\Deletion\MemberAdmission;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Throwable;

final class PurgeLoginSessionsCommand extends Command
{
    /** Purge proven expired and invalidated sessions in a provisioned isolated environment. */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        try {
            $db = ConnectionManager::get('default');
            if (!$db instanceof Connection || !MemberAdmission::isolatedDatabase($db) || !MemberAdmission::required()) {
                $io->err('Login session purge requires an admitted isolated environment.');

                return self::CODE_ERROR;
            }
            $result = MemberAdmission::run($db, fn(): string => LoginSessionFiles::purge(
                time(),
                flow: MemberAdmission::oauthFlowGeneration(),
            ));
            $io->out('Login session purge: ' . $result);

            return in_array($result, ['absent', 'erased'], true) ? self::CODE_SUCCESS : self::CODE_ERROR;
        } catch (Throwable) {
            $io->err('Login session purge outcome unknown.');

            return self::CODE_ERROR;
        }
    }
}
