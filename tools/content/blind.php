<?php
declare(strict_types=1);

namespace ContentToolkit;

use App\Service\Content\ImportPackage;
use Cake\Utility\Text;
use DateTimeImmutable;

/**
 * Keep the original codes and version hashes in the private store. The distribution identifier
 * is random, and both question and choice identifiers depend only on presentation order.
 *
 * @param array<string, mixed> $package
 * @param array<string, mixed> $receipt
 * @return array{array<string, mixed>, array<string, mixed>}
 */
function blindData(array $package, array $receipt, string $distributionId): array
{
    $questions = $mapping = [];
    $targets = array_column($receipt['questions'], 'question_code');
    $productionIds = array_combine($targets, array_keys($receipt['questions']));
    foreach ($package['questions'] ?? [] as $i => $row) {
        $id = sprintf('Q%03d', $i + 1);
        $choices = $codes = [];
        foreach ($row['choices'] as $j => $choice) {
            $choiceId = sprintf('C%02d', $j + 1);
            $choices[] = ['choice_id' => $choiceId, 'body' => $choice['body']];
            $codes[$choiceId] = $choice['code'];
        }
        $questions[] = ['question_id' => $id, 'question_type' => $row['question_type'],
            'body' => $row['body'], 'required_selection_count' => $row['required_selection_count'],
            'choices' => $choices];
        $code = $row['code'] ?? 'Q-' . substr(hash(
            'sha256',
            $receipt['registration_package_id'] . '/' . $row['local_id'],
        ), 0, 32);
        $productionId = $productionIds[$code];
        $mapping[$id] = $receipt['questions'][$productionId] + ['production_id' => $productionId, 'choices' => $codes];
    }

    return [
        ['schema_version' => 'blind-2.0', 'distribution_id' => $distributionId, 'questions' => $questions],
        $mapping,
    ];
}

/**
 * @param array<string, mixed> $receipt
 * @return array<string, mixed>
 */
function receiptScope(array $receipt): array
{
    return array_intersect_key($receipt, array_flip(['environment', 'release_id', 'registration_package_id']))
        + ['receipt_digest' => ImportPackage::digest($receipt)];
}

/**
 * @param array<string, mixed> $package
 * @param array<string, mixed> $receipt
 * @param array<string, mixed> $ledger
 * @return array<string, mixed>
 */
function createDistribution(string $dir, array $package, array $receipt, array $ledger): array
{
    demand((bool)$receipt['questions'], '独立解答対象がありません');
    $id = Text::uuid();
    [$public, $mapping] = blindData($package, $receipt, $id);
    $json = encode($public);
    demand(strlen($json) <= EVIDENCE_LIMIT, '独立配布ファイルの容量上限を超えています');
    bundle($dir, static fn(string $tmp) => freeze("$tmp/blind.json", $json));
    $issuedAt = new DateTimeImmutable();
    demand($issuedAt >= instant($receipt['registered_at']), '登録完了前に独立配布できません');
    $record = receiptScope($receipt) + [
        'distribution_id' => $id, 'issued_at' => utc($issuedAt),
        'blind_sha256' => hash('sha256', $json), 'targets' => $mapping,
    ];
    writeRecord($dir, 'mapping', $record);
    confirmStage(dirname($dir), $ledger, 'mapping', $record);

    return $public;
}

/**
 * @param array<string, mixed> $package
 * @param array<string, mixed> $receipt
 * @param array<string, mixed> $manifest
 * @return array{public: array<string, mixed>, binding: array<string, mixed>}
 */
function readDistribution(string $dir, array $package, array $receipt, array $manifest): array
{
    $id = $manifest['distribution_id'];
    demand(isset($manifest['issued_at']), '旧形式の独立配布記録が混在しています');
    $issuedAt = instant($manifest['issued_at']);
    demand($issuedAt >= instant($receipt['registered_at']), '登録完了前の独立配布記録です');
    [$public, $mapping] = blindData($package, $receipt, $id);
    $json = encode($public);
    $binding = receiptScope($receipt) + ['distribution_id' => $id, 'issued_at' => utc($issuedAt),
        'blind_sha256' => hash('sha256', $json), 'targets' => $mapping];
    demand(
        $manifest === $binding && exists("$dir/blind.json") && bytes("$dir/blind.json") === $json,
        '独立配布の登録証跡・対象版・ファイルが一致しません',
    );

    return ['public' => $public, 'binding' => $binding];
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $binding
 * @return list<mixed>
 */
function extractAnswers(array $doc, array $binding): array
{
    demand(($doc['schema_version'] ?? null) === 'blind-answer-2.0', '独立解答はblind-answer-2.0が必要です');
    foreach (['environment', 'registration_package_id', 'distribution_id', 'blind_sha256'] as $key) {
        demand(($doc[$key] ?? null) === $binding[$key], "独立解答の配布・環境・登録対象不一致 $key");
    }
    $issuedAt = instant($binding['issued_at']);
    $targets = $binding['targets'];
    demand(is_array($doc['answers'] ?? null) && array_is_list($doc['answers'])
        && count($doc['answers']) === count($targets) && $targets, '独立解答対象件数不一致');

    $answers = [];
    foreach ($doc['answers'] as $answer) {
        demand(is_array($answer), '独立解答行が不正です');
        $id = code($answer['question_id'] ?? null);
        demand(isset($targets[$id]), '独立解答の問題ID不一致');
        $choices = $answer['choice_ids'] ?? null;
        demand(is_array($choices) && array_is_list($choices) && array_filter($choices, 'is_string') === $choices
            && count(array_unique($choices)) === count($choices)
            && !array_diff($choices, array_keys($targets[$id]['choices'])), '独立解答の選択肢ID不一致');
        sort($choices, SORT_STRING);
        $answered = instant($answer['blind_answered_at'] ?? null);
        demand($answered >= $issuedAt, '初回配布前の独立解答です');
        uniqueKey($answers, $id, ['question_id' => $id, 'choice_ids' => $choices,
            'blind_answered_at' => utc($answered)]);
    }
    ksort($answers, SORT_STRING);

    return array_values($answers);
}

/**
 * The seal binds the target versions but does not duplicate the private choice mapping.
 *
 * @param array<string, mixed> $binding
 * @return array<string, mixed>
 */
function answerBinding(array $binding): array
{
    $binding['targets'] = array_map(
        static fn($target) => array_diff_key($target, ['choices' => true]),
        $binding['targets'],
    );

    return $binding;
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $binding
 * @param array<string, mixed>|null $previous
 * @param array<string, mixed> $ledger
 * @return array<string, mixed>
 */
function sealAnswers(
    string $dir,
    array $doc,
    array $binding,
    ?array $previous,
    array $ledger,
): array {
    $answers = extractAnswers($doc, $binding);
    if ($previous !== null) {
        demand($previous['answers'] === $answers, '独立解答は固定済みです');

        return $previous;
    }
    $sealedAt = new DateTimeImmutable();
    foreach ($answers as $answer) {
        demand(instant($answer['blind_answered_at']) <= $sealedAt, '固定前の独立解答日時が不正です');
    }
    $record = answerBinding($binding) + [
        'schema_version' => 'blind-answer-2.0', 'answer_record_id' => Text::uuid(),
        'sealed_at' => utc($sealedAt), 'answers' => $answers,
    ];
    bundle($dir, static fn(string $tmp) => writeRecord($tmp, 'answers', $record));
    confirmStage(dirname($dir), $ledger, 'answers', $record);

    return $record;
}

/**
 * @param array<string, mixed> $record
 * @param array<string, mixed> $binding
 * @return array<string, mixed>
 */
function readAnswers(array $record, array $binding): array
{
    $scope = answerBinding($binding);
    demand(array_intersect_key($record, $scope) === $scope, '固定解答の登録証跡・配布・対象版が一致しません');
    $answers = extractAnswers($record, $binding);
    $sealedAt = instant($record['sealed_at'] ?? null);
    demand($answers === $record['answers'], '固定解答の正規化結果が一致しません');
    foreach ($answers as $answer) {
        demand(instant($answer['blind_answered_at']) <= $sealedAt, '固定前の独立解答日時が不正です');
    }

    return $record;
}
