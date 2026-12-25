<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Drive\Aut017DriveCheck;
use App\Service\Drive\DriveFailure;
use Closure;
use TypeError;
use ValueError;

final class Aut017Evidence
{
    /**
     * Comparison-only recovery authenticates the authored originals and returns no registration candidates.
     *
     * @param array{manifest:array<string,mixed>,files:array<string,string>} $evidence
     * @param array{manifest:array<string,mixed>,files:array<string,string>}|null $completion
     * @param array<string,mixed> $issue Verified issue originals.
     * @param \Closure(): array<string, array<string, mixed>>|array<string, array<string, mixed>> $earlier Verified prior rows.
     * @return array<string,mixed>
     */
    public static function verify(
        array $evidence,
        ?array $completion,
        array $issue,
        array|Closure $earlier,
        bool $comparisonOnly = false,
    ): array {
        $manifest = $evidence['manifest'];
        $binding = $manifest['binding'];
        $files = $evidence['files'];
        $version = Aut017Groups::version($binding['quality_rule']);
        $groupContract = $version === 3;
        $single = $manifest['format'] === Aut017Archive::RESULT;
        if ($single) {
            $result = array_diff_key($manifest, ['files' => true]);
        } else {
            $result = Aut017Archive::document($files['result.json'], 'evidence', '#/$defs/result', $version);
            QueueDocument::check(Aut017Quality::same($result['binding'], $binding), 'aut017_binding');
        }
        QueueDocument::check($binding['verification'] === 'AI_WORK_PROCESS', 'aut017_simulated');
        QueueDocument::check(!isset($result['local_only']) && isset($files['inputs.json']), 'aut017_local_only');
        $inputs = Aut017Archive::document($files['inputs.json']);
        self::driveObservations($inputs, $binding, $issue);
        $request = $issue['request'];
        $policy = array_key_exists('request_zip_version', $issue) ? Aut017QualityContract::policy($request) : null;
        $directOfficial = $policy !== null && Aut017QualityContract::directOfficial($request);
        $visual = $groupContract || ($request['media_comparison'] ?? null) === Aut017ComparisonMedia::VERSION;
        $groups = Aut017Groups::membership($request['plan']);
        $started = $binding['request_acquired_at'] ?? $binding['started_at'];
        $sources = array_column($issue['authoring']['sources'], null, 'code');
        QueueDocument::check(
            Aut017Quality::same($inputs['support'] ?? null, $issue['support'])
            && Aut017Quality::same($inputs['comparison_incomplete'] ?? null, $issue['comparison']['incomplete'] ?? [])
            && count($result['slots']) === $binding['question_count'],
            'aut017_inputs',
        );
        $hasReviews = false;
        $mediaPaths = [];
        $authors = $reviewers = $history = $defects = $produced = $blind = $fixed = $opened = [];
        foreach ($files as $path => $bytes) {
            if (!preg_match('~\Aslots/([0-9]+)/([12])\.json\z~', $path, $parts)) {
                continue;
            }
            $number = (int)$parts[1];
            $revision = (int)$parts[2];
            $record = Aut017Archive::document($bytes);
            QueueDocument::check(
                $number <= $binding['question_count'] && ($record['revision'] ?? null) === $revision,
                'aut017_slots',
            );
            $plan = $request['plan'][$number - 1];
            if (isset($record['shared_material'])) {
                QueueDocument::check(
                    $groupContract && isset($plan['group'], $record['question']),
                    'aut017_shared_material',
                );
                $paths = Aut017Groups::verifyMaterial($record, $binding, $plan['group']['id'], $files);
                array_push($mediaPaths, ...$paths);
            }
            if (isset($record['figures'])) {
                QueueDocument::check(($plan['media'] ?? null) === Aut017Media::REQUIRED, 'aut017_media_plan');
                Aut017Quality::project($record, $request, $plan);
                $paths = Aut017Media::verify($record, $record['author']['output'], $binding, $number, $files);
                $mediaPaths = [...$mediaPaths, ...$paths];
            } else {
                QueueDocument::check(
                    !isset($record['question']) || ($plan['media'] ?? null) !== Aut017Media::REQUIRED
                        || !empty($record['shared_material']['figures']),
                    'aut017_media_plan',
                );
            }
            $history[$number][$revision] = $record;
            $hasReviews = $hasReviews || isset($record['review']) || isset($record['comparison']);
            if (isset($record['author'])) {
                $authors[Aut017Quality::event($record['author'], $started)] = true;
            }
            if (isset($record['blind']['question_id'])) {
                $group = $groups === [] ? intdiv($number - 1, 10) : $number;
                $ident = $record['blind']['question_id'];
                QueueDocument::check(!isset($blind[$revision][$group][$ident]), 'aut017_context');
                $blind[$revision][$group][$ident] = $record['blind'];
            }
            if (isset($record['answer']['response'])) {
                $answer = $record['answer']['response'];
                $fixed[$revision][] = $record['answer']['fixed_at'];
                if (isset($record['disclosure'])) {
                    $opened[$revision][] = $record['disclosure']['disclosed_at'];
                }
                $reviewers[$number][$revision] = Aut017Quality::event($answer, $started);
            }
            foreach (($record['defects'] ?? []) as $defect) {
                $key = [$defect['scope'] === 'ITEM' ? $number : null, $defect['id']];
                $defects[ImportPackage::digest($key)] = true;
                QueueDocument::check(
                    $defect['scope'] === 'ITEM' || $result['batch_hold'] !== null,
                    'aut017_batch_defect',
                );
            }
            foreach (($record['review']['output']['major_defects'] ?? []) as $defect) {
                QueueDocument::check(
                    $defect['scope'] === 'ITEM' || $result['batch_hold'] !== null,
                    'aut017_batch_defect',
                );
            }
        }
        Aut017Groups::verifyRounds($groups, $history);
        $retries = Aut017Groups::retries($groups, $history);
        $imageFiles = array_filter($files, Aut017Media::path(...), ARRAY_FILTER_USE_KEY);
        QueueDocument::check(count($imageFiles) === count(array_unique($mediaPaths))
            && !array_diff(array_keys($imageFiles), $mediaPaths), 'aut017_media_reference');
        $contexts = [];
        foreach ($reviewers as $number => $revisions) {
            foreach ($revisions as $revision => $context) {
                $record = $history[$number][$revision] ?? [];
                $response = $record['answer']['response'];
                $group = $groups === [] ? intdiv($number - 1, 10) : $number;
                $blindHash = ImportPackage::digest($blind[$revision][$group] ?? []);
                $round = [$revision, $group, $response['input_sha256'], $response['sent_at'], $response['received_at']];
                QueueDocument::check(!isset($authors[$context])
                    && $blindHash === $response['input_sha256']
                    && (!isset($contexts[$context]) || $contexts[$context] === $round), 'aut017_context');
                $contexts[$context] = $round;
            }
        }
        foreach ($opened as $revision => $instants) {
            $lastFix = array_reduce($fixed[$revision] ?? [], static function (?string $latest, string $value): string {
                return $latest === null || AutContentPackage::instant($latest) < AutContentPackage::instant($value)
                    ? $value : $latest;
            });
            QueueDocument::check($lastFix !== null, 'aut017_context');
            foreach ($instants as $disclosedAt) {
                Aut017Quality::sequence($lastFix, $disclosedAt);
            }
        }
        $counts = array_fill_keys(['PASS', 'HELD', 'FAIL', 'UNPRODUCED'], 0);
        $accepted = $questions = $inclusions = $producedRevisions = $firstProduced = [];
        $states = [];
        foreach ($request['plan'] as $plan) {
            $number = $plan['number'];
            $revisions = $history[$number] ?? [];
            $final = $revisions[2] ?? $revisions[1] ?? [];
            $state = $final['state'] ?? 'UNPRODUCED';
            $authored = isset($revisions[1]['author']) || isset($final['author']);
            if ($result['batch_hold'] !== null) {
                $state = $authored ? 'HELD' : 'UNPRODUCED';
            } elseif ($state === 'UNPRODUCED' && $authored) {
                $state = 'HELD';
            }
            $states[$number] = $state;
        }
        $states = Aut017Groups::states($groups, $states);
        foreach ($result['slots'] as $i => $slot) {
            $number = $i + 1;
            $revisions = $history[$number] ?? [];
            $plan = $request['plan'][$i];
            QueueDocument::check(
                $slot['number'] === $number && $plan['number'] === $number
                && (!isset($revisions[2]) || ($retries[$number] ?? (($revisions[1]['state'] ?? null) === 'FAIL'))),
                'aut017_slots',
            );
            if (isset($retries[$number]) && isset($revisions[2])) {
                foreach ($groups[$plan['group']['id']] as $member) {
                    QueueDocument::check(isset($history[$member][2]), 'aut017_slots');
                }
            }
            $final = $revisions[2] ?? $revisions[1] ?? [];
            $initial = $revisions[1] ?? [];
            if (isset($revisions[2]['author'])) {
                Aut017Quality::sequence(
                    $initial['comparison']['event']['received_at'] ?? $initial['review']['received_at']
                        ?? $initial['author']['received_at'] ?? $started,
                    $final['author']['sent_at'],
                );
                QueueDocument::check(
                    isset($plan['group']) || !isset($initial['question_sha256'], $final['question_sha256'])
                    || $initial['question_sha256'] !== $final['question_sha256'] || $slot['state'] === 'FAIL',
                    'aut017_revision',
                );
            }
            foreach ([1, 2] as $revision) {
                $record = $revisions[$revision] ?? [];
                $draft = $record['author']['output'] ?? [];
                try {
                    AutEvidenceVerification::duplicateKey($draft);
                } catch (AdminDenied) {
                    continue;
                }
                $producedRevisions[$number] = $revision;
                $comparisonDraft = $draft;
                if ($visual) {
                    unset($comparisonDraft['comparison_media'], $comparisonDraft['comparison_version']);
                }
                if (isset($record['figures'])) {
                    $comparisonDraft = $record['question'];
                    if ($visual) {
                        $comparisonDraft['comparison_version'] = [
                            'local_id' => $comparisonDraft['local_id'], 'revision' => $revision,
                            'sha256' => $record['question_sha256'],
                        ];
                    }
                    foreach ($record['figures'] as $index => $figure) {
                        $comparisonDraft['comparison_media'][] = [
                            'sha256' => $figure['bytes']['sha256'], 'data' => $draft['figures'][$index]['data'],
                        ];
                    }
                }
                if (isset($plan['group'])) {
                    $comparisonDraft = Aut017Groups::comparisonDraft($comparisonDraft, $record);
                }
                $produced[$number] = $comparisonDraft + [
                    'learning_goal' => $request['settings']['allocations'][$plan['allocation'] - 1]['learning_goal'],
                ];
                if ($revision === 1) {
                    $firstProduced[$number] = $produced[$number];
                }
            }
            if (isset($final['question']) && ($final['state'] ?? null) !== 'PASS') {
                Aut017Quality::project($final, $request, $plan);
            }
            $state = $states[$number];
            QueueDocument::check($state === $slot['state']
                && ($state === 'UNPRODUCED' || isset($initial['author']) || isset($final['author'])), 'aut017_slots');
            $counts[$state]++;
            if ($state === 'PASS') {
                QueueDocument::check($slot['reason'] === null && isset($produced[$number]), 'aut017_slots');
                $questions[] = $final['question'] ?? null;
                $inclusions[] = $final['inclusion'] ?? null;
                $accepted[$number] = $final;
            }
        }
        QueueDocument::check(
            Aut017Quality::same($result['counts'], $counts)
            && $result['quality_summary']['detected_major_defects'] === count($defects)
            && Aut017Quality::same($result['quality_summary']['residual_major_defects'], [
                    'passed' => $counts['PASS'] ? 0 : null, 'publication' => null, 'registration' => null,
                ]),
            'aut017_counts',
        );
        QueueDocument::check(Aut017Quality::same(
            $inputs['local_rows'] ?? null,
            array_map(ImportPackage::digest(...), $produced),
        ), 'aut017_duplicate');
        $stageInputs = new Aut017Inputs($binding, $request, $sources, $history, $policy);
        $stageInputs->verifyAuthors();
        $official = [];
        if ($directOfficial && ($authors || $hasReviews || $accepted)) {
            $official = Aut017Quality::official(
                $inputs,
                $request['settings']['official_references'],
                $sources,
                $started,
                strict: true,
                direct: true,
            );
            foreach ($history as $revisions) {
                foreach ($revisions as $record) {
                    if (isset($record['author'])) {
                        Aut017Quality::sequence(
                            $inputs['official_observation']['checked_at'],
                            $record['author']['sent_at'],
                        );
                    }
                }
            }
        }
        if ($comparisonOnly) {
            return compact('result', 'produced', 'producedRevisions');
        }
        $errors = $verified = $originals = $declarations = [];
        if ($hasReviews || $accepted) {
            if (!$directOfficial) {
                $official = Aut017Quality::official(
                    $inputs,
                    $request['settings']['official_references'],
                    $sources,
                    $started,
                    strict: $policy !== null,
                );
                $officialContext = Aut017Quality::event($inputs['official_observation'], $started);
                QueueDocument::check(
                    !isset($contexts[$officialContext]) && !isset($authors[$officialContext]),
                    'aut017_context',
                );
            }
            $prior = $earlier instanceof Closure ? $earlier() : $earlier;
            [$shared, $originals] = self::population($issue, $inputs, $prior);
            $project = static fn(array $row): array => Aut017Comparison::projection(
                $visual ? Aut017ComparisonMedia::produced($row) : $row,
                $version >= 2,
                $groupContract,
            );
            $local = array_map($project, $produced);
            $first = array_map($project, $firstProduced);
            $declarations = $stageInputs->verifyReviews(
                $shared,
                $first,
                $local,
                $official,
                $result['batch_hold'] === null,
            );
        }
        if ($accepted) {
            QueueDocument::check(($single || $completion !== null) && $result['batch_hold'] === null
                && !isset($inputs['unconfirmed_event']), 'aut017_binding');
            $assets = $questionGroups = $groupByNumber = [];
            foreach ($accepted as $record) {
                foreach ([...($record['figures'] ?? []), ...($record['shared_material']['figures'] ?? [])] as $figure) {
                    $asset = $figure['asset'];
                    $assets[$asset['file']] = $asset;
                }
            }
            foreach ($groups as $id => $members) {
                if (isset($accepted[$members[0]])) {
                    $group = Aut017Groups::projection($binding, $id, $members, $accepted);
                    $questionGroups[] = $group;
                    foreach ($members as $number) {
                        $groupByNumber[$number] = $group;
                    }
                }
            }
            if ($single) {
                $images = array_intersect_key($imageFiles, $assets);
                QueueDocument::check(count($images) <= 100, 'capacity');
                Aut017Archive::projectContent(
                    $binding,
                    $questions,
                    $inclusions,
                    $groupContract ? $questionGroups : null,
                    array_values($assets),
                    $images,
                );
            } else {
                $images = array_filter($completion['files'], Aut017Media::path(...), ARRAY_FILTER_USE_KEY);
                $content = Aut017Archive::content($completion['files']['content.json'], $images, $groupContract)->data;
                QueueDocument::check(
                    Aut017Quality::same(array_values($assets), $content['media_assets'] ?? [])
                    && !array_diff_key($assets, $images) && !array_diff_key($images, $assets)
                    && count(array_intersect_assoc($images, $imageFiles)) === count($images),
                    'aut017_media_completion',
                );
                QueueDocument::check(
                    Aut017Quality::same($completion['manifest']['binding'], $binding)
                    && $completion['manifest']['passed_slots'] === array_keys($accepted)
                    && $content['manifest']['package_id'] === $binding['attempt_id']
                    && $content['manifest']['created_at'] === $binding['started_at']
                    && $content['manifest']['created_by'] === 'shikakumo-preregistration'
                    && $content['manifest']['schema_version'] === ($groupContract ? '1.1' : '1.0')
                    && count($content) === 3 + (int)($assets !== []) + (int)$groupContract
                    && Aut017Quality::same($content['question_groups'] ?? [], $questionGroups)
                    && Aut017Quality::same($content['questions'], $questions)
                    && Aut017Quality::same($content['exam_questions'], $inclusions),
                    'aut017_completion',
                );
            }
            foreach ($accepted as $number => $row) {
                try {
                    if (!$directOfficial) {
                        Aut017Quality::sequence(
                            $inputs['official_observation']['received_at'],
                            $row['author']['sent_at'],
                        );
                    }
                    [$question, $inclusion] = Aut017Quality::project($row, $request, $request['plan'][$number - 1]);
                    $plan = $request['plan'][$number - 1];
                    $peers = Aut017Groups::reviewPeers(
                        $groups[$plan['group']['id'] ?? ''] ?? [],
                        $history,
                        $row['revision'],
                    );
                    $context = Aut017Quality::review($row, $question, $sources, $authors, $started, $peers, $policy);
                    $comparison = $row['comparison'] ?? [];
                    $event = $comparison['event'] ?? [];
                    QueueDocument::check(Aut017Quality::event($event, $started) === $context, 'aut017_context');
                    Aut017Quality::sequence($row['disclosure']['disclosed_at'], $event['sent_at']);
                    if (isset($row['initial_comparison'])) {
                        Aut017Quality::sequence($row['review']['received_at'], $event['sent_at']);
                        if ($policy !== null) {
                            $initial = $row['initial_comparison']['event'] ?? [];
                            QueueDocument::check(
                                Aut017Quality::event($initial, $started) === $context
                                && $row['review']['received_at'] === $initial['received_at']
                                && $row['review']['input_sha256'] === $initial['input_sha256'],
                                'aut017_context',
                            );
                            Aut017Quality::sequence($row['disclosure']['disclosed_at'], $initial['sent_at']);
                            Aut017Comparison::verifyOfficial($initial, $official);
                        }
                    } else {
                        QueueDocument::check($row['review']['received_at'] === $event['received_at']
                            && $row['review']['input_sha256'] === $event['input_sha256'], 'aut017_context');
                    }
                    $declaration = $declarations[$number] ?? null;
                    QueueDocument::check($declaration !== null, 'aut017_input_hash');
                    Aut017Comparison::verify(
                        $comparison,
                        $declaration['matches'],
                        $declaration['fingerprints'],
                        $official,
                        $declaration['media_evidence'] ?? [],
                    );
                    $slotAssets = array_column(
                        [...($row['figures'] ?? []), ...($row['shared_material']['figures'] ?? [])],
                        'asset',
                    );
                    $slotImages = array_intersect_key(
                        $images,
                        array_fill_keys(array_column($slotAssets, 'file'), true),
                    );
                    $verified[$number] = compact('question', 'inclusion', 'row', 'slotAssets', 'slotImages');
                    if (isset($groupByNumber[$number])) {
                        $verified[$number]['group'] = $groupByNumber[$number];
                    }
                } catch (DriveFailure | AdminDenied | TypeError | ValueError $error) {
                    $category = $error instanceof DriveFailure ? $error->category : 'aut017_quality';
                    if (in_array($category, ['aut017_context', 'aut017_timeline'], true)) {
                        throw new DriveFailure($category);
                    }
                    $errors[$number] = $category;
                }
            }
        } elseif (!$single) {
            QueueDocument::check($completion === null && $manifest['completion'] === null, 'aut017_completion');
        }

        foreach ($groups as $members) {
            $valid = array_intersect_key($verified, array_fill_keys($members, true));
            if ($valid !== [] && count($valid) < count($members)) {
                foreach ($valid as $number => $_) {
                    unset($verified[$number]);
                    $errors[$number] = 'aut017_group_held';
                }
            }
        }

        return compact('result', 'verified', 'counts', 'errors', 'produced', 'producedRevisions', 'originals')
            + ['groups' => $groups];
    }

    /**
     * @param array<string,mixed> $inputs
     * @param array<string,mixed> $binding
     * @param array<string,mixed> $issue
     */
    private static function driveObservations(array $inputs, array $binding, array $issue): void
    {
        $environment = $binding['environment'];
        $single = isset($issue['request_zip_version']);
        $targets = $single ? ['request_zip' => [
            'request_zip', 'aut017-requests.zip', 'application/zip', $issue['request_zip_version'],
        ]] : [
            'queue' => ['queue', 'aut017-queue.json', 'application/json', $issue['queue_version']],
            'day' => ['day_zip', 'aut017-requests.zip', 'application/zip', $binding['originals']['day_zip']['version']],
        ];
        if ($single) {
            QueueDocument::check(
                is_array($inputs['drive_observation'] ?? null)
                && array_keys($inputs['drive_observation']) === ['request_zip'],
                'aut017_inputs',
            );
        }
        foreach ($targets as $key => [$kind, $name, $mime, $version]) {
            $fixed = $binding['originals'][$kind];
            $observed = $inputs['drive_observation'][$key] ?? null;
            QueueDocument::check(
                is_array($observed) && array_is_list($observed) && count($observed) === 2,
                'aut017_inputs',
            );
            $base = match ($kind) {
                'queue' => $issue['queue_base_version'] ?? null,
                'request_zip' => $issue['request_zip_base_version'],
                default => null,
            };
            $last = null;
            foreach ($observed as $file) {
                $fields = [
                    'id' => ($file['id'] ?? null) === $fixed['file_id'],
                    'name' => ($file['name'] ?? null) === $name,
                    'mimeType' => ($file['mimeType'] ?? null) === $mime,
                    'parents' => ($file['parents'] ?? null) === [$issue['source_folder']],
                    'trashed' => ($file['trashed'] ?? false) === false,
                    'environment' => ($file['properties']['workbooks_environment'] ?? $environment) === $environment,
                    'size' => !isset($file['size']) || (string)$file['size'] === (string)$fixed['size'],
                    'sha256Checksum' => !isset($file['sha256Checksum']) || $file['sha256Checksum'] === $fixed['sha256'],
                ];
                $current = $file['version'] ?? null;
                if ($base !== null) {
                    $fields['version'] = $current !== $base;
                }
                $mismatches = array_keys(array_filter($fields, static fn(bool $matches): bool => !$matches));
                if ($mismatches !== []) {
                    Aut017DriveCheck::reject(
                        'receipt-observations',
                        $key,
                        $last ?? $base ?? $version,
                        $current,
                        $mismatches,
                        'aut017_inputs',
                    );
                }
                if ($current !== null) {
                    Aut017DriveCheck::requireMatch(
                        'receipt-observations',
                        $key,
                        ['id' => $fixed['file_id'], 'version' => $last ?? ($single ? $version : $base ?? $version)],
                        ['id' => $file['id'], 'version' => $current],
                        'aut017_inputs',
                    );
                    if ($last !== null && $last !== $current) {
                        foreach (['size', 'sha256Checksum'] as $field) {
                            if (!isset($observed[0][$field], $observed[1][$field])) {
                                $mismatches[] = $field;
                            }
                        }
                        if ($mismatches !== []) {
                            Aut017DriveCheck::reject(
                                'receipt-observations',
                                $key,
                                $last,
                                $current,
                                $mismatches,
                                'aut017_inputs',
                            );
                        }
                    }
                    $last = $current;
                }
            }
            if ($kind !== 'day_zip' && $last !== ($fixed['version'] ?? null)) {
                Aut017DriveCheck::reject(
                    'receipt-binding',
                    $kind,
                    $fixed['version'] ?? null,
                    $last,
                    ['version'],
                    'aut017_inputs',
                );
            }
        }
    }

    /**
     * @param array<string,mixed> $issue
     * @param array<string,mixed> $inputs
     * @param array<string,array<string,mixed>> $earlier
     * @return array{array<string,array<string,mixed>>,array<string,string>}
     */
    private static function population(array $issue, array $inputs, array $earlier): array
    {
        $shared = $originals = [];
        $groupContract = $issue['request']['quality_rule'] === Aut017Groups::RULE;
        $withMedia = $groupContract || $issue['request']['quality_rule'] === Aut017Media::RULE;
        $visual = $groupContract || ($issue['request']['media_comparison'] ?? null) === Aut017ComparisonMedia::VERSION;
        $materials = Aut017Groups::registeredMaterials($groupContract ? $issue['authoring']['question_groups'] : []);
        $assets = $issue['authoring']['media_assets'] ?? [];
        $hashes = $withMedia && !$visual ? array_column($assets, 'sha256', 'code') : [];
        $catalog = $visual ? array_column($assets, null, 'code') : [];
        $registry = $visual ? Aut017ComparisonMedia::registry($issue['comparison']['registered_images'] ?? []) : [];
        $issuedRows = ['registered' => $issue['authoring']['questions'], 'prior' => $issue['comparison']['rows']];
        foreach ($issuedRows as $kind => $rows) {
            foreach ($rows as $i => $row) {
                $identity = $kind . '/' . ($i + 1);
                if ($kind === 'registered') {
                    $originals[$row['code'] . '/' . $row['version_no']] =
                        ImportPackage::digest(Aut017Comparison::projection($row));
                    $materialId = $row['certification'] . '/' . $row['code'] . '/' . $row['version_no'];
                    if (isset($materials[$materialId])) {
                        $row['shared_material'] = $materials[$materialId];
                        unset($materials[$materialId]);
                    }
                    if (
                        $visual && ($groupContract || !empty($row['media']))
                        && QueueDocument::digest($row['content_hash'])
                    ) {
                        $originals[$row['code'] . '/' . $row['version_no']] = 'version:' . $row['content_hash'];
                    }
                    $row = $visual ? Aut017ComparisonMedia::registered($row, $catalog, $registry)
                        : Aut017Comparison::addImageHashes($row, $hashes);
                } elseif ($visual) {
                    $row = Aut017ComparisonMedia::produced($row);
                }
                $shared[$identity] = Aut017Comparison::projection($row, $withMedia, $groupContract);
            }
        }
        QueueDocument::check($materials === [], 'aut017_shared_material');
        $prior = count($issue['comparison']['rows']);
        foreach ($earlier as $id => $row) {
            $shared[$id] = Aut017Comparison::projection(
                $visual ? Aut017ComparisonMedia::produced($row) : $row,
                $withMedia,
                $groupContract,
            );
        }
        QueueDocument::check(Aut017Quality::same($inputs['population'] ?? null, [
            'method' => $groupContract ? Aut017Groups::METHOD : ($visual ? Aut017ComparisonMedia::METHOD
                : ($withMedia ? Aut017Comparison::MEDIA_METHOD : Aut017Comparison::METHOD)),
            'count' => count($shared),
            'sha256' => ImportPackage::digest(array_map(ImportPackage::digest(...), $shared)),
            'registered' => count($issue['authoring']['questions']),
            'prior' => $prior,
            'earlier_same_day' => count($earlier),
        ]), 'aut017_population');

        return [$shared, $originals];
    }
}
