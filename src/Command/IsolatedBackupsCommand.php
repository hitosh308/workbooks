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
        $arguments = match ($operation) {
            'acquire', 'erase', 'inspect-restore' => $id !== null && $source === null,
            'copy', 'stage-restore', 'apply-restore' => $id !== null && $source !== null,
            'rotate-key', 'discard-previous-key', 'close-restore' => $id === null && $source === null,
            default => false,
        };
        try {
            $db = ConnectionManager::get('default');
            if (
                !$arguments || !$db instanceof Connection
                || ($operation === 'stage-restore') !== is_string($boundary)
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
                'erase' => $media->erase((string)$id),
                'close-restore' => MemberAdmission::closeForRestore($db),
                default => $media->updateKeys($operation === 'rotate-key'),
            };
            if ($operation === 'inspect-restore') {
                $io->out(json_encode($result, JSON_THROW_ON_ERROR));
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
                    'rotate-key', 'discard-previous-key', 'close-restore',
                ],
            ])
            ->addArgument('id', ['help' => 'Media identifier or restore database asset identifier.'])
            ->addArgument('source', ['help' => 'Source media identifier or staged restore work identifier.'])
            ->addOption('boundary', ['help' => 'Expected acquisition boundary for restore staging.']);
    }
}
