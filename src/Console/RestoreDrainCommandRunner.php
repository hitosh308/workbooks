<?php
declare(strict_types=1);

namespace App\Console;

use App\Command\IsolatedBackupsCommand;
use App\Command\PurgeGuestSessionsCommand;
use App\Service\Deletion\MemberAdmission;
use App\Service\Release\GuestAdmission;
use App\Service\Release\ReleaseMode;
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
        $release = ReleaseMode::guarded();
        if (!$release && (!MemberAdmission::drainRequired() || $command instanceof IsolatedBackupsCommand)) {
            return parent::runCommand($command, $argv, $io);
        }
        $entered = false;
        try {
            if ($release) {
                ReleaseMode::requireGuestFixture();
                if (!$command instanceof PurgeGuestSessionsCommand) {
                    throw new RuntimeException('Unclassified release command.');
                }
            }
            $db = ConnectionManager::get('default');
            if (!$db instanceof Connection) {
                throw new RuntimeException('Admission database unavailable');
            }

            $admit = function () use ($command, $argv, $io, &$entered): ?int {
                $entered = true;

                return parent::runCommand($command, $argv, $io);
            };

            return $release ? GuestAdmission::run($db, $admit) : MemberAdmission::drainBoundary($db, $admit);
        } catch (Throwable $error) {
            if ($entered) {
                throw $error;
            }
            $io->err('Restore admission unavailable.');

            return CommandInterface::CODE_ERROR;
        }
    }
}
