<?php
declare(strict_types=1);

namespace ContentToolkit;

/**
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function validation(array $in): array
{
    return ['status' => 'LOCAL_VALIDATED', 'questions' => count($in['records']),
        'held' => array_values(array_filter($in['records'], static fn($r) => $r['held'])),
        'warnings' => $in['warnings'], 'distribution' => $in['distribution'],
        'correct_positions' => $in['correct_positions'],
        'local_checks' => ['VAL-001','VAL-002','VAL-003','VAL-004','VAL-005','VAL-006','VAL-007',
            'VAL-008','VAL-009','VAL-010',
            'VAL-011','VAL-012','VAL-013','VAL-014','VAL-015','VAL-019','VAL-020'],
        'review_phase' => ['VAL-016','VAL-017','VAL-018'],
        'not_verified' => ['DB_REFERENCES','EXISTING_CONTENT_DUPLICATES','SEMANTIC_SIMILARITY','FACTS_AND_RIGHTS',
            'DEPLOYED_MEDIA','S050_DRY_RUN','DRAFT_OR_SCOPE_CHANGES','SERIOUS_INCIDENT_RECHECK',
            'S051_QUALITY_GATE','OWNER_PUBLICATION']];
}

/**
 * Import published counts from an explicitly supplied, environment-specific authoring-1 snapshot.
 *
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $state
 * @param array<string, mixed> $receipt
 * @return array<string, mixed>
 */
function publication(array $doc, array $state, string $env, array $receipt): array
{
    scoped($doc, $state, $env);
    demand(instant($doc['observed_at'] ?? null) >= instant($receipt['registered_at']), '公開確認日時が登録前です');
    $export = $doc['export'] ?? [];
    demand(
        ($export['format'] ?? null) === 'authoring-1'
            && is_array($export['questions'] ?? null) && array_is_list($export['questions'])
            && is_array($export['exam_questions'] ?? null) && array_is_list($export['exam_questions']),
        'authoring-1の版・収録一覧が必要です',
    );
    $active = [];
    foreach ($export['exam_questions'] as $row) {
        if (
            $row['certification'] === $state['config']['certification_code']
            && $row['exam'] === $state['config']['exam_version_code'] && $row['status'] === 'ACTIVE'
        ) {
            $active[$row['question'] . '/' . $row['version_no']] = true;
        }
    }
    $versions = [];
    foreach ($export['questions'] as $row) {
        if ($row['certification'] === $state['config']['certification_code']) {
            uniqueKey($versions, $row['code'] . '/' . $row['version_no'], $row);
        }
    }
    $published = $targets = [];
    foreach ($receipt['questions'] as $id => $q) {
        $key = $q['question_code'] . '/' . $q['version_no'];
        demand(
            isset($versions[$key]) && $versions[$key]['content_hash'] === $q['content_hash'],
            "$key 公開観測の版・ハッシュ不一致",
        );
        $targets[$id] = $q + ['status' => $versions[$key]['status'], 'active' => isset($active[$key])];
        if ($targets[$id]['active'] && $targets[$id]['status'] === 'PUBLISHED') {
            $published[] = $id;
        }
    }

    return receiptScope($receipt) + ['observed_at' => utc(instant($doc['observed_at'])),
        'targets' => $targets, 'published_ids' => $published];
}

/**
 * @param array<string, mixed> $state
 * @param array<string, mixed> $workflow
 * @return array<string, mixed>
 */
function overview(array $state, string $env, array $workflow): array
{
    $receipt = $workflow['receipt'];
    $observed = $workflow['publication'];
    $assessed = $workflow['assessments']['latest'];
    $relativeFile = static function (array $file) use ($env): array {
        $file['path'] = "$env/" . $file['path'];

        return $file;
    };
    $files = array_map($relativeFile, $workflow['assessments']['files']);
    $historicalFiles = array_map($relativeFile, $workflow['assessments']['historical_files']);
    $published = $observed['published_ids'] ?? [];
    $publishedSet = array_fill_keys($published, true);
    $coverage = $statuses = $scoreDistribution = [];
    foreach ($state['config']['syllabus'] as $unit) {
        $coverage[$unit['kind']][$unit['id']] = ['produced' => false, 'verified' => false,
            'published' => $observed ? false : null];
    }
    foreach ($state['records'] as $id => $record) {
        $status = $assessed[$id]['status'] ?? ($record['held'] ? 'HELD' : 'NOT_REVIEWED');
        $statuses[$status] = ($statuses[$status] ?? 0) + 1;
        if (isset($assessed[$id])) {
            $score = $assessed[$id]['score'];
            $scoreDistribution[$score] = ($scoreDistribution[$score] ?? 0) + 1;
        }
        foreach ($coverage as &$units) {
            foreach ($record['syllabus_ids'] as $unit) {
                if (isset($units[$unit])) {
                    $units[$unit]['produced'] = true;
                    $units[$unit]['verified'] = $units[$unit]['verified'] || $status === 'PASS';
                    if ($observed && isset($publishedSet[$id])) {
                        $units[$unit]['published'] = true;
                    }
                }
            }
        }
        unset($units);
    }
    $ratios = [];
    foreach ($coverage as $kind => $units) {
        foreach (['produced','verified','published'] as $phase) {
            $count = count(array_filter(array_column($units, $phase)));
            $known = $phase !== 'published' || $observed !== null;
            $ratios[$kind][$phase] = ['covered' => $known ? $count : null, 'total' => count($units),
                'percent' => $known ? round(100 * $count / count($units), 2) : null];
        }
    }
    $eligible = count(array_filter($state['records'], static fn($r) => !$r['held']));

    return ['environment' => $env, 'target' => $state['config']['target_count'],
        'evidence_state' => $observed ? 'PUBLICATION_OBSERVED' : ($receipt ? 'REGISTRATION_CONFIRMED' : 'NOT_VERIFIED'),
        'review_schema' => 'review-1.0',
            'observed_rule_versions' => array_values(array_unique(array_column($assessed, 'rule_version'))),
        'produced' => count($state['records']),
        'new_questions' => count(array_filter($state['records'], static fn($r) => $r['existing_code'] === null)),
        'revised_questions' => count(array_filter($state['records'], static fn($r) => $r['existing_code'] !== null)),
        'produced_versions' => count($state['records']),
        'registered_versions' => $receipt ? count($receipt['questions']) : null,
        'published_versions' => $observed ? count($published) : null,
        'locally_validated' => count($state['records']), 'eligible_for_package' => $eligible,
        'independent_pass' => $statuses['PASS'] ?? 0,
        'failed' => $statuses['FAIL'] ?? 0, 'held' => ($statuses['HELD'] ?? 0) + ($statuses['WARN'] ?? 0),
        'review_status_counts' => $statuses, 'registered' => $receipt ? count($receipt['questions']) : null,
        'published' => $observed ? count($published) : null, 'published_as_of' => $observed['observed_at'] ?? null,
        'owner_approval' => 'NOT_VERIFIED', 's050' => $receipt, 'reviews' => $assessed, 'review_files' => $files,
        'historical_review_files' => $historicalFiles,
        'score_distribution' => $scoreDistribution, 'distribution' => $state['distribution'],
        'coverage' => $ratios, 'syllabus' => $coverage];
}
