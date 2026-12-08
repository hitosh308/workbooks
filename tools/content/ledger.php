<?php
declare(strict_types=1);

namespace ContentToolkit;

use App\Service\Content\ImportPackage;
use Cake\Utility\Text;
use RuntimeException;

const EVIDENCE_FOLDERS = ['result' => 'assessments', 'publication' => 'publications'];

/**
 * @param array<string, mixed> $state
 * @return array<string, mixed>
 */
function ledgerScope(array $state, string $env): array
{
    return ['schema_version' => 'evidence-1.0', 'environment' => $env,
        'release_id' => $state['release']['release_id'], 'registration_package_id' => $state['package_id']];
}

/** The evidence inventory lives outside the individual environment's evidence directories. */
function ledgerPath(string $dir, string $env): string
{
    return "$dir/evidence-$env.json";
}

/**
 * Resolve committed bundles, including a complete staged bundle referenced by a committed ledger.
 *
 * @param array<string, mixed> $state
 * @return array{ledger: array<string, mixed>, files: array<string, list<string>>}
 */
function readLedger(string $dir, array $state, string $env): array
{
    $file = ledgerPath($dir, $env);
    demand(exists($file), '環境別の証跡台帳が欠損しています');
    $ledger = document($file, STATE_LIMIT);
    $scope = ledgerScope($state, $env);
    demand(array_intersect_key($ledger, $scope) === $scope, '証跡台帳の対象が不一致です');
    $records = $ledger['records'] ?? null;
    demand(is_array($records) && array_is_list($records), '証跡台帳の記録一覧が不正です');
    $files = ['result' => [], 'publication' => []];
    $tokens = $pending = [];
    foreach ($records as $i => $row) {
        demand(is_array($row), '証跡台帳の行が不正です');
        $kind = $row['kind'] ?? null;
        demand(
            is_string($kind) && isset(EVIDENCE_FOLDERS[$kind]) && ($row['sequence'] ?? null) === $i + 1,
            '証跡台帳の種別または連番が不正です',
        );
        $id = $row['id'] ?? null;
        $pattern = $kind === 'result' ? '/^\d{6,}$/D' : '/^\d{14}\.\d{6}$/D';
        demand(is_string($id) && preg_match($pattern, $id) === 1, '証跡台帳の記録IDが不正です');
        demand(
            $kind !== 'result' || $id === sprintf('%06d', count($files['result']) + 1),
            '証跡台帳の評価連番が不正です',
        );
        $token = $row['pending'] ?? null;
        demand(
            is_string($token) && preg_match('/^\.pending-[a-f0-9-]{36}$/D', $token) === 1,
            '証跡台帳の一時記録IDが不正です',
        );
        uniqueKey($tokens, $token, true);
        $parent = "$dir/$env/" . EVIDENCE_FOLDERS[$kind];
        $destination = "$parent/$id";
        $temp = "$parent/$token";
        demand(!isset($files[$kind][$id]), "証跡台帳の記録IDが重複しています $id");
        $files[$kind][$id] = $destination;
        $committed = exists($destination);
        $prepared = exists($temp);
        demand($committed !== $prepared, "確定済み証跡の欠損または重複 $id");
        $actual = $committed ? $destination : $temp;
        demand(
            exists("$actual/$kind.sha256") && is_string($row['digest'] ?? null)
                && preg_match('/^[a-f0-9]{64}$/D', $row['digest']) === 1
                && bytes("$actual/$kind.sha256", 65) === $row['digest'] . PHP_EOL,
            "証跡台帳と記録のダイジェストが不一致です $id",
        );
        if ($prepared) {
            readRecord($actual, $kind, STATE_LIMIT);
            $pending[$temp] = $destination;
        }
    }
    foreach (EVIDENCE_FOLDERS as $kind => $folder) {
        $actual = entries("$dir/$env/$folder", '/^(?!\.{1,2}$|\.(?:tmp|pending)-[a-f0-9-]{36}$).+/sD');
        $expected = array_values(array_diff($files[$kind], $pending));
        sort($expected, SORT_STRING);
        demand($actual === $expected, "証跡台帳にない記録が混入しています $folder");
    }
    foreach ($pending as $from => $to) {
        promoteEvidence($from, $to);
    }
    ksort($files['result'], SORT_STRING);
    ksort($files['publication'], SORT_STRING);

    return ['ledger' => $ledger, 'files' => [
        'result' => array_values($files['result']), 'publication' => array_values($files['publication']),
    ]];
}

/**
 * The store lock covers staging, the atomic inventory update and promotion. A reader can
 * finish an interrupted promotion only when the committed inventory names the staged bundle.
 *
 * @param array<string, mixed> $ledger
 */
function commitEvidence(string $dir, string $env, array $ledger, string $kind, string $id, callable $write): void
{
    $parent = "$dir/$env/" . EVIDENCE_FOLDERS[$kind];
    folder($parent);
    $destination = "$parent/$id";
    demand(!exists($destination), '成果物は確定済みです');
    $token = '.pending-' . Text::uuid();
    $prepared = "$parent/$token";
    bundle($prepared, $write);
    $record = readRecord($prepared, $kind, STATE_LIMIT);
    $ledger['records'][] = ['sequence' => count($ledger['records']) + 1, 'kind' => $kind, 'id' => $id,
        'digest' => ImportPackage::digest($record), 'pending' => $token];
    $json = encode($ledger);
    demand(strlen($json) <= STATE_LIMIT, '証跡台帳の容量上限を超えています');
    $file = ledgerPath($dir, $env);
    $tmp = "$dir/.ledger-" . Text::uuid();
    try {
        freeze($tmp, $json);
        if (!rename($tmp, safePath($file))) {
            throw new RuntimeException('証跡台帳を確定できません');
        }
    } finally {
        if (exists($tmp)) {
            unlink($tmp);
        }
    }
    promoteEvidence($prepared, $destination);
}

/** Make a complete, indexed bundle visible at its final path. */
function promoteEvidence(string $prepared, string $destination): void
{
    demand(!exists($destination), '確定済み証跡が重複しています');
    if (!rename($prepared, $destination)) {
        throw new RuntimeException('確定済み証跡を配置できません');
    }
}
