<?php
declare(strict_types=1);

namespace ContentToolkit;

use App\Service\Content\ImportPackage;
use Cake\Utility\Text;
use RuntimeException;
use ZipArchive;

/** Caller holds the store lock. Expose a complete bundle in a single rename. */
function bundle(string $destination, callable $write): void
{
    demand(!exists($destination), '成果物は確定済みです');
    $tmp = dirname($destination) . '/.tmp-' . Text::uuid();
    folder($tmp);
    try {
        $write($tmp);
        if (!rename($tmp, $destination)) {
            throw new RuntimeException('成果物を確定できません');
        }
    } finally {
        if (is_dir($tmp)) {
            foreach (entries($tmp, '/^[^.]/') as $path) {
                unlink($path);
            }
            rmdir($tmp);
        }
    }
}

/**
 * @return array{array<string, mixed>, \App\Service\Content\ImportPackage}
 */
function artifact(string $dir): array
{
    $state = document("$dir/release.json", STATE_LIMIT);
    demand(($state['ledger_version'] ?? null) === 4, '旧形式のリリース台帳です。READMEの移行手順を参照してください');
    $state = readRecord($dir, 'release', STATE_LIMIT);
    demand($state['release']['release_id'] === basename($dir), 'リリースIDが台帳と一致しません');
    demand(in_array($state['file'], ['content.json', 'content.zip'], true), '配布ファイル名が不正です');
    $file = "$dir/" . $state['file'];
    demand(
        hash('sha256', bytes($file, ImportPackage::MAX_UPLOAD)) === $state['file_sha256'],
        '配布ファイルのSHA-256不一致',
    );
    $package = ImportPackage::read($file);
    demand($package->hash === $state['package_hash']
        && $package->data['manifest']['package_id'] === $state['package_id'], '確定パッケージ不一致');

    return [$state, $package];
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function build(string $store, array $input, string $format): array
{
    demand(in_array($format, ['json','zip'], true), '形式はjsonまたはzipです');
    $dir = $store . '/' . $input['release']['release_id'];
    $name = 'content.' . $format;
    if (exists($dir)) {
        [$prior] = artifact($dir);
        demand($prior['source_sha256'] === $input['source_sha256']
            && $prior['config_sha256'] === $input['config_sha256']
            && $prior['file'] === $name, '確定済みリリースです。変更には新release_idが必要です');

        return $prior;
    }
    $uuid = Text::uuid();
    bundle($dir, function ($tmp) use ($input, $name, $format, $uuid): void {
        $raw = encode(packageData($input['release'], $uuid, $input['sections']));
        $file = "$tmp/$name";
        if ($format === 'zip') {
            $zip = new ZipArchive();
            if (
                $zip->open($file, ZipArchive::CREATE | ZipArchive::EXCL) !== true
                || !$zip->addFromString('content.json', $raw) || !$zip->close()
            ) {
                throw new RuntimeException('ZIP生成失敗');
            }
        } else {
            freeze($file, $raw);
        }
        $package = ImportPackage::read($file);
        $records = $input['records'];
        $codes = [];
        foreach ($records as &$r) {
            $r['predicted_code'] = $r['held'] ? null : ($r['existing_code']
                ?? 'Q-' . substr(hash('sha256', $uuid . '/' . $r['local_id']), 0, 32));
            if ($r['predicted_code'] !== null) {
                uniqueKey($codes, $r['predicted_code'], true);
            }
        }
        unset($r);
        $state = array_diff_key($input, ['sections' => true, 'records' => true]) + [
            'ledger_version' => 4, 'registration_schema' => '1.0',
            'package_id' => $uuid, 'package_hash' => $package->hash,
            'file' => $name, 'file_sha256' => hash_file('sha256', $file), 'records' => $records,
        ];
        writeRecord($tmp, 'release', $state, STATE_LIMIT);
        foreach (['staging', 'production'] as $env) {
            freeze(ledgerPath($tmp, $env), encode(ledgerScope($state, $env) + ['stages' => [], 'records' => []]));
        }
    });

    return artifact($dir)[0];
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $state
 */
function scoped(array $doc, array $state, string $env): void
{
    demand(($doc['environment'] ?? null) === $env && ($doc['registration_package_id']
        ?? null) === $state['package_id'], '環境・登録パッケージ不一致');
}

/**
 * @param array<string, mixed> $state
 * @param array<string, mixed> $doc
 * @return array<string, mixed>
 */
function evidence(array $state, array $doc, string $env): array
{
    scoped($doc, $state, $env);
    $r = $doc['s050'] ?? [];
    demand(($r['status'] ?? null) === 'COMMITTED' && ($r['package_id'] ?? null) === $state['package_id']
        && ($r['package_hash'] ?? null) === $state['package_hash'], 'S050確定結果が一致しません');
    demand(instant($doc['registered_at'] ?? null) >= instant($state['release']['created_at']), '登録完了がパッケージ作成前です');
    demand(
        is_string($doc['receipt_reference'] ?? null) && trim($doc['receipt_reference']) !== '',
        '登録完了日時の証跡が必要です',
    );
    $hashes = $r['version_hashes'] ?? null;
    demand(is_array($hashes), 'version_hashesが必要です');
    $match = [];
    foreach ($state['records'] as $id => $record) {
        if ($record['held']) {
            continue;
        }
        $key = $record['predicted_code'] . '/' . $record['version_no'];
        demand(isset($hashes[$key]) && $hashes[$key] === $record['predicted_content_hash'], "$key 実登録ハッシュ不一致");
        $match[$id] = ['question_code' => $record['predicted_code'],
            'version_no' => $record['version_no'], 'content_hash' => $hashes[$key]];
    }
    demand(count($match) === count($hashes), 'S050対象件数不一致');

    return ['environment' => $env, 'release_id' => $state['release']['release_id'],
        'registration_package_id' => $state['package_id'],
        'registered_at' => $doc['registered_at'],
        'receipt_reference' => $doc['receipt_reference'], 'questions' => $match,
            's050' => array_intersect_key($r, array_flip(['batch_id', 'package_id', 'package_hash',
                'status', 'counts', 'version_hashes']))];
}
