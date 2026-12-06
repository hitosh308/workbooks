<?php
declare(strict_types=1);

namespace App\Command;

use App\Service\Admin\AdminAuth;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Datasource\ConnectionManager;
use Throwable;

final class AdminOwnerCommand extends Command
{
    /** @inheritDoc */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription('初期OWNERの登録またはOWNERの緊急復旧。仮パスワードは一度だけ表示します。')
            ->addArgument('mode', ['required' => true, 'choices' => ['init', 'recover']])
            ->addArgument('login', ['required' => true]);
    }

    /** @inheritDoc */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        try {
            /** @var \Cake\Database\Connection $db */
            $db = ConnectionManager::get('default');
            $secret = (new AdminAuth($db))->provision(
                (string)$args->getArgument('mode'),
                (string)$args->getArgument('login'),
            );
            $io->out($secret);

            return self::CODE_SUCCESS;
        } catch (Throwable) {
            $io->err('OWNERの登録・復旧ができませんでした。');

            return self::CODE_ERROR;
        }
    }
}
