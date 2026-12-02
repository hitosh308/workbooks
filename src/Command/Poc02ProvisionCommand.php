<?php
declare(strict_types=1);

namespace App\Command;

use App\Middleware\Poc02AccessMiddleware;
use App\Poc02\SessionKind;
use App\Poc02\SessionStorageError;
use App\Poc02\SessionStore;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;

final class Poc02ProvisionCommand extends Command
{
    /** Initialize the two fixture account namespaces before serving a new isolated PoC. */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        if (!Poc02AccessMiddleware::enabled()) {
            $io->err('POC-02 is disabled.');

            return self::CODE_ERROR;
        }
        try {
            SessionStore::forKind(SessionKind::Member)->provisionAccounts();
            SessionStore::forKind(SessionKind::Admin)->provisionAccounts();
        } catch (SessionStorageError) {
            $io->err('POC-02 account provisioning requires fresh, writable fixture directories.');

            return self::CODE_ERROR;
        }

        return self::CODE_SUCCESS;
    }
}
