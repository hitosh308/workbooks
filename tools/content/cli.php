<?php
declare(strict_types=1);

namespace ContentToolkit;

use App\Service\Content\ImportPackage;
use InvalidArgumentException;
use RuntimeException;

/**
 * Execute one offline operation while holding the release store's writer lock.
 *
 * @param list<string> $args
 * @return array<string, mixed>
 */
function run(array $args): array
{
    $operation = array_shift($args);
    $arity = ['validate' => 2, 'build' => 4, 'reconcile' => 4, 'blind-export' => 3, 'blind-record' => 4,
        'review-build' => 5, 'report' => 3, 'release-manifest' => 2, 'publication-record' => 4];
    if (!isset($arity[$operation]) || count($args) !== $arity[$operation]) {
        throw new InvalidArgumentException('See tools/content/README.md (' . implode(', ', array_keys($arity)) . ')');
    }
    if ($operation === 'validate') {
        return validation(production($args[0], $args[1]));
    }
    $store = safePath($args[0]);
    folder($store);
    demand(realpath($store) === $store, '成果物ストアの実体パスが不正です');
    $lockPath = safePath("$store/.content-toolkit.lock");
    demand(!exists($lockPath) || is_file($lockPath), '台帳ロックに通常ファイルが必要です');
    $lock = fopen($lockPath, 'c');
    if (!$lock || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('台帳をロックできません');
    }
    try {
        if ($operation === 'build') {
            return build($store, production($args[1], $args[2]), $args[3]);
        }

        $dir = $store . '/' . code($args[1]);
        [$state, $package] = artifact($dir);
        $data = $package->data;
        if ($operation === 'release-manifest') {
            $environments = [];
            foreach (['staging', 'production'] as $env) {
                $environments[$env] = overview($state, $env, workflow($dir, $state, $data, $env));
            }

            return $state + ['validation' => validation($state), 'environments' => $environments];
        }
        $env = $args[2];
        demand(in_array($env, ['staging', 'production'], true), '環境はstagingまたはproductionです');
        $saved = workflow($dir, $state, $data, $env);
        if ($operation === 'report') {
            return overview($state, $env, $saved);
        }
        $envDir = "$dir/$env";
        $receiptDir = "$envDir/registration";
        if ($operation === 'reconcile') {
            $result = evidence($state, document($args[3]), $env);
            if ($saved['receipt'] !== null) {
                demand($saved['receipt'] === $result, '確定済み登録証跡と異なります');

                return $saved['receipt'];
            }
            folder($envDir);
            bundle($receiptDir, static fn(string $tmp) => writeRecord($tmp, 'receipt', $result));
            confirmStage($envDir, $saved['ledger'], 'receipt', $result);

            return $result;
        }

        $receipt = $saved['receipt'];
        demand($receipt !== null, 'この環境のS050確定結果がありません');
        if ($operation === 'blind-export') {
            return $saved['distribution']['public']
                ?? createDistribution("$envDir/distribution", $data, $receipt, $saved['ledger']);
        }
        if ($operation === 'blind-record') {
            demand($saved['distribution'] !== null, '独立解答ファイルが未生成です');

            $answers = sealAnswers(
                "$envDir/independent",
                document($args[3]),
                $saved['distribution']['binding'],
                $saved['answers'],
                $saved['ledger'],
            );

            return ['distribution_id' => $answers['distribution_id'], 'sealed_at' => $answers['sealed_at'],
                'answer_digest' => ImportPackage::digest($answers), 'answered_count' => count($answers['answers'])];
        }
        if ($operation === 'review-build') {
            demand($saved['answers'] !== null, '独立解答が固定されていません');
            $rules = $args[4] === '-' ? [] : document($args[4], CONFIG_LIMIT);

            return reviewBuild($state, $data, $env, $envDir, $saved, document($args[3], ASSESSMENT_LIMIT), $rules);
        }

        $result = publication(document($args[3], EXPORT_LIMIT), $state, $env, $receipt);
        $parent = "$envDir/publications";
        folder($parent);
        $destination = $parent . '/' . publicationStamp($result['observed_at']);
        if (exists($destination)) {
            demand(readRecord($destination, 'publication') === $result, '同一日時の公開観測記録が異なります');
        } else {
            commitEvidence(
                $dir,
                $env,
                $saved['ledger'],
                'publication',
                basename($destination),
                static fn(string $tmp) => writeRecord($tmp, 'publication', $result),
            );
        }

        return $result;
    } finally {
        fclose($lock);
    }
}
