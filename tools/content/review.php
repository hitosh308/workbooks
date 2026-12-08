<?php
declare(strict_types=1);

namespace ContentToolkit;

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
    if (($rules['status'] ?? null) !== 'APPROVED') {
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

    return $required;
}

/**
 * @param array<string, mixed> $r
 * @param list<string> $answers
 * @param list<string> $correct
 * @param list<string>|null $required
 * @return array<string, mixed>
 */
function assess(array $r, array $answers, array $correct, ?array $required): array
{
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

/**
 * @param list<string> $paths
 * @param array<string, mixed> $receipt
 * @param array<string, mixed> $sealed
 * @return array<string, mixed>
 */
function assessmentHistory(array $paths, array $receipt, array $sealed): array
{
    $scope = receiptScope($receipt) + ['answer_digest' => ImportPackage::digest($sealed)];
    $latest = $seen = $byRequest = $files = [];
    foreach ($paths as $path) {
        $entry = readRecord($path, 'result', STATE_LIMIT);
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
        $file = "$path/review.json";
        if ($entry['file'] !== null) {
            demand(
                exists($file) && hash('sha256', bytes($file)) === $entry['file']['sha256'],
                'レビュー配布ファイルが欠損または変更されています',
            );
            $files[] = ['path' => 'assessments/' . basename($path) . '/review.json'] + $entry['file'];
        } else {
            demand(!exists($file), '評価原票にないレビュー配布ファイルがあります');
        }
        $byRequest[$entry['fingerprint']] = $path;
    }

    return ['latest' => $latest, 'seen' => $seen, 'requests' => $byRequest, 'files' => $files];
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
        return readRecord($history['requests'][$fingerprint], 'result', STATE_LIMIT);
    }

    $answers = $correct = [];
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
    }
    $records = $outputs = $duplicates = $ids = [];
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
            $duplicates[] = $id;
            continue;
        }
        demand(
            array_key_exists('model_name', $r) && array_key_exists('suitability_evidence', $r),
            'モデル・収録適合根拠キー必須',
        );
        $summary = assess($r, $a['blind_answer_ids'], $correct[$id], $required);
        $records[$id] = $summary + ['input' => $r];
        $outputs[$id] = $target + $a + ['registration_package_id' => $state['package_id'],
            'certification' => $state['config']['certification_code'],
            'exam' => $state['config']['exam_version_code'], 'review_type' => 'INDEPENDENT_AI',
            'reviewed_at' => $r['reviewed_at'], 'score' => $summary['score'],
            'major_defects' => $summary['major_defects'], 'model_name' => $r['model_name'],
            'suitability_evidence' => $r['suitability_evidence'], 'checks' => $r['checks']];
        $records[$id]['historical'] = $utc < ($history['latest'][$id]['reviewed_at'] ?? $utc);
    }
    $entry = $scope + ['fingerprint' => $fingerprint, 'rule_version' => $version, 'rules' => $rules,
        'results' => $records, 'duplicates' => $duplicates, 'file' => null];
    if (!$records) {
        return $entry;
    }

    $parent = "$envDir/assessments";
    folder($parent);
    $destination = sprintf('%s/%06d', $parent, count($history['requests']) + 1);
    bundle($destination, function ($tmp) use (&$entry, $outputs, $doc, $version): void {
        $review = ['schema_version' => 'review-1.0', 'package_id' => Text::uuid(),
            'created_at' => $doc['created_at'], 'rule_version' => $version, 'reviews' => array_values($outputs)];
        // Validate held rows as well, but do not produce import artifacts for held assessments.
        freeze("$tmp/check.json", encode($review));
        ImportPackage::readReview("$tmp/check.json");
        unlink("$tmp/check.json");
        $review['reviews'] = array_values(array_filter(
            $outputs,
            static fn($id) => !$entry['results'][$id]['held'] && !$entry['results'][$id]['historical'],
            ARRAY_FILTER_USE_KEY,
        ));
        if ($review['reviews']) {
            $json = encode($review);
            freeze("$tmp/review.json", $json);
            $validated = ImportPackage::readReview("$tmp/review.json");
            $entry['file'] = ['name' => 'review.json', 'package_id' => $review['package_id'],
                'package_hash' => $validated->hash, 'sha256' => hash('sha256', $json)];
        }
        writeRecord($tmp, 'result', $entry, STATE_LIMIT);
    });

    return $entry;
}
