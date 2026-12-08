<?php
declare(strict_types=1);

namespace ContentToolkit;

use App\Service\Content\ImportPackage;
use App\Service\Content\QuestionContent;
use App\Service\Question\Question;
use App\Service\Question\QuestionMarkdown;
use App\Service\SearchText;

/**
 * @param array<string, list<array<string, mixed>>> $masters
 * @param array<string, mixed> $config
 * @return array<string, array<string, array<string, mixed>>>
 */
function catalog(array $masters, array $config): array
{
    $index = [];
    $cert = $config['certification_code'];
    $exam = $config['exam_version_code'];
    foreach (ImportPackage::SECTIONS as $section) {
        $index[$section] = [];
        foreach ($masters[$section] ?? [] as $row) {
            uniqueKey($index[$section], $row['code'], $row);
            if ($section === 'certifications') {
                demand($row['code'] === $cert, '資格マスタが対象外です');
            }
            if ($section === 'exam_versions') {
                demand($row['code'] === $exam, '試験版マスタが対象外です');
            }
            if (isset($row['certification'])) {
                demand($row['certification'] === $cert, 'マスタの資格が対象外です');
            }
            if (isset($row['exam'])) {
                demand($row['exam'] === $exam, '分野の試験版が対象外です');
            }
            if (isset($row['parent'])) {
                demand($row['parent'] !== $row['code'] && isset($index[$section][$row['parent']]), '親を先に定義してください');
            }
            foreach (['url','official_url'] as $field) {
                if (isset($row[$field])) {
                    demand(QuestionMarkdown::isAllowedLink($row[$field]), '許可されないURL');
                }
            }
            foreach (['categories' => 'categories', 'knowledge' => 'knowledge_items'] as $field => $target) {
                foreach ($row[$field] ?? [] as $linked) {
                    demand(isset($index[$target][$linked]), "$section/$linked 参照不整合");
                }
            }
            foreach ($row['sources'] ?? [] as $ref) {
                demand(isset($index['sources'][$ref['code']]), 'マスタの根拠資料が未定義');
            }
            if ($section === 'certifications') {
                $aliases = array_map(SearchText::normalize(...), $row['aliases'] ?? []);
                demand(
                    $row['code'] !== 'search' && count($aliases) === count(array_unique($aliases)),
                    '資格コードまたは正規化別名の重複',
                );
            }
            if (isset($row['valid_from'], $row['valid_to'])) {
                demand($row['valid_from'] <= $row['valid_to'], '試験版の期間が逆転しています');
            }
        }
    }
    demand(isset($index['certifications'][$cert], $index['exam_versions'][$exam]), '資格・試験版が未定義');

    return $index;
}

/**
 * @param array<string, mixed> $q
 * @return array<string, mixed>
 */
function convert(array $q): array
{
    $choices = [];
    $codes = array_column($q['choices'], 'code');
    $correct = $q['correct_choice_codes'];
    demand(count($codes) === count(array_unique($codes)) && !array_diff($correct, $codes), '選択肢または正解コード不整合');
    $type = $q['question_type'] === 'TRUE_FALSE' ? 'SINGLE' : $q['question_type'];
    demand($q['question_type'] !== 'TRUE_FALSE' || count($codes) === 2, '正誤式は2択です');
    $required = $q['required_selection_count'] ?? null;
    demand(count($codes) <= 20 && Question::validSelection($type, count($correct), $required), '正解数・指定選択数不整合');
    foreach ($q['choices'] as $choice) {
        $choices[] = $choice + ['is_correct' => in_array($choice['code'], $correct, true)];
    }
    $sources = [];
    foreach ($q['references'] as $ref) {
        $sources[] = ['code' => $ref['source_code'], 'purpose' => $ref['purpose'],
            'reference_location' => $ref['reference_location']];
    }
    demand((bool)array_intersect(['ANSWER','EXPLANATION'], array_column($sources, 'purpose')), '問題版の正解・解説の根拠が必要です');
    if (isset($q['update'])) {
        demand($q['version_no'] > 1, '更新には新版を指定してください');
        $identity = $q['update'] + ['update' => true];
    } else {
        demand($q['version_no'] === 1, '新規問題は版1です');
        $identity = ['local_id' => $q['question_code']];
    }

    return $identity + [
        'version_no' => $q['version_no'], 'certification' => $q['certification_code'],
            'knowledge' => $q['knowledge_item_code'],
        'question_type' => $type, 'difficulty' => $q['difficulty'], 'required_selection_count' => $required,
        'shuffle_enabled' => $q['shuffle_enabled'], 'body' => $q['body'], 'choices' => $choices,
        'explanation' => $q['explanation'], 'sources' => $sources, 'media' => $q['media'] ?? [],
    ];
}

/**
 * Mirror the ordered projections in QuestionContent::read/hash for an offline prediction.
 *
 * @param array<string, mixed> $row
 * @param array<string, array<string, mixed>> $assets
 */
function prediction(array $row, array $assets): string
{
    $content = array_intersect_key($row, array_flip(['knowledge','question_type','difficulty',
        'required_selection_count',
        'shuffle_enabled','body','explanation','choices','sources','media']));
    usort($content['sources'], static fn($a, $b) => strcmp($a['code'], $b['code'])
        ?: strcmp($a['reference_location'], $b['reference_location']) ?: strcmp($a['purpose'], $b['purpose']));
    sort($content['media'], SORT_STRING);
    $content['media_metadata'] = [];
    foreach ($content['media'] as $code) {
        $asset = $assets[$code];
        $content['media_metadata'][] = ['code' => $code, 'digest' => null, 'alt_text' => null,
            'media_type' => 'VIDEO',
            'external_provider' => $asset['external_provider'], 'external_media_id' => $asset['external_media_id'],
            'rights_notes' => $asset['rights_notes']];
    }

    return ImportPackage::digest(['version' => 1, 'content' => $content]);
}

/**
 * @param array<string, mixed> $row
 * @param array<string, array<string, mixed>> $assets
 * @return list<string>
 */
function mediaChecks(array $row, array $assets): array
{
    $images = $videos = [];
    foreach ($row['media'] as $code) {
        demand(isset($assets[$code]), "媒体 $code が未定義");
        if (isset($assets[$code]['file'])) {
            $images[$code] = ['url' => '/admin/questions/media/1/' . $code, 'alt' => $assets[$code]['alt_text']];
        } else {
            $videos[] = $code;
        }
    }
    $prompt = [$row['body'], ...array_column($row['choices'], 'body')];
    $feedback = [$row['explanation'], ...array_column($row['choices'], 'explanation')];
    foreach ([[$prompt, []], [$feedback, $videos]] as [$fields, $allowed]) {
        $parser = new QuestionMarkdown($images, $allowed);
        foreach ($fields as $field) {
            demand(!$parser->render($field)['violations'], 'Markdown・媒体参照が不正です');
        }
    }

    return $images ? ['CNT-123'] : [];
}

/**
 * @param array<string, mixed> $release
 * @param array<string, list<array<string, mixed>>> $sections
 * @return array<string, mixed>
 */
function packageData(array $release, string $uuid, array $sections): array
{
    $sections = array_filter($sections);

    return ['manifest' => ['package_id' => $uuid, 'schema_version' => '1.0', 'created_by' => $release['created_by'],
        'created_at' => $release['created_at'], 'files' => ['content.json'],
            'expected_counts' => array_map('count', $sections)]] + $sections;
}

/**
 * @return array<string, mixed>
 */
function production(string $configPath, string $sourcePath): array
{
    $rawConfig = bytes($configPath, CONFIG_LIMIT);
    $rawSource = bytes($sourcePath, SOURCE_LIMIT);
    $config = schema($rawConfig, 'config');
    $source = schema($rawSource, 'production');
    $masters = $source['masters'];
    instant($source['release']['created_at']);
    $catalog = catalog($masters, $config);
    $planKeys = [
        'domain_code' => array_keys($catalog['exam_domains']),
        'knowledge_item_code' => array_keys($catalog['knowledge_items']),
        'difficulty' => ['BASIC', 'STANDARD', 'ADVANCED'],
        'question_type' => ['SINGLE', 'MULTIPLE', 'TRUE_FALSE'],
    ];
    foreach ($config['plan'] as $field => $targets) {
        demand(!array_diff(array_keys($targets), $planKeys[$field]), "$field 出題計画に未定義の区分があります");
    }
    $updates = array_column(array_column($source['questions'], 'update'), 'code');
    $syllabus = [];
    foreach ($config['syllabus'] as $unit) {
        uniqueKey($syllabus, $unit['id'], $unit['kind']);
    }
    $questions = $inclusions = $records = $warnings = $positions = $digests = $bodies = $distribution = $targets = [];
    foreach ($source['questions'] as $q) {
        $id = $q['question_code'];
        demand(!isset($records[$id]), "制作ID重複 $id");
        demand($q['certification_code'] === $config['certification_code']
            && $q['exam_version_code'] === $config['exam_version_code'], "$id 資格・試験版不一致");
        demand(isset(
            $catalog['exam_domains'][$q['domain_code']],
            $catalog['knowledge_items'][$q['knowledge_item_code']],
        ), "$id 分野・知識未定義");
        demand(in_array(
            $q['knowledge_item_code'],
            $catalog['exam_domains'][$q['domain_code']]['knowledge'] ?? [],
            true,
        ), "$id 分野と知識の関連が未定義");
        demand(!array_diff($q['syllabus_ids'], array_keys($syllabus)), "$id シラバス項目未定義");
        foreach ($q['references'] as $ref) {
            demand(isset($catalog['sources'][$ref['source_code']]), "$id 資料未定義");
        }
        $row = convert($q);
        demand(!isset($row['local_id']) || !in_array($row['local_id'], $updates, true), "$id は更新対象と衝突します");
        $target = $row['code'] ?? $id;
        uniqueKey($targets, $target, true);
        $digest = QuestionContent::registrationDigest($row);
        demand(!isset($digests[$digest]), "$id 完全一致重複 " . ($digests[$digest] ?? ''));
        $digests[$digest] = $id;
        $body = preg_replace('/\s+/u', '', SearchText::normalize($row['body']));
        if (isset($bodies[$body])) {
            $warnings[] = ['check' => 'VAL-011', 'candidates' => [$bodies[$body], $id]];
        }
        $bodies[$body] = $id;
        foreach ($row['choices'] as $i => $choice) {
            if ($choice['is_correct']) {
                $positions[$i + 1] = ($positions[$i + 1] ?? 0) + 1;
            }
        }
        foreach (['domain_code','knowledge_item_code','difficulty','question_type'] as $field) {
            $bucket = $q[$field];
            $distribution[$field][$bucket] = ($distribution[$field][$bucket] ?? 0) + 1;
        }
        $held = mediaChecks($row, $catalog['media_assets']);
        if ($q['production_metadata']['practice_only']) {
            $held[] = 'CNT-124';
        }
        $records[$id] = ['production_id' => $id, 'local_id' => $row['local_id'] ?? null,
            'version_no' => $q['version_no'],
            'existing_code' => $row['code'] ?? null, 'comparison_hash' => $digest,
            'predicted_content_hash' => $held ? null : prediction($row, $catalog['media_assets']),
            'held' => $held, 'syllabus_ids' => $q['syllabus_ids']];
        if (!$held) {
            $questions[] = $row;
            $inclusions[] = ['certification' => $row['certification'], 'exam' => $config['exam_version_code'],
                'question' => $row['code'] ?? $id, 'version_no' => $q['version_no'],
                    'sort_order' => $q['sort_order'], 'domains' => [$q['domain_code']]];
        }
    }
    foreach ($config['plan'] as $field => $expected) {
        if ($expected != ($distribution[$field] ?? [])) {
            $warnings[] = ['check' => 'PLAN', 'field' => $field, 'expected' => $expected,
                'observed' => $distribution[$field] ?? []];
        }
    }
    if ($positions && max($positions) / array_sum($positions) > 0.5) {
        $warnings[] = ['check' => 'VAL-012', 'correct_positions' => $positions];
    }
    if (count($records) !== $config['target_count']) {
        $warnings[] = ['check' => 'TARGET_COUNT', 'target' => $config['target_count'],
            'produced' => count($records)];
    }
    // Local image bytes never enter a registration artifact pending CNT-123.
    $masters['media_assets'] = array_values(array_filter(
        $masters['media_assets'] ?? [],
        static fn($a) => !isset($a['file']),
    ));
    $sections = $masters + ['questions' => $questions, 'exam_questions' => $inclusions];
    verifyPackage(packageData($source['release'], '00000000-0000-4000-8000-000000000000', $sections));

    return ['config' => $config, 'release' => $source['release'], 'sections' => $sections, 'records' => $records,
        'distribution' => $distribution, 'warnings' => $warnings, 'correct_positions' => $positions,
        'source_sha256' => hash('sha256', $rawSource), 'config_sha256' => hash('sha256', $rawConfig)];
}
