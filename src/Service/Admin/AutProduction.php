<?php
declare(strict_types=1);

namespace App\Service\Admin;

use App\Service\Content\Aut017Registration;
use App\Service\Content\Aut017Skill;
use App\Service\Content\AutQualityRule;
use App\Service\Content\Queue\Aut017Plan;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Drive\Aut017Jobs;
use App\Service\Drive\Aut017Package;
use Cake\Database\Connection;
use Cake\Utility\Text;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

final class AutProduction
{
    public const MAX_DAILY_LIMIT = 500;
    public const MAX_RESERVATION_DAYS = 31;
    public const DEFAULT_QUESTION_COUNT = 50;
    private const MAX_COUNT = 4_294_967_295;
    public const PAGE_SIZE = 20;
    private const RESERVATION_METADATA = "((JSON_LENGTH(j.issued_conditions)=1
        AND JSON_CONTAINS_PATH(j.issued_conditions,'one','$.preparation_error')=1)
        OR (COALESCE(j.issued_conditions->>'$.publication_kind','')='ad_hoc'
        AND JSON_LENGTH(JSON_REMOVE(j.issued_conditions,'$.preparation_error',
            '$.publication_kind','$.retry_source_uuid'))=0))";
    private const ISSUED = "(j.status NOT IN ('RESERVED','CANCELLED') OR j.issued_revision_id IS NOT NULL
        OR (j.issued_conditions IS NOT NULL AND NOT " . self::RESERVATION_METADATA . ")
        OR j.adopted_attempt_id IS NOT NULL
        OR j.registration_result_id IS NOT NULL OR EXISTS (SELECT 1 FROM aut_job_attempts t WHERE t.job_id=j.id))";
    private const OCCUPIED = "(j.status='RESERVED' OR " . self::ISSUED . ')';
    private const AD_HOC = "COALESCE(j.issued_conditions->>'$.publication_kind','')='ad_hoc'";
    private const HISTORY_VISIBLE = '(' . self::ISSUED . ' OR ' . self::AD_HOC . ')';
    private const EDITIONS = "SELECT e.id AS exam_id,e.code AS exam_code,e.name AS exam_name,e.status AS exam_status,
        c.id AS cert_id,c.code AS cert_code,c.name AS cert_name,c.status AS cert_status,
    p.id AS profile_id,p.enabled,r.revision_no AS active_revision_no,r.settings AS active_settings
        FROM exam_versions e INNER JOIN certifications c ON c.id=e.certification_id
        LEFT JOIN aut_profiles p ON p.exam_version_id=e.id
        LEFT JOIN aut_profile_revisions r ON r.id=p.active_revision_id AND r.profile_id=p.id
            AND r.approval_status='APPROVED'";
    private const JOB_SCOPE = 'FROM aut_jobs j INNER JOIN aut_profiles p ON p.id=j.profile_id
        INNER JOIN exam_versions e ON e.id=p.exam_version_id INNER JOIN certifications c ON c.id=e.certification_id';

    /** Use the same writer connection as the administrator authorization and audit transaction. */
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return array<string,mixed> */
    public function system(bool $lock = false): array
    {
        $row = $this->db->execute(
            'SELECT * FROM aut_system_settings WHERE id=1' . ($lock ? ' FOR UPDATE' : ''),
        )->fetch('assoc');
        if ($row === false) {
            throw new RuntimeException('AUT production system settings are missing.');
        }

        return $row;
    }

    /** Identify the earliest unresolved issuance before the given JST production date. */
    public function priorIssuingDay(string $date): ?string
    {
        $day = $this->db->execute(
            "SELECT scheduled_on FROM aut_jobs WHERE scheduled_on<? AND status='ISSUING'
             ORDER BY scheduled_on LIMIT 1",
            [$date],
        )->fetchColumn(0);

        return is_string($day) ? $day : null;
    }

    /** @return list<array<string,mixed>> */
    public function editions(?int $cert): array
    {
        return $this->rows(
            self::EDITIONS . ($cert === null ? '' : ' WHERE c.id=?') . ' ORDER BY c.name,c.id,e.name,e.id',
            $cert === null ? [] : [$cert],
        );
    }

    /**
     * @param list<int> $profiles Profile IDs on the current settings screen.
     * @return list<array<string,mixed>>
     */
    public function pending(array $profiles): array
    {
        if ($profiles === []) {
            return [];
        }
        $ids = self::placeholders($profiles);

        return $this->rows(
            "SELECT profile_id,revision_no,settings FROM aut_profile_revisions
             WHERE approval_status='PENDING' AND profile_id IN ($ids) ORDER BY revision_no DESC",
            $profiles,
        );
    }

    /**
     * @param array<string,mixed> $edition Edition and its active configuration.
     * @return list<string>
     */
    public static function preparationIssues(array $edition): array
    {
        $issues = [];
        if ($edition['active_revision_no'] === null) {
            $issues[] = '承認済みの有効な作問設定がありません。';
        }
        if (
            !in_array($edition['cert_status'], ['DRAFT', 'PUBLISHED'], true)
            || !in_array($edition['exam_status'], ['DRAFT', 'PUBLISHED'], true)
        ) {
            $issues[] = '資格・試験版の状態を確認してください。';
        }

        return $issues;
    }

    /**
     * @param array<string,mixed> $system Current system settings.
     * @param array<string,mixed> $edition Edition and its active configuration.
     */
    public static function reservable(array $system, array $edition): bool
    {
        return (bool)$system['enabled'] && (bool)$edition['enabled'] && self::preparationIssues($edition) === [];
    }

    /** @return list<array<string,mixed>> */
    public function capacity(string $from, string $to): array
    {
        return $this->rows(
            'SELECT j.scheduled_on,SUM(j.question_count) AS occupied,SUM(NOT ' . self::AD_HOC . ') AS booked
             FROM aut_jobs j
             WHERE j.scheduled_on BETWEEN ? AND ? AND ' . self::OCCUPIED . ' GROUP BY j.scheduled_on',
            [$from, $to],
        );
    }

    /** @return array<string,list<array<string,mixed>>> */
    public function reservations(int $page): array
    {
        $offset = ($page - 1) * self::PAGE_SIZE;
        $limit = self::PAGE_SIZE + 1;
        $groups = array_column($this->rows(
            'SELECT reservation_group_uuid FROM aut_jobs j WHERE NOT ' . self::AD_HOC . "
             GROUP BY reservation_group_uuid ORDER BY MAX(scheduled_on) DESC,MAX(id) DESC LIMIT $limit OFFSET $offset",
        ), 'reservation_group_uuid');
        if ($groups === []) {
            return [];
        }

        $ids = self::placeholders($groups);
        $rows = $this->rows(
            'SELECT j.*,c.name AS cert_name,e.name AS exam_name,' . self::ISSUED . ' AS issued '
            . self::JOB_SCOPE . " WHERE j.reservation_group_uuid IN ($ids) ORDER BY j.scheduled_on,j.id",
            $groups,
        );
        $byGroup = array_fill_keys($groups, []);
        foreach ($rows as $row) {
            $byGroup[$row['reservation_group_uuid']][] = $row;
        }

        return $byGroup;
    }

    /** @return list<array<string,mixed>> */
    public function history(int $page): array
    {
        $offset = ($page - 1) * self::PAGE_SIZE;
        $limit = self::PAGE_SIZE + 1;

        return $this->rows(
            "SELECT j.id,j.status,j.scheduled_on,j.question_count,j.issued_conditions,j.request_uuid,
                j.registration_result_id,r.result,
                e.name AS exam_name,c.name AS cert_name,r.status AS result_status,
                NULLIF(r.result->>'$.counts.registered','null') AS registered,
                NULLIF(r.result->>'$.counts.unproduced','null') AS unproduced,
                source.id AS retry_source_id,
                (SELECT child.id FROM aut_jobs child
                    WHERE child.scheduled_on=j.scheduled_on AND child.status<>'CANCELLED'
                        AND child.issued_conditions->>'$.retry_source_uuid'=j.request_uuid
                    ORDER BY child.id LIMIT 1) AS retry_job_id "
            . self::JOB_SCOPE . " LEFT JOIN aut_registration_results r ON r.id=j.registration_result_id
             LEFT JOIN aut_jobs source ON source.request_uuid=j.issued_conditions->>'$.retry_source_uuid'
             WHERE " . self::HISTORY_VISIBLE
            . " ORDER BY j.scheduled_on DESC,COALESCE(CAST(
                j.issued_conditions->>'$.publication_sequence' AS UNSIGNED),1) DESC,
                j.id DESC LIMIT $limit OFFSET $offset",
        );
    }

    /** @return array<string,mixed> */
    public function historyDetail(int $id): array
    {
        $row = $this->db->execute(
            'SELECT j.*,e.name AS exam_name,c.name AS cert_name,c.id AS cert_id,e.id AS exam_id,
                rev.revision_no AS issued_revision_no,r.status AS result_status,r.processed_at,r.result,
                source.id AS retry_source_id '
            . self::JOB_SCOPE . " LEFT JOIN aut_registration_results r ON r.id=j.registration_result_id
             LEFT JOIN aut_profile_revisions rev ON rev.id=j.issued_revision_id
             LEFT JOIN aut_jobs source ON source.request_uuid=j.issued_conditions->>'$.retry_source_uuid'
             WHERE j.id=? AND " . self::HISTORY_VISIBLE,
            [$id],
        )->fetch('assoc');
        if ($row === false) {
            throw new AdminDenied('実行履歴に該当する依頼がありません。', 404);
        }
        $row['attempts'] = $this->rows('SELECT * FROM aut_job_attempts WHERE job_id=? ORDER BY attempt_no', [$id]);
        $row['retries'] = $this->rows(
            "SELECT id,status FROM aut_jobs
             WHERE scheduled_on=? AND issued_conditions->>'$.retry_source_uuid'=? ORDER BY id",
            [$row['scheduled_on'], $row['request_uuid']],
        );

        return $row;
    }

    /** @return array<string,mixed>|null */
    public function historyByUuid(string $uuid): ?array
    {
        $id = $this->db->execute(
            'SELECT j.id FROM aut_jobs j WHERE j.request_uuid=? AND ' . self::HISTORY_VISIBLE,
            [$uuid],
        )->fetchColumn(0);

        return $id === false ? null : $this->historyDetail((int)$id);
    }

    /**
     * Use the same immutable receipt and registration count for the preview and the writer.
     *
     * @param array<string,mixed> $job Issued job with its linked receipt JSON (if present).
     */
    public static function adHocRetryCount(array $job): ?int
    {
        if (
            !self::retryable($job['status'])
            || !in_array(
                Aut017Jobs::conditions($job)['format'] ?? null,
                [Aut017Package::DAY, Aut017Package::SINGLE],
                true,
            )
        ) {
            return null;
        }
        $requested = (int)$job['question_count'];
        if ($job['status'] === 'ABANDONED' && $job['registration_result_id'] === null) {
            return $requested > 0 ? $requested : null;
        }
        $result = is_string($job['result']) ? QueueDocument::decode($job['result']) : [];
        $registered = $result['counts']['registered'] ?? null;
        if (
            ($result['aut017'] ?? null) !== Aut017Registration::FORMAT
            || ($result['request_id'] ?? null) !== $job['request_uuid']
            || ($result['job_state'] ?? null) !== $job['status']
            || ($result['counts']['requested'] ?? null) !== $requested
            || !is_array($result['registered'] ?? null) || count($result['registered']) !== $registered
            || $registered < 0 || $registered >= $requested
        ) {
            return null;
        }

        return $requested - $registered;
    }

    /**
     * Write under the existing OWNER transaction and a singleton lock shared by scheduling and configuration writers.
     *
     * @param array<string,mixed> $input Submitted form.
     * @return array{id:int,context:array<string,mixed>,reason?:string}
     */
    public function apply(string $operation, array $input, int $actor = 0): array
    {
        $system = $this->system(lock: true);

        return match ($operation) {
            'reserve', 'retry' => $this->reserve($system, $input, $operation === 'retry'),
            'change', 'cancel' => $this->change($system, $input, $operation === 'cancel'),
            'enable', 'disable' => $this->toggleEdition($input, $operation === 'enable'),
            'stop', 'resume', 'limit' => $this->changeSystem($system, $input, $operation),
            'skill' => $this->changeSkill($system, $input),
            'hold', 'release', 'close' => $this->changeExecution($operation, $input, $actor),
            default => throw new AdminDenied('対象の操作が見つかりません。', 404),
        };
    }

    /**
     * @param array<string,mixed> $system Locked settings.
     * @param array<string,mixed> $input Submitted form.
     * @return array{id:int,context:array<string,mixed>}
     */
    private function changeSkill(array $system, array $input): array
    {
        $sha = Aut017Skill::deployed();
        if ($sha === null || ($input['deployment'] ?? null) !== $sha) {
            throw new AdminDenied('画面を再読み込みし、現在の配備済みコミットを確認してください。', 409);
        }
        self::expect($input['expected'] ?? null, (string)$system['skill_version']);
        $values = ['skill_version' => $sha, 'quality_rule_version' => AutQualityRule::BATCH];
        $this->db->update('aut_system_settings', $values, ['id' => 1]);

        return ['id' => 1, 'context' => $values + [
            'previous_skill' => $system['skill_version'], 'previous_rule' => $system['quality_rule_version'],
        ]];
    }

    /**
     * @param array<string,mixed> $input Submitted form.
     * @return array{id:int,context:array<string,mixed>,reason:string}
     */
    private function changeExecution(string $operation, array $input, int $actor): array
    {
        $id = self::positive($input['job'] ?? null);
        $job = $this->job($id);
        $conditions = Aut017Jobs::conditions($job);
        $reason = $input['reason'] ?? null;
        if (
            !is_string($reason) || trim($reason) === '' || mb_strlen($reason) > 255
            || preg_match('/[\x00-\x1F\x7F]/', $reason)
        ) {
            throw new AdminDenied('理由を1〜255文字で入力してください。', 422);
        }
        $reason = trim($reason);
        $event = ['actor' => $actor, 'at' => Aut017Jobs::utcTimestamp(), 'reason' => $reason];
        if ($operation === 'close') {
            $ids = $this->closeExecution($job, $conditions, $event);
        } else {
            $held = self::publicationHeld($conditions);
            if (
                $job['registration_result_id'] === null
                || !in_array($job['status'], ['COMPLETED', 'PARTIALLY_COMPLETED'], true)
                || $held === ($operation === 'hold')
            ) {
                throw new AdminDenied('依頼の登録結果と現在の公開保留状態を確認してください。', 409);
            }
            $conditions['publication_hold'] = $event + ['active' => $operation === 'hold'];
            (new Aut017Jobs($this->db))->save($id, $conditions);
            $ids = [$id];
        }

        return ['id' => $id, 'reason' => $reason, 'context' => ['jobs' => $ids, 'at' => $event['at']]];
    }

    /**
     * @param array<string,mixed> $job Locked execution.
     * @param array<string,mixed> $conditions Issue and recovery record.
     * @param array<string,mixed> $event OWNER disposition.
     * @return list<int>
     */
    private function closeExecution(array $job, array $conditions, array $event): array
    {
        if (
            $job['scheduled_on'] >= self::today()->format('Y-m-d')
            || !in_array($job['status'], ['ISSUING', 'ISSUED', 'RECEIPT_PENDING'], true)
            || $job['registration_result_id'] !== null || $job['adopted_attempt_id'] !== null
        ) {
            throw new AdminDenied('過去日の未確定依頼を確認してください。', 409);
        }
        $jobs = new Aut017Jobs($this->db);
        $members = [$job];
        if ($job['status'] === 'ISSUING') {
            $day = $conditions['day_sha256'] ?? null;
            if (!is_string($day)) {
                throw new AdminDenied('日別の発行原本を確認してください。', 409);
            }
            $members = array_values(array_filter(
                $jobs->day($job['scheduled_on']),
                static fn(array $row): bool => (Aut017Jobs::conditions($row)['day_sha256'] ?? null) === $day,
            ));
        }
        $ids = [];
        foreach ($members as $member) {
            $fixed = Aut017Jobs::conditions($member);
            if (
                $member['status'] !== $job['status'] || !in_array(
                    $fixed['recovery_check']['state'] ?? null,
                    ['ABSENT', 'UNCONFIRMED'],
                    true,
                )
            ) {
                throw new AdminDenied('受信バッチによる原本とDriveの照合結果を確認してください。', 409);
            }
            $id = (int)$member['id'];
            $fixed['closed'] = $event + ['check' => $fixed['recovery_check']];
            $jobs->save($id, $fixed, ['status' => 'ABANDONED']);
            $ids[] = $id;
        }

        return $ids;
    }

    /** @param array<string,mixed> $conditions Issue and operation record. */
    public static function publicationHeld(array $conditions): bool
    {
        return ($conditions['publication_hold']['active'] ?? false) === true;
    }

    /**
     * Reserve one explicitly selected request. The caller holds the singleton row lock.
     *
     * @param array<string,mixed> $system Locked settings row.
     */
    public function reserveAdHoc(
        array $system,
        string $date,
        string $request,
        ?int $profile,
        ?int $count,
        ?string $source,
    ): void {
        $conditions = ['publication_kind' => Aut017Jobs::AD_HOC];
        if ($source !== null) {
            $original = $this->db->execute(
                'SELECT j.*,r.result FROM aut_jobs j
                    LEFT JOIN aut_registration_results r ON r.id=j.registration_result_id
                    WHERE j.request_uuid=? FOR UPDATE',
                [$source],
            )->fetch('assoc');
            QueueDocument::check($original !== false && $original['scheduled_on'] === $date, 'aut017_retry_source');
            $count = self::adHocRetryCount($original);
            QueueDocument::check($count !== null, 'aut017_retry_source');
            $duplicate = $this->db->execute(
                "SELECT 1 FROM aut_jobs WHERE scheduled_on=? AND status<>'CANCELLED'
                    AND issued_conditions->>'$.retry_source_uuid'=? LIMIT 1",
                [$date, $source],
            )->fetchColumn(0);
            QueueDocument::check($duplicate === false, 'aut017_retry_exists');
            $profile = (int)$original['profile_id'];
            $conditions['retry_source_uuid'] = $source;
        }
        QueueDocument::check($profile !== null && $profile > 0 && $count !== null && $count > 0, 'aut017_request');
        $day = new DateTimeImmutable($date, new DateTimeZone('Asia/Tokyo'));
        $this->validateCapacity([$day, $day], $count, (int)$system['daily_question_limit'], additional: true);
        $this->requireReady($system, $profile, $count);
        $this->db->insert('aut_jobs', [
            'request_uuid' => $request, 'reservation_group_uuid' => $request, 'profile_id' => $profile,
            'scheduled_on' => $date, 'question_count' => $count, 'status' => 'RESERVED',
            'issued_conditions' => json_encode($conditions, JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * @param array<string,mixed> $system Locked settings row.
     * @param array<string,mixed> $input Submitted form.
     * @return array{id:int,context:array<string,mixed>}
     */
    private function reserve(array $system, array $input, bool $retry): array
    {
        $range = self::range($input['from'] ?? null, $input['to'] ?? null);
        $count = self::positive($input['count'] ?? null, self::MAX_COUNT);
        $source = $retry ? $this->job(self::positive($input['job'] ?? null)) : null;
        if ($source !== null && (!(bool)$source['issued'] || !self::retryable($source['status']))) {
            throw new AdminDenied('失敗・一部完了した依頼のみ再予約できます。', 409);
        }
        $profile = $source === null ? self::positive($input['profile'] ?? null) : (int)$source['profile_id'];
        $uuid = $input['reservation'] ?? null;
        if (!is_string($uuid) || !preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $uuid)) {
            throw new AdminDenied('予約フォームを開き直してください。', 422);
        }
        if (
            $this->db->execute(
                'SELECT id FROM aut_jobs WHERE request_uuid=? FOR UPDATE',
                [$uuid],
            )->fetchColumn(0) !== false
        ) {
            throw new AdminDenied('この予約フォームは送信済みです。', 409);
        }
        $this->validateCapacity($range, $count, (int)$system['daily_question_limit']);
        $this->requireReady($system, $profile, $count);
        $id = null;
        foreach (self::dates(...$range) as $date) {
            $saved = $this->db->insert('aut_jobs', [
                'request_uuid' => $id === null ? $uuid : Text::uuid(),
                'reservation_group_uuid' => $uuid,
                'profile_id' => $profile,
                'scheduled_on' => $date,
                'question_count' => $count,
                'status' => 'RESERVED',
            ]);
            $id ??= (int)$saved->lastInsertId();
        }

        return ['id' => $id ?? throw new RuntimeException('Missing reservation dates.'), 'context' => [
            'group' => $uuid, 'profile_id' => $profile, 'from' => $range[0]->format('Y-m-d'),
            'to' => $range[1]->format('Y-m-d'), 'question_count' => $count, 'source_job_id' => $source['id'] ?? null,
        ]];
    }

    /**
     * @param array<string,mixed> $system Locked settings row.
     * @param array<string,mixed> $input Submitted form.
     * @return array{id:int,context:array<string,mixed>}
     */
    private function change(array $system, array $input, bool $cancel): array
    {
        $id = self::positive($input['job'] ?? null);
        $row = $this->job($id);
        if ($row['status'] !== 'RESERVED' || (bool)$row['issued']) {
            throw new AdminDenied('未発行の予約のみ変更・取消できます。', 409);
        }
        self::expect($input['expected'] ?? null, self::reservationVersion($row));
        $oldDate = $row['scheduled_on'];
        $oldCount = (int)$row['question_count'];
        $context = [
            'group' => $row['reservation_group_uuid'], 'previous_date' => $oldDate, 'previous_count' => $oldCount,
        ];
        $conditions = Aut017Jobs::conditions($row);
        $adHoc = ($conditions['publication_kind'] ?? null) === Aut017Jobs::AD_HOC;
        if ($cancel) {
            $metadata = $adHoc ? json_encode(
                array_diff_key($conditions, ['preparation_error' => true]),
                JSON_THROW_ON_ERROR,
            ) : null;
            $this->db->update('aut_jobs', ['status' => 'CANCELLED', 'issued_conditions' => $metadata], ['id' => $id]);

            return compact('id', 'context');
        }
        if ($adHoc) {
            throw new AdminDenied('随時依頼は取消後に新しいUUIDで作成してください。', 409);
        }
        $range = self::range($input['date'] ?? null, null);
        $date = $range[0]->format('Y-m-d');
        $count = self::positive($input['count'] ?? null, self::MAX_COUNT);
        if ($date === $oldDate && $count === $oldCount) {
            throw new AdminDenied('予約内容が同じです。', 409);
        }
        $profile = (int)$row['profile_id'];
        $this->validateCapacity($range, $count, (int)$system['daily_question_limit'], $id);
        $this->requireReady($system, $profile, $count);
        $this->db->update('aut_jobs', [
            'scheduled_on' => $date, 'question_count' => $count, 'issued_conditions' => null,
        ], ['id' => $id]);
        $context += ['scheduled_on' => $date, 'question_count' => $count];

        return compact('id', 'context');
    }

    /** @param array<string,mixed> $row Current reservation row. */
    public static function reservationVersion(array $row): string
    {
        return hash('sha256', implode(':', [$row['request_uuid'], $row['scheduled_on'], $row['question_count']]));
    }

    /** @return array<string,mixed> */
    private function job(int $id): array
    {
        $row = $this->db->execute(
            'SELECT j.*,' . self::ISSUED . ' AS issued FROM aut_jobs j WHERE j.id=? FOR UPDATE',
            [$id],
        )->fetch('assoc');
        if ($row === false) {
            throw new AdminDenied('対象の依頼が見つかりません。', 404);
        }

        return $row;
    }

    /** @return array<string,mixed> */
    private function edition(int $profile): array
    {
        $row = $this->db->execute(self::EDITIONS . ' WHERE p.id=? FOR UPDATE', [$profile])->fetch('assoc');
        if ($row === false) {
            throw new AdminDenied('資格・試験版の作問設定が準備されていません。', 409);
        }

        return $row;
    }

    /** @param array<string,mixed> $system Locked settings row. */
    private function requireReady(array $system, int $profile, int $count): void
    {
        if (!(bool)$system['enabled']) {
            throw new AdminDenied('システム全体の自動作問が停止中です。', 409);
        }
        $edition = $this->edition($profile);
        $issues = self::preparationIssues($edition);
        if ($issues !== []) {
            throw new AdminDenied(implode(' ', $issues), 409);
        }
        if (!(bool)$edition['enabled']) {
            throw new AdminDenied('この試験版の自動作問は無効です。', 409);
        }
        $settings = json_decode($edition['active_settings'], true, 64, JSON_THROW_ON_ERROR);
        $problem = Aut017Plan::reservationError($count, $settings);
        if ($problem !== null) {
            throw new AdminDenied(Aut017Plan::reservationMessage($problem), 422);
        }
    }

    /** @param array{\DateTimeImmutable,\DateTimeImmutable} $range Inclusive JST dates. */
    private function validateCapacity(
        array $range,
        int $count,
        int $limit,
        int $exclude = 0,
        bool $additional = false,
    ): void {
        [$from, $to] = array_map(static fn(DateTimeImmutable $date): string => $date->format('Y-m-d'), $range);
        QueueDocument::check(!$additional || ($limit >= 1 && $limit <= self::MAX_DAILY_LIMIT), 'aut017_limit');
        QueueDocument::check(!$additional || $count <= $limit, 'aut017_limit');
        $usage = [];
        $duplicates = [];
        foreach (
            $this->rows(
                'SELECT j.scheduled_on,j.question_count,(' . self::AD_HOC . ') AS ad_hoc FROM aut_jobs j
             WHERE j.scheduled_on BETWEEN ? AND ? AND j.id<>? AND ' . self::OCCUPIED . '
             ORDER BY j.scheduled_on,j.id FOR UPDATE',
                [$from, $to, $exclude],
            ) as $row
        ) {
            $date = $row['scheduled_on'];
            $usage[$date] = ($usage[$date] ?? 0) + (int)$row['question_count'];
            if (!$additional && !(bool)$row['ad_hoc']) {
                $duplicates[$date] = true;
            }
        }
        $errors = [];
        if ($count > $limit) {
            $dates = $from === $to ? $from : "{$from}〜{$to}";
            $errors[] = "{$dates}：依頼数が日次上限（{$limit}問）を超えています。";
        }
        foreach ($usage as $date => $occupied) {
            if (isset($duplicates[$date])) {
                $errors[] = "{$date}はすでに通常予約があります。別の日を選択するか、既存の予約を変更してください。";
                continue;
            }
            if ($count <= $limit && $limit - $occupied < $count) {
                QueueDocument::check(!$additional, 'aut017_limit');
                $remaining = max(0, $limit - $occupied);
                $errors[] = "{$date}：残り{$remaining}問のため{$count}問を予約できません。";
            }
        }
        if ($errors !== []) {
            throw new AdminDenied(implode("\n", $errors), 409);
        }
    }

    /**
     * @param array<string,mixed> $input Submitted form.
     * @return array{id:int,context:array<string,mixed>}
     */
    private function toggleEdition(array $input, bool $enabled): array
    {
        $id = self::positive($input['profile'] ?? null);
        $edition = $this->edition($id);
        self::expect($input['expected'] ?? null, (string)$edition['enabled']);
        if ((bool)$edition['enabled'] === $enabled) {
            throw new AdminDenied('試験版の作問設定は既に同じ状態です。', 409);
        }
        $issues = self::preparationIssues($edition);
        if ($enabled && $issues !== []) {
            throw new AdminDenied(implode(' ', $issues), 409);
        }
        $this->db->update('aut_profiles', ['enabled' => (int)$enabled], ['id' => $id]);

        return ['id' => $id, 'context' => ['exam_version_id' => $edition['exam_id'], 'enabled' => $enabled]];
    }

    /**
     * @param array<string,mixed> $system Locked settings row.
     * @param array<string,mixed> $input Submitted form.
     * @param 'stop'|'resume'|'limit' $operation The system setting being changed.
     * @return array{id:int,context:array<string,mixed>}
     */
    private function changeSystem(array $system, array $input, string $operation): array
    {
        $field = $operation === 'limit' ? 'daily_question_limit' : 'enabled';
        $current = (int)$system[$field];
        $value = match ($operation) {
            'limit' => self::positive(
                $input['limit'] ?? null,
                self::MAX_DAILY_LIMIT,
                sprintf('日次制作上限は1〜%d問の整数を指定してください。', self::MAX_DAILY_LIMIT),
            ),
            'resume' => 1,
            'stop' => 0,
        };
        self::expect($input['expected'] ?? null, (string)$current);
        if ($value === $current) {
            throw new AdminDenied('設定は既に同じ値です。', 409);
        }
        if ($field === 'daily_question_limit' && $value < $current) {
            $usage = $this->rows(
                'SELECT j.scheduled_on,j.question_count FROM aut_jobs j WHERE j.scheduled_on>=?
                  AND ' . self::OCCUPIED . ' ORDER BY j.scheduled_on,j.id FOR UPDATE',
                [self::today()->format('Y-m-d')],
            );
            $totals = [];
            foreach ($usage as $row) {
                $date = $row['scheduled_on'];
                $totals[$date] = ($totals[$date] ?? 0) + (int)$row['question_count'];
            }
            foreach ($totals as $date => $occupied) {
                if ($occupied > $value) {
                    throw new AdminDenied("{$date}：予約・発行済みの{$occupied}問を下回る上限には変更できません。", 409);
                }
            }
        }
        $this->db->update('aut_system_settings', [$field => $value], ['id' => 1]);

        return ['id' => 1, 'context' => ['field' => $field, 'previous' => $current, 'value' => $value]];
    }

    /** The original execution state remains unchanged when a new reservation is created. */
    public static function retryable(string $status): bool
    {
        return in_array($status, ['FAILED', 'PARTIAL', 'PARTIALLY_COMPLETED', 'COMPLETED_ZERO', 'ABANDONED'], true);
    }

    /** @return array{\DateTimeImmutable,\DateTimeImmutable} */
    public static function range(mixed $start, mixed $end): array
    {
        $from = self::date($start);
        $to = $end === null || $end === '' ? $from : self::date($end);
        if ($to < $from) {
            throw new AdminDenied('終了日は開始日以降を指定してください。', 422);
        }
        if ($from <= self::today()) {
            throw new AdminDenied('制作日は日本時間の翌日以降を指定してください。', 422);
        }

        if ($from->diff($to)->days >= self::MAX_RESERVATION_DAYS) {
            throw new AdminDenied(
                sprintf('予約期間は開始日・終了日を含めて最大%d日間です。', self::MAX_RESERVATION_DAYS),
                422,
            );
        }

        return [$from, $to];
    }

    /** @return \Generator<int,string> */
    public static function dates(DateTimeImmutable $from, DateTimeImmutable $to): iterable
    {
        for ($date = $from; $date <= $to; $date = $date->modify('+1 day')) {
            yield $date->format('Y-m-d');
        }
    }

    /** Read the calendar used for reservations, independent of the database session timezone. */
    public static function today(): DateTimeImmutable
    {
        return new DateTimeImmutable('today', new DateTimeZone('Asia/Tokyo'));
    }

    /** Validate integer form values without coercing malformed or overflowing inputs. */
    public static function positive(
        mixed $value,
        int $max = PHP_INT_MAX,
        string $message = '有効な対象と正の整数を指定してください。',
    ): int {
        if (!is_string($value) && !is_int($value)) {
            throw new AdminDenied($message, 422);
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
        if ($number === false) {
            throw new AdminDenied($message, 422);
        }

        return $number;
    }

    /** Parse a real, four-digit MySQL calendar date. */
    private static function date(mixed $value): DateTimeImmutable
    {
        if (is_string($value) && preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $value)) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Asia/Tokyo'));
            if ($date !== false && $date->format('Y-m-d') === $value) {
                return $date;
            }
        }

        throw new AdminDenied('有効な制作日を指定してください。', 422);
    }

    /** Reject writes based on a stale form. */
    private static function expect(mixed $expected, string $current): void
    {
        if (!is_string($expected) || !hash_equals($current, $expected)) {
            throw new AdminDenied('表示後に内容が変更されました。最新の内容を確認してください。', 409);
        }
    }

    /** @param array<mixed> $values Bound parameters. */
    private static function placeholders(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    /**
     * @param list<int|string> $params Bound parameters.
     * @return list<array<string,mixed>>
     */
    private function rows(string $sql, array $params = []): array
    {
        return array_values($this->db->execute($sql, $params)->fetchAll('assoc'));
    }
}
