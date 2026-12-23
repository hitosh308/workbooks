<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Service\Admin\AdminDenied;
use App\Service\Admin\AutProduction;
use App\Service\Admin\CatalogImportInputError;
use App\Service\Admin\CatalogImportMaster;
use App\Service\Admin\CatalogImportPlan;
use App\Service\Content\AutQualityRule;
use App\Service\Content\Queue\Aut017Plan;
use App\Service\Content\Queue\QueueDocument;
use Cake\Database\Connection;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;

/** DB operations run with the same singleton lock used by the admin reservation and approval writers. */
final readonly class Aut017Jobs
{
    public const NIGHTLY = 'nightly';
    public const AD_HOC = 'ad_hoc';
    public const SEQUENCE_SQL = "COALESCE(CAST(issued_conditions->>'$.publication_sequence' AS UNSIGNED),1)";

    /** @param array<string,mixed> $conditions Fixed issue record. */
    public static function publicationSequence(array $conditions): int
    {
        return $conditions['publication_sequence'] ?? 1;
    }

    /** Bind to the validated environment database. */
    public function __construct(private Connection $db)
    {
    }

    /**
     * Count all normal reservations that consume the slot, including terminal executions.
     *
     * @param list<array<string,mixed>> $rows Non-cancelled reservations on this JST day.
     */
    public static function requireSingleReservation(array $rows, ?string $request): void
    {
        $normal = array_filter(
            $rows,
            static fn(array $row): bool => (self::conditions($row)['publication_kind'] ?? null) !== self::AD_HOC,
        );
        if ($request === null) {
            QueueDocument::check(count($normal) <= 1, 'aut017_duplicate');

            return;
        }
        foreach ($normal as $row) {
            QueueDocument::check(!self::unissued($row), 'aut017_normal_reserved');
        }
    }

    /** @return array<string,mixed> */
    public function system(): array
    {
        return (new AutProduction($this->db))->system(lock: true);
    }

    /** @return array<string,mixed>|null */
    public function latestPublication(string $date, bool $legacyOnly = false): ?array
    {
        return $this->db->execute(
            "SELECT status,scheduled_on,request_uuid,issued_conditions FROM aut_jobs WHERE scheduled_on<=?
             AND JSON_CONTAINS_PATH(issued_conditions,'one','$.publication')=1 "
                . ($legacyOnly ? "AND issued_conditions->>'$.format'=? " : '')
                . 'ORDER BY scheduled_on DESC,' . self::SEQUENCE_SQL . ' DESC,id LIMIT 1',
            $legacyOnly ? [$date, Aut017Package::DAY] : [$date],
        )->fetch('assoc') ?: null;
    }

    /** @return list<array<string,mixed>> */
    public function day(string $date): array
    {
        return array_values($this->db->execute(
            "SELECT j.*,p.enabled,e.id AS exam_id,e.code AS exam_code,e.status AS exam_status,
                c.code AS cert_code,c.status AS cert_status,r.id AS revision_id,r.revision_no AS active_revision_no,
                LOWER(HEX(r.settings_hash)) AS settings_hash,r.settings,
                EXISTS (SELECT 1 FROM aut_job_attempts t WHERE t.job_id=j.id) AS has_attempts
             FROM aut_jobs j JOIN aut_profiles p ON p.id=j.profile_id
             JOIN exam_versions e ON e.id=p.exam_version_id JOIN certifications c ON c.id=e.certification_id
             LEFT JOIN aut_profile_revisions r ON r.id=p.active_revision_id AND r.profile_id=p.id
                AND r.approval_status='APPROVED'
             WHERE j.scheduled_on=? AND j.status<>'CANCELLED'
             ORDER BY BINARY c.code,BINARY e.code,j.id FOR UPDATE",
            [$date],
        )->fetchAll('assoc'));
    }

    /**
     * Keep a reason on each unissued reservation while continuing to check other editions.
     *
     * @param list<array<string,mixed>> $rows Day's rows under the singleton lock.
     * @param array<string,mixed> $system Locked configuration.
     * @param string|null $request Explicit ad-hoc request UUID.
     * @return array{eligible:list<array<string,mixed>>,rejected:int}
     */
    public function candidates(array $rows, array $system, ?string $deployed, ?string $request = null): array
    {
        $eligible = [];
        $rejected = 0;
        $remaining = (int)$system['daily_question_limit'];
        $edition = [];
        foreach ($rows as $row) {
            $adHoc = (self::conditions($row)['publication_kind'] ?? null) === self::AD_HOC;
            if (!self::unissued($row) || ($request === null ? $adHoc : $row['request_uuid'] !== $request)) {
                $remaining -= (int)$row['question_count'];
            }
            if (!self::unissued($row) && !$adHoc) {
                $edition[(int)$row['profile_id']] = true;
            }
        }
        foreach ($rows as $row) {
            $adHoc = (self::conditions($row)['publication_kind'] ?? null) === self::AD_HOC;
            if (!self::unissued($row) || ($request === null ? $adHoc : $row['request_uuid'] !== $request)) {
                continue;
            }
            $count = (int)$row['question_count'];
            $profile = (int)$row['profile_id'];
            $reason = match (true) {
                !(bool)$system['enabled'] => 'aut017_stopped',
                !AutQualityRule::validSkillCommit($system['skill_version'])
                    || $system['skill_version'] !== $deployed => 'aut017_skill',
                $system['quality_rule_version'] !== AutQualityRule::BATCH => 'aut017_quality',
                !(bool)$row['enabled'] => 'aut017_edition_disabled',
                AutProduction::preparationIssues($row) !== [] => 'aut017_settings',
                $request === null && isset($edition[$profile]) => 'aut017_duplicate',
                $count < 1 || $count > $remaining
                    || (int)$system['daily_question_limit'] > AutProduction::MAX_DAILY_LIMIT => 'aut017_limit',
                default => null,
            };
            if ($reason !== null) {
                $this->reject($row, $reason);
                $rejected++;
                continue;
            }
            try {
                $settings = Aut017Plan::settings($row);
                $problem = Aut017Plan::reservationError($count, $settings);
                QueueDocument::check($problem === null, $problem ?? 'aut017_settings');
                $this->validateMasters((int)$row['exam_id'], $settings);
            } catch (AdminDenied | CatalogImportInputError | JsonException) {
                $this->reject($row, 'aut017_settings');
                $rejected++;
                continue;
            } catch (DriveFailure $failure) {
                $this->reject($row, $failure->category);
                $rejected++;
                continue;
            }
            $eligible[] = $row + ['verified_settings' => $settings];
            $edition[$profile] = true;
            $remaining -= $count;
        }

        return compact('eligible', 'rejected');
    }

    /** @param array<string,mixed> $settings Canonical approved revision. */
    private function validateMasters(int $exam, array $settings): void
    {
        $master = new CatalogImportMaster(new CatalogImportPlan($this->db, true), []);
        foreach ($settings['allocations'] as $allocation) {
            foreach ($allocation['domain_codes'] as $domain) {
                $master->productionKnowledge($exam, $domain, $allocation['knowledge_code']);
            }
            foreach ($allocation['evidence'] as $evidence) {
                QueueDocument::check($evidence['domain_code'] === null
                    || in_array($evidence['domain_code'], $allocation['domain_codes'], true), 'aut017_master');
                $master->productionSource(
                    $exam,
                    $evidence['source_code'],
                    $evidence['domain_code'],
                    $evidence['reference_location'],
                );
            }
        }
        foreach ($settings['official_references'] as $reference) {
            $master->productionSource($exam, $reference['source_code']);
        }
    }

    /** @param array<string,mixed> $row Current DB row. */
    public static function unissued(array $row): bool
    {
        $conditions = self::conditions($row);

        $metadata = $row['issued_conditions'] === null || array_keys($conditions) === ['preparation_error']
            || (($conditions['publication_kind'] ?? null) === self::AD_HOC && array_diff_key($conditions, [
                'preparation_error' => true, 'publication_kind' => true, 'retry_source_uuid' => true,
            ]) === []);

        return $row['status'] === 'RESERVED' && $row['issued_revision_id'] === null
            && $row['adopted_attempt_id'] === null && $row['registration_result_id'] === null
            && !(bool)$row['has_attempts'] && $metadata;
    }

    /**
     * @param array<string,mixed> $row Current DB row.
     * @return array<string,mixed>
     */
    public static function conditions(array $row): array
    {
        return $row['issued_conditions'] === null
            ? []
            : json_decode($row['issued_conditions'], true, 64, JSON_THROW_ON_ERROR);
    }

    /** Record AUT-017 events in UTC with the same precision as producer observations. */
    public static function utcTimestamp(?DateTimeImmutable $time = null): string
    {
        return ($time ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    /**
     * Save a stable reason without closing the reservation.
     *
     * @param array<string,mixed> $row Locked reservation.
     */
    public function reject(array $row, string $reason): void
    {
        $conditions = ['preparation_error' => $reason] + self::conditions($row);
        $this->save((int)$row['id'], $conditions, ['status' => 'RESERVED']);
    }

    /**
     * @param array<string,mixed> $conditions Private issue record.
     * @param array<string,mixed> $fields Other fields to update.
     */
    public function save(int $id, array $conditions, array $fields = []): void
    {
        $this->db->update('aut_jobs', $fields + ['issued_conditions' => json_encode(
            $conditions,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        )], ['id' => $id]);
    }
}
