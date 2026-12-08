<?php
declare(strict_types=1);

namespace ContentToolkit;

use DateTimeZone;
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
    $store = localPath($args[0]);
    folder($store);
    $lock = fopen("$store/.content-toolkit.lock", 'c');
    if (!$lock || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('台帳をロックできません');
    }
    try {
        if ($operation === 'build') {
            return build($store, production($args[1], $args[2]), $args[3]);
        }

        $dir = $store . '/' . code($args[1]);
        [$state, $package] = artifact($dir);
        if ($operation === 'release-manifest') {
            return $state + ['validation' => validation($state), 'environments' => [
                'staging' => overview($dir, $state, 'staging'), 'production' => overview($dir, $state, 'production')]];
        }
        $env = $args[2];
        demand(in_array($env, ['staging', 'production'], true), '環境はstagingまたはproductionです');
        if ($operation === 'report') {
            return overview($dir, $state, $env);
        }
        $envDir = "$dir/$env";
        folder($envDir);
        $receiptPath = "$envDir/receipt.json";
        if ($operation === 'reconcile') {
            $result = evidence($state, document($args[3]), $env);
            freeze($receiptPath, encode($result));

            return $result;
        }

        demand(is_file($receiptPath), 'この環境のS050確定結果がありません');
        $receipt = document($receiptPath);
        if ($operation === 'blind-export') {
            $result = blindQuestions($package->data, $receipt);
            freeze("$envDir/blind.json", encode($result));

            return $result;
        }
        $input = document($args[3]);
        if ($operation === 'blind-record') {
            demand(is_file("$envDir/blind.json"), '独立解答ファイルが未生成です');

            return blindRecord($input, $state, $env, $receipt, $envDir);
        }
        if ($operation === 'review-build') {
            demand(is_file("$envDir/answers.json"), '独立解答が固定されていません');
            $rules = $args[4] === '-' ? [] : document($args[4]);

            return reviewBuild($state, $package->data, $env, $envDir, $input, $rules);
        }

        $result = publication($input, $state, $env, $receipt);
        folder("$envDir/publications");
        $stamp = instant($result['observed_at'])->setTimezone(new DateTimeZone('UTC'))->format('YmdHis.u');
        freeze("$envDir/publications/$stamp.json", encode($result));

        return $result;
    } finally {
        fclose($lock);
    }
}
