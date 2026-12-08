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
 * @param array<string, mixed> $state
 * @param array<string, mixed> $package
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $rules
 * @return array<string, mixed>
 */
function reviewBuild(array $state, array $package, string $env, string $envDir, array $doc, array $rules): array
{
    scoped($doc, $state, $env);
    $receipt = document("$envDir/receipt.json");
    $blind = document("$envDir/answers.json");
    scoped($blind, $state, $env);
    $expectedBlind = encode(blindQuestions($package, $receipt));
    demand($blind['blind_sha256'] === hash('sha256', $expectedBlind)
        && bytes("$envDir/blind.json") === $expectedBlind, '固定した独立解答の配布対象が変更されました');
    $version = $doc['rule_version'] ?? null;
    demand(is_string($version) && trim($version) !== '' && mb_strlen($version) <= 64, 'ルール版不正');
    $required = qualityRules($rules, $state, $env, $version);
    $records = $outputs = [];
    $created = instant($doc['created_at'] ?? null);
    $questions = array_values(array_filter($state['records'], static fn($r) => !$r['held']));
    $correct = [];
    foreach ($package['questions'] ?? [] as $i => $row) {
        $correct[$questions[$i]['production_id']] = array_column(array_filter(
            $row['choices'],
            static fn($c) => $c['is_correct'],
        ), 'code');
    }
    demand(is_array($doc['reviews'] ?? null) && array_is_list($doc['reviews']) && $doc['reviews'], '評価が必要です');
    foreach ($doc['reviews'] as $r) {
        demand(is_array($r), 'レビューはオブジェクトで指定してください');
        $id = code($r['production_id'] ?? null);
        $target = $receipt['questions'][$id] ?? null;
        demand($target && $target['content_hash'] === ($r['content_hash'] ?? null)
            && $target['version_no'] === ($r['version_no'] ?? null)
            && $target['question_code'] === ($r['question_code'] ?? null), "$id 実登録対象不一致");
        $key = $target['question_code'] . '/' . $target['version_no'];
        $a = $blind['answers'][$key] ?? null;
        $at = instant($r['reviewed_at'] ?? null);
        demand($a && instant($receipt['registered_at']) <= instant($a['blind_answered_at'])
            && instant($a['blind_answered_at']) <= $at
            && instant($blind['sealed_at']) <= $at && $at <= $created, "$id 登録・解答固定・検証日時不整合");
        demand(
            array_key_exists('model_name', $r) && array_key_exists('suitability_evidence', $r),
            'モデル・収録適合根拠キー必須',
        );
        $summary = assess($r, $a['blind_answer_ids'], $correct[$id], $required);
        uniqueKey($records, $id, $summary + ['input' => $r]);
        $outputs[$id] = $target + $a + ['registration_package_id' => $state['package_id'],
            'certification' => $state['config']['certification_code'],
            'exam' => $state['config']['exam_version_code'], 'review_type' => 'INDEPENDENT_AI',
                'reviewed_at' => $r['reviewed_at'],
            'score' => $summary['score'], 'major_defects' => $summary['major_defects'],
                'model_name' => $r['model_name'],
            'suitability_evidence' => $r['suitability_evidence'], 'checks' => $r['checks']];
    }
    $parent = "$envDir/assessments";
    folder($parent);
    $fingerprint = ImportPackage::digest([$doc, $rules, $blind, $receipt]);
    $history = paths("$parent/*", GLOB_ONLYDIR);
    foreach ($history as $previous) {
        $saved = document("$previous/result.json");
        if ($saved['fingerprint'] === $fingerprint) {
            if ($saved['file']) {
                demand(
                    hash_file('sha256', "$previous/review.json") === $saved['file']['sha256'],
                    'レビュー成果物が変更されています',
                );
            }

            return $saved;
        }
    }
    $destination = sprintf('%s/%06d', $parent, count($history) + 1);
    bundle($destination, function ($tmp) use ($fingerprint, $records, $outputs, $doc, $version, $rules): void {
        $review = ['schema_version' => 'review-1.0', 'package_id' => Text::uuid(),
            'created_at' => $doc['created_at'],
            'rule_version' => $version, 'reviews' => array_values($outputs)];
        // Validate even the inputs that will be held. Never expose an import file for an unknown NG evaluation.
        freeze("$tmp/check.json", encode($review));
        ImportPackage::readReview("$tmp/check.json");
        unlink("$tmp/check.json");
        $review['reviews'] = array_values(array_filter(
            $outputs,
            static fn($id) => !$records[$id]['held'],
            ARRAY_FILTER_USE_KEY,
        ));
        $file = null;
        if ($review['reviews']) {
            freeze("$tmp/review.json", encode($review));
            $validated = ImportPackage::readReview("$tmp/review.json");
            $file = ['name' => 'review.json', 'package_id' => $review['package_id'],
                'package_hash' => $validated->hash,
                'sha256' => hash_file('sha256', "$tmp/review.json")];
        }
        freeze("$tmp/result.json", encode(['fingerprint' => $fingerprint, 'rule_version' => $version,
            'rules' => $rules,
            'results' => $records, 'file' => $file]));
    });

    return document("$destination/result.json");
}
