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
    $blindDir = "$base/distribution";
    foreach (['receipt.json', 'answers.json', 'blind.json'] as $legacy) {
        demand(!exists("$base/$legacy"), "旧形式の証跡が混在しています $legacy");
    }
    demand(!entries("$base/publications", '/^[^.].*\.json$/D'), '旧形式の公開観測が混在しています');
    $inventory = readLedger($dir, $state, $env);
    $assessments = $inventory['files']['result'];
    $publications = $inventory['files']['publication'];
    $pending = $inventory['pending'];
    $stages = $inventory['ledger']['stages'];
    $receipt = recordedStage($base, 'receipt', $stages);
    $mapping = recordedStage($base, 'mapping', $stages);
    $seal = recordedStage($base, 'answers', $stages);
    $blind = $answers = $observed = null;
    $history = ['latest' => [], 'seen' => [], 'requests' => [], 'files' => [], 'historical_files' => []];
    if ($receipt !== null) {
        demand(evidence($state, $receipt, $env) === $receipt, '保存済み登録証跡がリリースと一致しません');
    }
    demand(
        $receipt !== null || !($mapping || $seal || $assessments || $publications),
        '後続記録に必要な登録証跡が欠損しています',
    );
    if ($mapping !== null && $receipt !== null) {
        $blind = readDistribution($blindDir, $package, $receipt, $mapping);
    }
    demand($seal === null || $blind !== null, '固定解答に必要な独立配布が欠損しています');
    if ($seal !== null && $blind !== null) {
        $answers = readAnswers($seal, $blind['binding']);
    }
    demand(!$assessments || $answers !== null, '評価に必要な固定解答が欠損しています');
    if ($assessments && $receipt !== null && $answers !== null) {
        $history = assessmentHistory($assessments, $pending, $receipt, $answers);
    }
    foreach ($publications as $path) {
        if ($receipt === null) {
            demand(false, '公開観測に必要な登録証跡が欠損しています');
            break;
        }
        $observed = readRecord($pending[$path] ?? $path, 'publication');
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

    foreach ($pending as $destination => $prepared) {
        promoteEvidence($prepared, $destination);
    }

    return ['receipt' => $receipt, 'distribution' => $blind, 'answers' => $answers,
        'assessments' => $history, 'publication' => $observed, 'ledger' => $inventory['ledger']];
}

/** Use the observed instant as a chronological filename. */
function publicationStamp(string $value): string
{
    return str_replace(['-', ':', 'T', 'Z'], '', utc(instant($value)));
}
