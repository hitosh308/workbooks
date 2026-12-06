<?php
declare(strict_types=1);

namespace App\Command;

use App\Service\Deletion\MemberAdmission;
use App\Service\Operations\ReportNotifications;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Mailer\Mailer;
use RuntimeException;
use Throwable;

final class ReportNotificationsCommand extends Command
{
    /** Process bounded batches through the normal restore-drained console entry point. */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $db = ConnectionManager::get('default');
        if (!$db instanceof Connection) {
            throw new RuntimeException('Operations database unavailable');
        }
        $worker = new ReportNotifications($db);
        try {
            MemberAdmission::run($db, fn() => $db->execute('DELETE FROM rate_limit_counters
                WHERE expires_at<=UTC_TIMESTAMP(6) ORDER BY expires_at LIMIT 1000'));
            $deliver = static function (?int $report = null): void {
                $recipient = getenv('OPERATIONS_NOTIFICATION_TO');
                $sender = getenv('OPERATIONS_NOTIFICATION_FROM');
                if (!filter_var($recipient, FILTER_VALIDATE_EMAIL) || !filter_var($sender, FILTER_VALIDATE_EMAIL)) {
                    throw new RuntimeException('Transport unavailable');
                }
                $subject = $report === null ? 'お問い合わせ' : '問題の誤り報告';
                $body = $report === null ? 'お問い合わせ窓口の新着を確認してください。'
                    : "報告番号 {$report} を管理画面で確認してください。";
                (new Mailer())->setFrom($sender)->setTo($recipient)->setSubject($subject)->deliver($body);
            };
            for ($i = 0; $i < 50; $i++) {
                if (!$worker->next($deliver) && !$worker->nextContact($deliver)) {
                    break;
                }
            }
        } catch (Throwable) {
            $io->err('通知処理を完了できませんでした。');

            return self::CODE_ERROR;
        }

        return self::CODE_SUCCESS;
    }
}
