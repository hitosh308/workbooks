<?php
declare(strict_types=1);

namespace ContentToolkit;

use App\Service\Content\Cnt122QualityRule;
use App\Service\Content\ImportPackage;
use Cake\Utility\Text;
use DomainException;

const WEIGHTS = ['accuracy' => 30, 'sources' => 20, 'scope' => 15, 'clarity' => 10, 'choices' => 10,
    'learning' => 10, 'difficulty' => 5];

/**
 * @param array<string, array<string, mixed>> $ratings
 * @return array{unrounded: string, score: int}
 */
function qualityScore(array $ratings): array
{
    demand(count($ratings) === count(WEIGHTS), '7項目の評価が必要です');
    $tenths = 0;
    foreach (WEIGHTS as $name => $weight) {
        $rating = $ratings[$name] ?? [];
        demand(is_string($rating['reason'] ?? null) && trim($rating['reason']) !== '', "$name 評価理由が必要です");
        $factor = match ($rating['coefficient'] ?? null) {
            1, 1.0, '1.0' => 10, 0.8, '0.8' => 8, 0.5, '0.5' => 5, 0, 0.0, '0.0' => 0,
            default => throw new DomainException("$name 係数不正"),
        };
        $tenths += $weight * $factor;
    }

    return ['unrounded' => sprintf('%d.%d', intdiv($tenths, 10), $tenths % 10), 'score' => intdiv($tenths, 10)];
}

/**
 * @param array<string, mixed> $rules
 * @param array<string, mixed> $state
 * @return list<string>|null
 */
function qualityRules(array $rules, array $state, string $env, string $version): ?array
{
    if (($rules['status'] ?? null) !== 'APPROVED' || $version === Cnt122QualityRule::CANDIDATE) {
        return null;
    }
    demand(
        ($rules['environment'] ?? null) === $env && ($rules['certification']
        ?? null) === $state['config']['certification_code']
        && ($rules['exam'] ?? null) === $state['config']['exam_version_code'] && ($rules['version']
            ?? null) === $version
        && is_string($rules['approval_reference'] ?? null) && trim($rules['approval_reference']) !== '',
        '承認設定の環境・資格・試験版・版・証跡不一致',
    );
    $required = $rules['required_checks'] ?? null;
    demand(is_array($required) && $required && array_is_list($required), '必須集合が空です');
    $unique = [];
    foreach ($required as $item) {
        uniqueKey($unique, code($item), true);
    }
    demand(!isset($unique['SYSTEM_BODY_MATCH']), 'システム予約コードです');
    if ($version === Cnt122QualityRule::VERSION) {
        demand(
            Cnt122QualityRule::matches($rules['certification'], $rules['exam'], $required),
            'CNT122-1.0の承認範囲・必須14項目と一致しません',
        );
    }

    return $required;
}

/**
 * @param array<string, mixed> $r
 * @param list<string> $answers
 * @param list<string> $correct
 * @param list<string>|null $required
 * @return array<string, mixed>
 */
function assess(
    array $r,
    array $answers,
    array $correct,
    ?array $required,
    ?bool $cnt122HasMedia,
): array {
    demand(is_array($r['ratings'] ?? null), '7項目の評価が必要です');
    $score = qualityScore($r['ratings']);
    $major = $unknown = [];
    $ng = $r['critical_findings'] ?? [];
    demand(is_array($ng), '重大不備の評価形式不正');
    for ($i = 1; $i <= 10; $i++) {
        $key = sprintf('NG-%02d', $i);
        $finding = $ng[$key] ?? 'NOT_CHECKED';
        demand(in_array($finding, ['CLEAR','FOUND','NOT_CHECKED'], true), "$key 判定不正");
        if ($finding === 'FOUND') {
            $major[] = $key;
        } elseif ($finding === 'NOT_CHECKED') {
            $unknown[] = $key;
        }
    }
    demand(
        !array_diff(array_keys($ng), array_map(static fn($i) => sprintf('NG-%02d', $i), range(1, 10))),
        '重大不備コード不正',
    );
    $checked = [];
    demand(is_array($r['checks'] ?? null) && array_is_list($r['checks']) && $r['checks'], 'チェック配列が必要です');
    foreach ($r['checks'] as $check) {
        $name = code($check['check_code'] ?? null);
        demand($name !== 'SYSTEM_BODY_MATCH', '予約コードは入力できません');
        $result = $check['result'] ?? null;
        demand(in_array($result, ['PASS', 'WARN', 'FAIL', 'N/A', 'NOT_CHECKED'], true), '判定値不正');
        if ($cnt122HasMedia !== null) {
            demand(Cnt122QualityRule::allowsResult($name, $result, $cnt122HasMedia), "$name の適用外判定が不正です");
        }
        uniqueKey($checked, $name, $result);
        if (in_array($check['result'], ['PASS','WARN','FAIL'], true)) {
            demand(is_array($check['evidence'] ?? null) && array_filter(
                $check['evidence'],
                static fn($e) => is_string($e) && trim($e) !== '',
            ), "$name 根拠が必要です");
        }
        if ($check['result'] === 'N/A') {
            demand(is_string($check['reason'] ?? null) && trim($check['reason']) !== '', "$name 適用外理由が必要です");
        }
    }
    sort($correct, SORT_STRING);
    sort($answers, SORT_STRING);
    $reasons = [];
    if ($required === null) {
        $reasons[] = 'CNT-122';
    } elseif (array_diff($required, array_keys($checked))) {
        $reasons[] = 'MISSING_CHECK';
    }
    if ($unknown) {
        $reasons[] = 'NG_NOT_CHECKED';
    }
    $failed = $major || $score['score'] < 90 || $answers !== $correct
        || array_intersect(['FAIL','NOT_CHECKED'], $checked) || trim((string)($r['suitability_evidence']
            ?? '')) === '';
    $status = $reasons ? 'HELD' : ($failed ? 'FAIL' : (in_array('WARN', $checked, true) ? 'WARN' : 'PASS'));

    return $score + ['major_defects' => $major, 'unchecked_defects' => $unknown, 'status' => $status,
        'held' => $reasons];
}

/**
 * @param array<string, mixed> $review
 * @param array<string, mixed> $target
 */
function matchReview(array $review, array $target): void
{
    foreach (['content_hash', 'version_no', 'question_code'] as $key) {
        demand(isset($target[$key]) && $target[$key] === ($review[$key] ?? null), '評価の実登録対象不一致');
    }
}

/**
 * @param array<string, mixed> $input
 * @param array<string, mixed> $rules
 */
function reviewIdentity(array $input, string $version, array $rules): string
{
    $input['reviewed_at'] = utc(instant($input['reviewed_at']));

    return ImportPackage::digest([$input, $version, $rules]);
}

/** @param array<string, mixed> $entry */
function verifyReviewFile(string $path, array $entry): void
{
    $file = "$path/review.json";
    if ($entry['file'] === null) {
        demand(!exists($file), '評価原票にないレビュー配布ファイルがあります');

        return;
    }
    demand(
        exists($file) && hash('sha256', bytes($file)) === $entry['file']['sha256'],
        'レビュー配布ファイルが欠損または変更されています',
    );
}

/**
 * @param list<string> $paths
 * @param array<string, string> $pending
 * @param array<string, mixed> $receipt
 * @param array<string, mixed> $sealed
 * @return array<string, mixed>
 */
function assessmentHistory(array $paths, array $pending, array $receipt, array $sealed): array
{
    $scope = receiptScope($receipt) + ['answer_digest' => ImportPackage::digest($sealed)];
    $latest = $seen = $byRequest = $bundles = [];
    foreach ($paths as $path) {
        $actual = $pending[$path] ?? $path;
        $entry = readRecord($actual, 'result', STATE_LIMIT);
        demand(array_intersect_key($entry, $scope) === $scope, '評価原票の登録証跡または固定解答不一致');
        foreach ($entry['results'] as $id => $row) {
            matchReview($row['input'], $receipt['questions'][$id] ?? []);
            $at = utc(instant($row['input']['reviewed_at']));
            $identity = reviewIdentity($row['input'], $entry['rule_version'], $entry['rules']);
            demand(!isset($seen[$id][$at]) || $seen[$id][$at] === $identity, '同一日時の相反する評価があります');
            $seen[$id][$at] = $identity;
            if (!isset($latest[$id]) || strcmp($at, $latest[$id]['reviewed_at']) > 0) {
                $latest[$id] = ['status' => $row['status'], 'score' => $row['unrounded'],
                    'rule_version' => $entry['rule_version'], 'reviewed_at' => $at];
            }
        }
        verifyReviewFile($actual, $entry);
        if ($entry['file'] !== null) {
            $bundles[] = [
                'file' => ['path' => 'assessments/' . basename($path) . '/review.json'] + $entry['file'],
                'reviewed_at' => array_map(
                    static fn($row) => utc(instant($row['input']['reviewed_at'])),
                    exportableReviews($entry['results']),
                ),
            ];
        }
        $byRequest[$entry['fingerprint']] = $path;
    }

    $files = $historical = [];
    foreach ($bundles as $bundle) {
        if (currentReviewFile($bundle['reviewed_at'], $latest)) {
            $files[] = $bundle['file'];
        } else {
            $historical[] = $bundle['file'];
        }
    }

    return ['latest' => $latest, 'seen' => $seen, 'requests' => $byRequest,
        'files' => $files, 'historical_files' => $historical];
}

/**
 * @param array<array-key, mixed> $results
 * @return array<array-key, mixed>
 */
function exportableReviews(array $results): array
{
    return array_filter($results, static fn($row) => !$row['held'] && !$row['historical']);
}

/**
 * A package is usable only while every row included in it is current.
 *
 * @param array<array-key, string> $reviewedAt
 * @param array<array-key, mixed> $latest
 */
function currentReviewFile(array $reviewedAt, array $latest): bool
{
    foreach ($reviewedAt as $id => $at) {
        if ($latest[$id]['reviewed_at'] !== $at) {
            return false;
        }
    }

    return (bool)$reviewedAt;
}

/**
 * Present registration eligibility without changing the frozen assessment or package.
 *
 * @param array<string, mixed> $entry
 * @param array<array-key, mixed> $latest
 * @return array<string, mixed>
 */
function assessmentResponse(array $entry, array $latest): array
{
    $historical = false;
    $reviewedAt = [];
    foreach ($entry['results'] as $id => $row) {
        $at = utc(instant($row['input']['reviewed_at']));
        $historical = $historical || $at < ($latest[$id]['reviewed_at'] ?? $at);
        if (!$row['held'] && !$row['historical']) {
            $reviewedAt[$id] = $at;
        }
    }
    foreach ($entry['duplicate_reviewed_at'] as $id => $at) {
        $historical = $historical || $at < ($latest[$id]['reviewed_at'] ?? $at);
    }
    $eligible = $entry['file'] !== null && currentReviewFile($reviewedAt, $latest);

    return array_replace($entry, [
        'file' => $eligible ? $entry['file'] : null,
        'historical_file' => $eligible ? null : $entry['file'],
        'historical' => $historical,
        'registration_eligible' => $eligible,
    ]);
}

/**
 * @param array<string, mixed> $state
 * @param array<string, mixed> $package
 * @param array<string, mixed> $workflow
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $rules
 * @return array<string, mixed>
 */
function reviewBuild(
    array $state,
    array $package,
    string $env,
    string $envDir,
    array $workflow,
    array $doc,
    array $rules,
): array {
    scoped($doc, $state, $env);
    $receipt = $workflow['receipt'];
    $blind = $workflow['answers'];
    $version = $doc['rule_version'] ?? null;
    demand(is_string($version) && trim($version) !== '' && mb_strlen($version) <= 64, 'ルール版不正');
    $required = qualityRules($rules, $state, $env, $version);
    $created = instant($doc['created_at'] ?? null);
    $scope = receiptScope($receipt) + ['answer_digest' => ImportPackage::digest($blind)];
    $fingerprint = ImportPackage::digest([$doc, $rules, $scope]);
    demand(
        ($doc['distribution_id'] ?? null) === $blind['distribution_id']
            && ($doc['answer_digest'] ?? null) === $scope['answer_digest'],
        '評価原票の独立配布・固定解答が一致しません',
    );
    $history = $workflow['assessments'];
    if (isset($history['requests'][$fingerprint])) {
        return assessmentResponse(
            readRecord($history['requests'][$fingerprint], 'result', STATE_LIMIT),
            $history['latest'],
        );
    }

    $answers = $correct = $hasMedia = [];
    foreach ($blind['answers'] as $i => $answer) {
        $target = $workflow['distribution']['binding']['targets'][$answer['question_id']];
        $id = $target['production_id'];
        $answers[$id] = ['blind_answer_ids' => array_values(array_map(
            static fn($choice) => $target['choices'][$choice],
            $answer['choice_ids'],
        )), 'blind_answered_at' => $answer['blind_answered_at']];
        $correct[$id] = array_column(array_filter(
            $package['questions'][$i]['choices'],
            static fn($choice) => $choice['is_correct'],
        ), 'code');
        $hasMedia[$id] = !empty($package['questions'][$i]['media']);
    }
    $records = $outputs = $duplicates = $duplicateTimes = $ids = [];
    $latest = $history['latest'];
    $reissue = $doc['reissue_current'] ?? false;
    demand(is_bool($reissue), 'reissue_current は真偽値で指定してください');
    demand(is_array($doc['reviews'] ?? null) && array_is_list($doc['reviews']) && $doc['reviews'], '評価が必要です');
    foreach ($doc['reviews'] as $r) {
        demand(is_array($r), 'レビューはオブジェクトで指定してください');
        $id = code($r['production_id'] ?? null);
        uniqueKey($ids, $id, true);
        $target = $receipt['questions'][$id] ?? [];
        matchReview($r, $target);
        $a = $answers[$id];
        $at = instant($r['reviewed_at'] ?? null);
        demand(instant($blind['sealed_at']) <= $at && $at <= $created, "$id 解答固定・検証日時不整合");
        $utc = utc($at);
        $prior = $history['seen'][$id][$utc] ?? null;
        if ($prior !== null) {
            demand($prior === reviewIdentity($r, $version, $rules), "$id 同一日時の相反する評価があります");
            if (!$reissue) {
                $duplicates[] = $id;
                $duplicateTimes[$id] = $utc;
                continue;
            }
        }
        if ($reissue) {
            demand(
                $prior !== null && $utc === ($latest[$id]['reviewed_at'] ?? null),
                "$id 再生成には固定済みの最新評価が必要です",
            );
        }
        demand(
            array_key_exists('model_name', $r) && array_key_exists('suitability_evidence', $r),
            'モデル・収録適合根拠キー必須',
        );
        $summary = assess(
            $r,
            $a['blind_answer_ids'],
            $correct[$id],
            $required,
            $version === Cnt122QualityRule::VERSION ? $hasMedia[$id] : null,
        );
        $records[$id] = $summary + ['input' => $r];
        $outputs[$id] = $target + $a + ['registration_package_id' => $state['package_id'],
            'certification' => $state['config']['certification_code'],
            'exam' => $state['config']['exam_version_code'], 'review_type' => 'INDEPENDENT_AI',
            'reviewed_at' => $r['reviewed_at'], 'score' => $summary['score'],
            'major_defects' => $summary['major_defects'], 'model_name' => $r['model_name'],
            'suitability_evidence' => $r['suitability_evidence'], 'checks' => $r['checks']];
        demand(!$reissue || !$summary['held'], "$id 保留評価の登録用ファイルを再生成できません");
        $records[$id]['historical'] = $utc < ($latest[$id]['reviewed_at'] ?? $utc);
        if (!$records[$id]['historical']) {
            $latest[$id] = ['reviewed_at' => $utc];
        }
    }
    $entry = $scope + ['fingerprint' => $fingerprint, 'rule_version' => $version, 'rules' => $rules,
        'results' => $records, 'duplicates' => $duplicates, 'duplicate_reviewed_at' => $duplicateTimes, 'file' => null];
    if (!$records) {
        return assessmentResponse($entry, $latest);
    }

    $id = sprintf('%06d', count($history['requests']) + 1);
    $write = function ($tmp) use (&$entry, $outputs, $doc, $version, $env): void {
        $review = ['schema_version' => 'review-1.0', 'package_id' => Text::uuid(),
            'created_at' => $doc['created_at'], 'rule_version' => $version, 'reviews' => array_values($outputs)];
        if ($version === Cnt122QualityRule::VERSION) {
            $review['environment'] = $env;
        }
        // Validate held rows as well, but do not produce import artifacts for held assessments.
        freeze("$tmp/check.json", encode($review));
        ImportPackage::readReview("$tmp/check.json");
        unlink("$tmp/check.json");
        $review['reviews'] = array_values(array_intersect_key($outputs, exportableReviews($entry['results'])));
        if ($review['reviews']) {
            $json = encode($review);
            freeze("$tmp/review.json", $json);
            $validated = ImportPackage::readReview("$tmp/review.json");
            $entry['file'] = ['name' => 'review.json', 'package_id' => $review['package_id'],
                'package_hash' => $validated->hash, 'sha256' => hash('sha256', $json)];
        }
        writeRecord($tmp, 'result', $entry, STATE_LIMIT);
    };
    commitEvidence(dirname($envDir), $env, $workflow['ledger'], 'result', $id, $write);

    return assessmentResponse($entry, $latest);
}
