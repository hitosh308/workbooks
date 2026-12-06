<?php
declare(strict_types=1);

namespace App\Service\Operations;

use App\Service\Account\MemberAuthException;
use App\Service\Account\MemberAuthStatus;
use App\Service\Deletion\MemberAdmission;
use Cake\Database\Connection;
use Closure;
use Throwable;

final class ReportNotifications
{
    private int $afterId = 0;

    /** Share the restore admission writer. */
    public function __construct(private readonly Connection $db)
    {
    }

    /** Process an anonymous notice. The outbox contains no reply address, message or account reference. */
    public function nextContact(Closure $deliver): bool
    {
        return MemberAdmission::run($this->db, fn() => $this->db->transactional(function () use ($deliver): bool {
            $id = $this->db->execute("SELECT id FROM notification_outbox WHERE notification_type='CONTACT'
                AND status='PENDING' AND next_retry_at<=UTC_TIMESTAMP(6) ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED")
                ->fetchColumn(0);
            if ($id === false) {
                return false;
            }
            $this->send((int)$id, $deliver);

            return true;
        }));
    }

    /** Deliver one due report while holding publication, generation and row locks, in that order. */
    public function next(Closure $deliver): bool
    {
        return MemberAdmission::run($this->db, function () use ($deliver): bool {
            $from = " FROM notification_outbox o JOIN question_reports r ON r.id=JSON_EXTRACT(o.payload,'$.report_id')
                JOIN members m ON m.id=r.member_id WHERE o.notification_type='QUESTION_REPORT'
                AND o.status='PENDING' AND o.next_retry_at<=UTC_TIMESTAMP(6)";
            $job = $this->db->execute('SELECT o.id,m.incarnation_uuid' . $from .
                ' AND o.id>? ORDER BY o.id LIMIT 1', [$this->afterId])->fetch('assoc');
            if (!$job) {
                return false;
            }
            $this->afterId = (int)$job['id'];
            try {
                MemberAdmission::current()?->authorize($job['incarnation_uuid'], $this->db);
            } catch (MemberAuthException $error) {
                if ($error->status !== MemberAuthStatus::AccountDisabled) {
                    throw $error;
                }

                // Deletion owns this generation. Leave its row untouched and move to the next job.
                return true;
            }

            return $this->db->transactional(function () use ($deliver, $job, $from): bool {
                $report = $this->db->execute('SELECT r.id' . $from .
                    ' AND o.id=? AND m.incarnation_uuid=? FOR UPDATE', [$job['id'], $job['incarnation_uuid']])
                    ->fetchColumn(0);
                if ($report === false) {
                    return true;
                }
                $this->send((int)$job['id'], fn() => $deliver((int)$report));

                return true;
            });
        });
    }

    /** Reuse the same retry interval and acknowledgement for both kinds of notice. */
    private function send(int $id, Closure $deliver): void
    {
        try {
            $deliver();
        } catch (Throwable) {
            $this->db->execute('UPDATE notification_outbox SET retry_count=retry_count+1,
                next_retry_at=UTC_TIMESTAMP(6)+INTERVAL 5 MINUTE,modified=UTC_TIMESTAMP(6) WHERE id=?', [$id]);

            return;
        }
        $this->db->execute("UPDATE notification_outbox SET status='SENT',sent_at=UTC_TIMESTAMP(6),
            modified=UTC_TIMESTAMP(6) WHERE id=?", [$id]);
    }
}
