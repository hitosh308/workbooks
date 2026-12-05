<?php
declare(strict_types=1);

namespace App\Command;

use App\Service\Deletion\IsolatedBackupMedia;
use App\Service\Deletion\MemberAdmission;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Throwable;

final class IsolatedBackupsCommand extends Command
{
    /** Dispatch an explicit operation against deployment-provisioned isolated state. */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $operation = $args->getArgument('operation');
        $id = $args->getArgument('id');
        $source = $args->getArgument('source');
        $boundary = $args->getOption('boundary');
        $approval = $args->getOption('approve');
        $fence = $args->getOption('fence');
        $arguments = match ($operation) {
            'acquire', 'erase', 'inspect-restore', 'open-restore' => $id !== null && $source === null,
            'copy', 'stage-restore', 'apply-restore' => $id !== null && $source !== null,
            'rotate-key', 'discard-previous-key', 'close-restore', 'compact-ledger' => $id === null && $source === null,
            default => false,
        };
        try {
            $db = ConnectionManager::get('default');
            if (
                !$arguments || !$db instanceof Connection
                || ($operation === 'stage-restore') !== is_string($boundary)
                || ($operation === 'open-restore'
                    ? (!is_string($approval) || !is_string($fence) || (string)(int)$fence !== $fence)
                    : ($approval !== null || $fence !== null))
            ) {
                return self::CODE_ERROR;
            }
            $media = new IsolatedBackupMedia($db);
            $result = match ($operation) {
                'acquire' => $media->acquire((string)$id),
                'copy' => $media->copy((string)$source, (string)$id),
                'stage-restore' => $media->stageRestore((string)$source, (string)$id, (string)$boundary),
                'apply-restore' => $media->applyRestore((string)$id, (string)$source),
                'inspect-restore' => $media->inspectRestore((string)$id),
                'open-restore' => $media->openRestore((string)$id, (int)$fence, (string)$approval),
                'erase' => $media->erase((string)$id),
                'compact-ledger' => $media->compactLedger(),
                'close-restore' => MemberAdmission::closeForRestore($db),
                default => $media->updateKeys($operation === 'rotate-key'),
            };
            if (in_array($operation, ['inspect-restore', 'compact-ledger'], true)) {
                $io->out(json_encode($result, JSON_THROW_ON_ERROR));
            } elseif ($operation === 'open-restore') {
                $io->out('OPEN confirmed in the independent witness.');
            }

            return self::CODE_SUCCESS;
        } catch (Throwable) {
            $io->err('Isolated backup or key operation unavailable. Check the fence and independent evidence.');

            return self::CODE_ERROR;
        }
    }

    /** @inheritDoc */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->addArgument('operation', [
                'required' => true,
                'choices' => [
                    'acquire', 'copy', 'stage-restore', 'apply-restore', 'inspect-restore', 'erase',
                    'rotate-key', 'discard-previous-key', 'close-restore', 'open-restore', 'compact-ledger',
                ],
            ])
            ->addArgument('id', ['help' => 'Media identifier or restore database asset identifier.'])
            ->addArgument('source', ['help' => 'Source media identifier or staged restore work identifier.'])
            ->addOption('boundary', ['help' => 'Expected acquisition boundary for restore staging.'])
            ->addOption('approve', ['help' => 'Explicitly approve the digest displayed by inspect-restore.'])
            ->addOption('fence', ['help' => 'Fence generation displayed by inspect-restore.']);
    }
}
