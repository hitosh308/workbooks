<?php
declare(strict_types=1);

namespace App\Console;

use App\Command\IsolatedBackupsCommand;
use App\Service\Deletion\MemberAdmission;
use Cake\Console\CommandInterface;
use Cake\Console\CommandRunner;
use Cake\Console\ConsoleIo;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use RuntimeException;
use Throwable;

final class RestoreDrainCommandRunner extends CommandRunner
{
    /**
     * Drain normal console work; the isolated management command enforces its own fence.
     *
     * @param list<string> $argv Command arguments.
     */
    protected function runCommand(CommandInterface $command, array $argv, ConsoleIo $io): ?int
    {
        if (!MemberAdmission::drainRequired() || $command instanceof IsolatedBackupsCommand) {
            return parent::runCommand($command, $argv, $io);
        }
        $entered = false;
        try {
            $db = ConnectionManager::get('default');
            if (!$db instanceof Connection) {
                throw new RuntimeException('Admission database unavailable');
            }

            return MemberAdmission::drainBoundary($db, function () use ($command, $argv, $io, &$entered): ?int {
                $entered = true;

                return parent::runCommand($command, $argv, $io);
            });
        } catch (Throwable $error) {
            if ($entered) {
                throw $error;
            }
            $io->err('Restore admission unavailable.');

            return CommandInterface::CODE_ERROR;
        }
    }
}
