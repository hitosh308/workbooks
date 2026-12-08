<?php
declare(strict_types=1);

namespace App\Service\Operations;

use App\Service\Account\MemberAuthentication;
use App\Service\Account\MemberSessions;
use App\Service\Practice\DuplicateConflict;
use App\Service\Practice\OperationContext;
use App\Service\Practice\Practice;
use App\Service\Question\ExplanationService;
use App\Service\Release\ReleaseMode;
use App\Service\SearchText;
use Cake\Database\Connection;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Exception\TooManyRequestsException;
use Cake\Http\Exception\UnprocessableContentException;

final class MemberSubmissions
{
    public const TYPES = ['ANSWER' => '正解', 'BODY' => '問題文', 'CHOICES' => '選択肢', 'EXPLANATION' => '解説',
        'OUTDATED' => '情報が古い', 'SOURCE' => '根拠', 'MEDIA' => '媒体', 'OTHER' => 'その他'];

    /** Use the authenticated request writer. */
    public function __construct(private readonly Connection $db)
    {
        ReleaseMode::requireMember();
        $db->getWriteDriver()->disableQueryLogging();
    }

    /**
     * @param array<string,mixed> $input Submitted identifiers.
     * @return array{exam:int,version:int}
     */
    public function question(array $input, bool $lock = false): array
    {
        $row = $this->db->execute("SELECT e.id AS exam,v.id AS version FROM exam_questions i
            JOIN exam_versions e ON e.id=i.exam_version_id JOIN certifications c ON c.id=e.certification_id
            JOIN questions q ON q.id=i.question_id AND q.certification_id=c.id
            JOIN question_versions v ON v.id=i.question_version_id AND v.question_id=q.id
            WHERE c.code=? AND e.code=? AND q.code=? AND v.version_no=? AND c.status='PUBLISHED'
            AND e.status='PUBLISHED' AND q.status='PUBLISHED' AND v.status='PUBLISHED' AND v.content_hidden=0
            AND v.score_invalidated_at IS NULL AND i.status IN ('ACTIVE','SUPERSEDED')"
            . ($lock ? ' FOR SHARE' : ''), OperationContext::target('question-reports', $input))->fetch('assoc');

        if (!$row || !(new ExplanationService($this->db))->ready([(int)$row['version']], $lock)) {
            throw new NotFoundException('報告対象を確認できません。');
        }

        return $row;
    }

    /** @param array<string,mixed> $input Submitted fields, checked under the member lock. */
    public function submit(string $kind, array $input, mixed $token, MemberAuthentication $auth, mixed $context): void
    {
        $member = $auth->requireMember();
        $generation = $auth->incarnationUuid;
        $operation = Practice::uuid($input['operation_id'] ?? null);
        $proof = new OperationContext($this->db);
        $target = OperationContext::target($kind, $input);
        $proof->authorize($context, $operation, ['member', (string)$member, $generation], $kind, $target);
        $report = $kind === 'question-reports';
        $type = $report ? ($input['report_type'] ?? null) : null;
        $description = self::field(array_key_exists('description', $input) ? $input['description'] : '', 1000);
        $name = $report ? '' : self::field($input['certification_name'] ?? '', 255);
        if (
            $report ? (!is_string($type) || !isset(self::TYPES[$type]) || ($type === 'OTHER' && $description === ''))
            : SearchText::normalize($name) === ''
        ) {
            throw new UnprocessableContentException('入力内容を確認してください。');
        }
        $description = $description === '' ? null : $description;
        $hash = hash('sha256', serialize([$kind, $target, $type, $name, $description]));
        $this->db->transactional(function () use (
            $member,
            $generation,
            $operation,
            $proof,
            $token,
            $report,
            $type,
            $name,
            $description,
            $input,
            $hash,
        ): void {
            $current = (new MemberSessions($this->db))->authenticate($token, lock: true, knownMember: $member);
            $current->requireMember();
            $proof->checkWrite($operation, $current->incarnationUuid);
            $question = $report ? $this->question($input, true) : null;
            $receipt = $this->db->execute('SELECT HEX(request_hash) FROM operation_receipts
                WHERE member_id=? AND operation_uuid=?', [$member, $operation])->fetchColumn(0);
            if ($receipt !== false) {
                if (!hash_equals($hash, strtolower($receipt))) {
                    throw new DuplicateConflict('同じ操作IDで異なる内容を送信できません。');
                }

                return;
            }
            $scope = $report ? 'QUESTION_REPORT' : 'CERTIFICATION_REQUEST';
            $interval = $report ? '1 HOUR' : '1 DAY';
            $limit = $report ? 10 : 5;
            $duplicate = $question !== null ? $this->db->execute(
                'SELECT id FROM question_reports WHERE member_id=?
                AND question_version_id=? AND report_type=? AND exam_version_id=? AND description <=> ?',
                [$member, $question['version'], $type, $question['exam'], $description],
            )
                : $this->db->execute(
                    'SELECT id FROM certification_requests WHERE member_id=? AND normalized_name=?',
                    [$member, SearchText::normalize($name)],
                );
            if ($duplicate->fetchColumn(0) !== false) {
                throw new DuplicateConflict('同じ内容は受付済みです。');
            }
            $used = $this->db->execute(
                'SELECT COALESCE(SUM(request_count),0) FROM rate_limit_counters
                WHERE scope=? AND subject_hash=UNHEX(SHA2(?,256)) AND expires_at>UTC_TIMESTAMP(6)',
                [$scope, $generation],
            )->fetchColumn(0);
            if ((int)$used >= $limit) {
                throw new TooManyRequestsException('時間をおいてお試しください。');
            }
            $this->db->execute(
                "INSERT INTO rate_limit_counters
                (scope,subject_hash,window_start,request_count,expires_at,created,modified)
                VALUES (?,UNHEX(SHA2(?,256)),UTC_TIMESTAMP(6),1,UTC_TIMESTAMP(6)+INTERVAL $interval,
                UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))
                ON DUPLICATE KEY UPDATE request_count=request_count+1,modified=UTC_TIMESTAMP(6)",
                [$scope, $generation],
            );
            if ($question !== null) {
                $this->db->execute(
                    "INSERT INTO question_reports
                    (member_id,exam_version_id,question_version_id,report_type,description,priority,status,
                    created,modified)
                    VALUES (?,?,?,?,?,'NORMAL','OPEN',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
                    [$member, $question['exam'], $question['version'], $type, $description],
                );
                $this->db->execute("INSERT INTO notification_outbox
                    (notification_type,payload,status,next_retry_at,created,modified) VALUES
                    ('QUESTION_REPORT',JSON_OBJECT('report_id',LAST_INSERT_ID()),'PENDING',UTC_TIMESTAMP(6),
                    UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
            } else {
                $this->db->execute(
                    'INSERT INTO certification_requests
                    (member_id,certification_name,normalized_name,description,created,modified)
                    VALUES (?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
                    [$member, $name, SearchText::normalize($name), $description],
                );
            }
            $this->db->execute(
                'INSERT INTO operation_receipts
                (member_id,operation_uuid,operation_type,request_hash,result_reference,expires_at,created,modified)
                VALUES (?,?,?,UNHEX(?),JSON_OBJECT(),UTC_TIMESTAMP(6)+INTERVAL 30 DAY,
                UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
                [$member, $operation, $scope, $hash],
            );
            $proof->checkDeadline();
        });
    }

    /** Validate length before trimming whitespace. */
    private static function field(mixed $value, int $max): string
    {
        if (!is_string($value) || mb_strlen($value) > $max) {
            throw new UnprocessableContentException('文字数を確認してください。');
        }

        return preg_replace('/^\s+|\s+$/u', '', $value) ?? throw new UnprocessableContentException('入力文字を確認してください。');
    }
}
