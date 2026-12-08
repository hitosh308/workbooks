<?php
declare(strict_types=1);

namespace ContentToolkit;

/**
 * Verify the recorded chain before using a production or staging artifact.
 *
 * @param array<string, mixed> $state
 * @param array<string, mixed> $package
 * @return array<string, mixed>
 */
function workflow(string $dir, array $state, array $package, string $env): array
{
    $base = "$dir/$env";
    $receiptDir = "$base/registration";
    $blindDir = "$base/distribution";
    $answersDir = "$base/independent";
    $assessments = entries("$base/assessments", '/^\d{6,}$/D');
    $publications = entries("$base/publications", '/^\d{14}\.\d{6}$/D');
    $hasDistribution = exists($blindDir);
    $hasAnswers = exists($answersDir);
    $receipt = $blind = $answers = $observed = null;
    $history = ['latest' => [], 'seen' => [], 'requests' => [], 'files' => []];
    if (exists($receiptDir)) {
        $receipt = readRecord($receiptDir, 'receipt');
        demand(evidence($state, $receipt, $env) === $receipt, '保存済み登録証跡がリリースと一致しません');
    }
    demand(
        $receipt !== null || !($hasDistribution || $hasAnswers || $assessments || $publications),
        '後続記録に必要な登録証跡が欠損しています',
    );
    if ($hasDistribution && $receipt !== null) {
        $blind = readDistribution($blindDir, $package, $receipt);
    }
    demand(!$hasAnswers || $blind !== null, '固定解答に必要な独立配布が欠損しています');
    if ($hasAnswers && $receipt !== null && $blind !== null) {
        $answers = readAnswers($answersDir, $blind['binding'], instant($receipt['registered_at']));
    }
    demand(!$assessments || $answers !== null, '評価に必要な固定解答が欠損しています');
    if ($assessments && $receipt !== null && $answers !== null) {
        foreach ($assessments as $i => $path) {
            demand(basename($path) === sprintf('%06d', $i + 1), '評価履歴の連番に欠損があります');
        }
        $history = assessmentHistory($assessments, $receipt, $answers);
    }
    foreach ($publications as $path) {
        if ($receipt === null) {
            demand(false, '公開観測に必要な登録証跡が欠損しています');
            break;
        }
        $observed = readRecord($path, 'publication');
        $scope = receiptScope($receipt);
        demand(
            array_intersect_key($observed, $scope) === $scope,
            '公開観測の登録証跡がリリースと一致しません',
        );
        demand(
            instant($observed['observed_at']) >= instant($receipt['registered_at'])
                && publicationStamp($observed['observed_at']) === basename($path),
            '公開観測日時が不一致です',
        );
        demand(count($observed['targets']) === count($receipt['questions']), '公開観測の対象件数不一致');
        foreach ($observed['targets'] as $id => $target) {
            matchReview($target, $receipt['questions'][$id] ?? []);
        }
    }

    return ['receipt' => $receipt, 'distribution' => $blind, 'answers' => $answers,
        'assessments' => $history, 'publication' => $observed];
}

/** Use the observed instant as a chronological filename. */
function publicationStamp(string $value): string
{
    return str_replace(['-', ':', 'T', 'Z'], '', utc(instant($value)));
}
