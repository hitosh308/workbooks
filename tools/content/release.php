<?php
declare(strict_types=1);

namespace ContentToolkit;

use App\Service\Content\ImportPackage;
use Cake\Utility\Text;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use ZipArchive;

/** Caller holds the store lock. Expose a complete bundle in a single rename. */
function bundle(string $destination, callable $write): void
{
    demand(!file_exists($destination), '成果物は確定済みです');
    $tmp = dirname($destination) . '/.tmp-' . Text::uuid();
    folder($tmp);
    try {
        $write($tmp);
        if (!rename($tmp, $destination)) {
            throw new RuntimeException('成果物を確定できません');
        }
    } finally {
        if (is_dir($tmp)) {
            foreach (paths($tmp . '/*') as $path) {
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
    $state = document($dir . '/release.json');
    $file = $dir . '/' . $state['file'];
    demand(hash_file('sha256', $file) === $state['file_sha256'], '配布ファイルのSHA-256不一致');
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
    if (is_dir($dir)) {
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
        foreach ($records as &$r) {
            $r['predicted_code'] = $r['held'] ? null : ($r['existing_code']
                ?? 'Q-' . substr(hash('sha256', $uuid . '/' . $r['local_id']), 0, 32));
        }
        unset($r);
        $state = array_diff_key($input, ['sections' => true, 'records' => true]) + [
            'registration_schema' => '1.0', 'package_id' => $uuid, 'package_hash' => $package->hash,
            'file' => $name, 'file_sha256' => hash_file('sha256', $file), 'records' => $records,
        ];
        freeze("$tmp/release.json", encode($state));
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

    return ['environment' => $env, 'registration_package_id' => $state['package_id'],
        'registered_at' => $doc['registered_at'],
        'receipt_reference' => $doc['receipt_reference'], 'questions' => $match,
            's050' => array_intersect_key($r, array_flip(['batch_id', 'package_id', 'package_hash',
                'status', 'counts', 'version_hashes']))];
}

/**
 * @param array<string, mixed> $package
 * @param array<string, mixed> $receipt
 * @return array<string, mixed>
 */
function blindQuestions(array $package, array $receipt): array
{
    $questions = [];
    foreach ($package['questions'] ?? [] as $row) {
        $code = $row['code'] ?? 'Q-' . substr(hash(
            'sha256',
            $receipt['registration_package_id'] . '/' . $row['local_id'],
        ), 0, 32);
        $questions[] = ['question_code' => $code, 'version_no' => $row['version_no'],
            'question_type' => $row['question_type'],
            'body' => $row['body'], 'required_selection_count' => $row['required_selection_count'],
            'choices' => array_map(static fn($choice) => ['code' => $choice['code'],
                'body' => $choice['body']], $row['choices'])];
    }

    return ['questions' => $questions];
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $state
 * @param array<string, mixed> $receipt
 * @return array<string, mixed>
 */
function blindRecord(array $doc, array $state, string $env, array $receipt, string $envDir): array
{
    scoped($doc, $state, $env);
    $blind = document("$envDir/blind.json");
    demand(($doc['blind_sha256'] ?? null) === hash_file('sha256', "$envDir/blind.json"), '独立解答対象ファイル不一致');
    $targets = [];
    foreach ($blind['questions'] as $q) {
        $targets[$q['question_code'] . '/' . $q['version_no']] = $q;
    }
    demand(is_array($doc['answers'] ?? null) && array_is_list($doc['answers'])
        && count($doc['answers']) === count($targets) && $targets, '独立解答対象件数不一致');
    $answers = [];
    foreach ($doc['answers'] as $a) {
        demand(is_array($a) && is_int($a['version_no'] ?? null), '独立解答の版不正');
        $key = code($a['question_code'] ?? null) . '/' . $a['version_no'];
        demand(isset($targets[$key]), '独立解答の対象版不一致');
        $selected = $a['blind_answer_ids'] ?? null;
        demand(is_array($selected) && array_is_list($selected) && array_filter($selected, 'is_string') === $selected
            && count(array_unique($selected)) === count($selected) && !array_diff(
                $selected,
                array_column($targets[$key]['choices'], 'code'),
            ), '独立解答コード不正');
        demand(instant($a['blind_answered_at'] ?? null) >= instant($receipt['registered_at']), '登録前の独立解答です');
        uniqueKey($answers, $key, ['blind_answer_ids' => $selected,
            'blind_answered_at' => $a['blind_answered_at']]);
    }
    $path = "$envDir/answers.json";
    if (is_file($path)) {
        $saved = document($path);
        demand($saved['answers'] === $answers && $saved['blind_sha256'] === $doc['blind_sha256'], '独立解答は固定済みです');

        return $saved;
    }
    $saved = ['environment' => $env, 'registration_package_id' => $state['package_id'],
        'blind_sha256' => $doc['blind_sha256'],
        'sealed_at' => (new DateTimeImmutable(
            'now',
            new DateTimeZone('UTC'),
        ))->format('Y-m-d\TH:i:s.u\Z'), 'answers' => $answers];
    freeze($path, encode($saved));

    return $saved;
}
