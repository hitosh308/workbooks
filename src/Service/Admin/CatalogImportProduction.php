<?php
declare(strict_types=1);

namespace App\Service\Admin;

use Cake\Database\Connection;

/**
 * @phpstan-type ProductionResult array{exam_version_code:string,revision_no:int,approval_status:string,
 *     active_revision_no:?int,preserved_active:bool,changed:bool}
 */
final class CatalogImportProduction
{
    /** @var list<array{exam:int,profile:?int,revision:?int,activate:bool,approve:bool,settings:array<string,mixed>,
     *     hash:string,result:ProductionResult}> */
    private array $writes = [];

    /** Plan against the same master snapshot as catalog and presentation changes. */
    public function __construct(private readonly CatalogImportPlan $plan, private readonly CatalogImportMaster $master)
    {
    }

    /** @param array<string,mixed> $input Validated catalog document. */
    public function build(array $input): void
    {
        foreach ($input['aut_production'] ?? [] as $i => $settings) {
            $path = "/aut_production/$i";
            $code = $settings['exam_version_code'];
            try {
                $this->master->checkProductionMaster($this->master->certification(), $input['certification_code']);
                $exam = $this->master->exam($code);
                $this->master->checkProductionMaster($exam, $code);
            } catch (AdminDenied $error) {
                $this->plan->error("$path/exam_version_code", 'aut_production', $code, $error->getMessage());
                continue;
            }
            $examId = (int)$exam['id'];
            $warnings = self::preparation($settings, $examId, $path, $code, $this);
            $this->revision($settings, $exam, $path, $warnings);
        }
    }

    /**
     * @param array<string,mixed> $settings
     * @return list<string>
     */
    public static function preparation(
        array $settings,
        int $exam = 0,
        string $path = '',
        string $code = '',
        ?self $validation = null,
    ): array {
        $formats = array_column($settings['formats'] ?? [], 'code');
        $allocations = $settings['allocations'] ?? [];
        $official = $settings['official_references'] ?? [];
        $warnings = [];
        if (!$formats) {
            $warnings[] = '問題形式を指定してください。';
        }
        if (!$allocations) {
            $warnings[] = '出題配分を指定してください。';
        }
        if (!$official) {
            $warnings[] = '公式問題の公開状況と確認根拠を指定してください。';
        }
        $coveredFormats = [];
        foreach ($allocations as $i => $row) {
            $allocationPath = "$path/allocations/$i";
            $domains = $row['domain_codes'];
            $formatCodes = $row['format_codes'] ?? $formats;
            foreach ($formatCodes as $formatCode) {
                if ($validation !== null && !in_array($formatCode, $formats, true)) {
                    $validation->plan->error(
                        "$allocationPath/format_codes",
                        'aut_production',
                        $code,
                        '問題形式コードが見つかりません。',
                    );
                }
                $coveredFormats[$formatCode] = true;
            }
            foreach ($domains as $j => $domain) {
                $validation?->reference(
                    "$allocationPath/domain_codes/$j",
                    $code,
                    fn() => $validation->master->productionKnowledge($exam, $domain, $row['knowledge_code']),
                );
            }
            $covered = [];
            foreach ($row['evidence'] ?? [] as $j => $source) {
                $domain = $source['domain_code'];
                $evidencePath = "$allocationPath/evidence/$j";
                if ($domain !== null && !in_array($domain, $domains, true)) {
                    $validation?->plan->error(
                        $evidencePath,
                        'aut_production',
                        $code,
                        '配分に含まれる分野または試験版全体の資料を指定してください。',
                    );
                    continue;
                }
                $validation?->reference(
                    $evidencePath,
                    $code,
                    fn() => $validation->master->productionSource(
                        $exam,
                        $source['source_code'],
                        $domain,
                        $source['reference_location'],
                    ),
                );
                $covered[$domain ?? ''] = true;
            }
            $label = sprintf('出題配分 %d', $i + 1);
            if (!isset($row['learning_goal'])) {
                $warnings[] = "$label の学習目標を指定してください。";
            }
            if (!isset($covered['']) && array_diff($domains, array_keys($covered))) {
                $warnings[] = "$label の全対象分野に根拠資料を指定してください。";
            }
        }
        if ($allocations && array_diff($formats, array_keys($coveredFormats))) {
            $warnings[] = '各問題形式を少なくとも1件の出題配分に含めてください。';
        }
        foreach ($official as $i => $row) {
            if (isset($row['source_code'])) {
                $validation?->reference(
                    "$path/official_references/$i/source_code",
                    $code,
                    fn() => $validation->master->productionSource($exam, $row['source_code']),
                );
            }
            $verified = match ($row['status']) {
                'PUBLISHED' => isset($row['usage_terms'], $row['verification_mode']),
                'NOT_PUBLISHED' => true,
                default => false,
            };
            if (
                !$verified
                || !isset($row['source_code'], $row['scope'], $row['checked_at'], $row['verification_evidence'])
            ) {
                $warnings[] = sprintf('公式問題参照情報 %d の公開状況と確認根拠を確認してください。', $i + 1);
            }
        }

        return $warnings;
    }

    /** Record invalid references at their input location without treating them as preparation warnings. */
    private function reference(string $path, string $code, callable $check): void
    {
        try {
            $check();
        } catch (AdminDenied $error) {
            $this->plan->error($path, 'aut_production', $code, $error->getMessage());
        }
    }

    /**
     * @param array<string,mixed> $settings Canonical client settings.
     * @param array<string,mixed> $exam Resolved edition.
     * @param list<string> $warnings Incomplete preparation.
     */
    private function revision(array $settings, array $exam, string $path, array $warnings): void
    {
        $examId = (int)$exam['id'];
        $code = $exam['code'];
        $hash = PresentationCatalog::digest($settings);
        $profile = $latest = $matching = null;
        if ($examId > 0) {
            $profile = $this->plan->rows(
                'SELECT p.*, r.revision_no AS active_revision_no FROM aut_profiles p
                 LEFT JOIN aut_profile_revisions r ON r.id=p.active_revision_id WHERE p.exam_version_id=?',
                [$examId],
            )[0] ?? null;
        }
        if ($profile !== null) {
            $latest = $this->plan->rows(
                'SELECT id, revision_no, settings, LOWER(HEX(settings_hash)) AS settings_hash, approval_status
                 FROM aut_profile_revisions WHERE profile_id=? ORDER BY revision_no DESC LIMIT 1',
                [(int)$profile['id']],
            )[0] ?? null;
            $matching = ($latest['settings_hash'] ?? null) === $hash ? $latest : ($this->plan->rows(
                'SELECT id, revision_no, settings, approval_status
                 FROM aut_profile_revisions WHERE profile_id=? AND settings_hash=UNHEX(?)',
                [(int)$profile['id'], $hash],
            )[0] ?? null);
        }

        $revisionNo = $matching === null ? (int)($latest['revision_no'] ?? 0) + 1 : (int)$matching['revision_no'];
        $activeNo = isset($profile['active_revision_no']) ? (int)$profile['active_revision_no'] : null;
        $ready = $warnings === [];
        $activate = $ready && $revisionNo !== $activeNo;
        $approve = $ready && ($matching['approval_status'] ?? 'PENDING') === 'PENDING';
        $preserved = !$ready && $activeNo !== null;
        if ($preserved) {
            $warnings[] = '有効な設定版を維持し、この候補は未承認として保存します。';
        } elseif (!$ready) {
            $warnings[] = '作問準備不足のため、この候補は未承認として保存します。';
        }
        $approvalStatus = $ready ? 'APPROVED' : 'PENDING';
        $before = $matching ?? $latest;
        $this->plan->detail(
            $path,
            'aut_production',
            $code,
            $exam['name'],
            $ready ? 'AUT_APPROVED' : 'AUT_PENDING',
            $before === null ? null : [
                'revision_no' => (int)$before['revision_no'],
                'approval_status' => $before['approval_status'],
                'active_revision_no' => $activeNo,
                'settings' => $matching !== null ? $settings :
                    json_decode($before['settings'], true, 64, JSON_THROW_ON_ERROR),
            ],
            [
                'revision_no' => $revisionNo,
                'approval_status' => $approvalStatus,
                'active_revision_no' => $activate ? $revisionNo : $activeNo,
                'settings' => $settings,
            ],
            warnings: $warnings,
        );
        $this->writes[] = [
            'exam' => $examId,
            'profile' => isset($profile['id']) ? (int)$profile['id'] : null,
            'revision' => isset($matching['id']) ? (int)$matching['id'] : null,
            'activate' => $activate,
            'approve' => $approve,
            'settings' => $settings,
            'hash' => $hash,
            'result' => [
                'exam_version_code' => $code,
                'revision_no' => $revisionNo,
                'approval_status' => $approvalStatus,
                'active_revision_no' => $activate ? $revisionNo : $activeNo,
                'preserved_active' => $preserved,
                'changed' => $matching === null || $approve || $activate,
            ],
        ];
    }

    /**
     * @param array<int,int> $ids Saved IDs for new masters.
     * @return list<ProductionResult>
     */
    public function apply(Connection $db, array $ids, int $owner): array
    {
        $results = [];
        foreach ($this->writes as $write) {
            $result = $write['result'];
            $results[] = $result;
            if (!$result['changed']) {
                continue;
            }
            $exam = $write['exam'];
            $profile = $write['profile'] ?? (int)$db->insert('aut_profiles', [
                'exam_version_id' => $ids[$exam] ?? $exam,
            ])->lastInsertId();
            $revision = $write['revision'];
            if ($revision === null) {
                $approver = $write['approve'] ? $owner : null;
                $settings = json_encode($write['settings'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $revision = (int)$db->execute(
                    'INSERT INTO aut_profile_revisions
                        (profile_id, revision_no, settings, settings_hash, approval_status,
                            approved_by, approved_at, created)
                     VALUES (?, ?, ?, UNHEX(?), ?, ?, IF(? IS NULL,NULL,UTC_TIMESTAMP(6)), UTC_TIMESTAMP(6))',
                    [$profile, $result['revision_no'], $settings, $write['hash'], $result['approval_status'],
                        $approver, $approver],
                )->lastInsertId();
            } elseif ($write['approve']) {
                $db->execute(
                    "UPDATE aut_profile_revisions
                     SET approval_status='APPROVED', approved_by=?, approved_at=UTC_TIMESTAMP(6)
                     WHERE id=? AND approval_status='PENDING'",
                    [$owner, $revision],
                );
            }
            if ($write['activate']) {
                $db->update('aut_profiles', ['active_revision_id' => $revision], ['id' => $profile]);
            }
        }

        return $results;
    }
}
