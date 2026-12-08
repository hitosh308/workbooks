<?php
declare(strict_types=1);

namespace App\Service\Operations;

use App\Service\Deletion\MemberAdmission;
use App\Service\Release\ReleaseMode;
use Cake\Database\Connection;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Exception\ServiceUnavailableException;
use Cake\Http\Exception\TooManyRequestsException;
use Cake\Utility\Security;
use Closure;

final class ContactIntake
{
    /**
     * The approved inbox writer must participate in this transaction and the withdrawal/restore boundary.
     * No inbox writer is configured until retention and erasure are approved.
     */
    public function __construct(private readonly Connection $db, private readonly ?Closure $record)
    {
    }

    /** Enqueue a content-free operator notice atomically with an accepted inquiry and its rolling limit. */
    public function accept(string $clientAddress, string $reply, string $kind, string $body): void
    {
        if (ReleaseMode::guarded()) {
            throw new NotFoundException();
        }
        if ($this->record === null || $clientAddress === '') {
            throw new ServiceUnavailableException('お問い合わせの受付は準備中です。');
        }
        $key = hash_hmac('sha256', 'contact:' . $clientAddress, Security::getSalt());
        MemberAdmission::run($this->db, function () use ($key, $reply, $kind, $body): void {
            // Serialize the first request as well as updates when the moving window starts empty.
            if ((int)$this->db->execute('SELECT GET_LOCK(?,2)', [$key])->fetchColumn(0) !== 1) {
                throw new ServiceUnavailableException('時間をおいてもう一度お試しください。');
            }
            try {
                $this->db->transactional(function () use ($key, $reply, $kind, $body): void {
                    $count = $this->db->execute(
                        "SELECT COALESCE(SUM(request_count),0) FROM rate_limit_counters
                        WHERE scope='CONTACT' AND subject_hash=UNHEX(?) AND expires_at>UTC_TIMESTAMP(6)",
                        [$key],
                    )->fetchColumn(0);
                    if ((int)$count >= 5) {
                        throw new TooManyRequestsException('お問い合わせは1時間に5件までです。');
                    }
                    ($this->record)($this->db, $reply, $kind, $body);
                    $this->db->execute("INSERT INTO rate_limit_counters
                        (scope,subject_hash,window_start,request_count,expires_at,created,modified)
                        VALUES ('CONTACT',UNHEX(?),UTC_TIMESTAMP(6),1,UTC_TIMESTAMP(6)+INTERVAL 1 HOUR,
                        UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))
                        ON DUPLICATE KEY UPDATE request_count=request_count+1,modified=UTC_TIMESTAMP(6)", [$key]);
                    $this->db->execute("INSERT INTO notification_outbox
                        (notification_type,payload,status,next_retry_at,created,modified)
                        VALUES ('CONTACT',JSON_OBJECT(),'PENDING',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
                });
            } finally {
                $this->db->execute('SELECT RELEASE_LOCK(?)', [$key]);
            }
        });
    }
}
