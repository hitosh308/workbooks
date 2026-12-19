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
        $result = Aut017Archive::document($files['result.json'], 'evidence', '#/$defs/result');
        QueueDocument::check(Aut017Quality::same($result['binding'], $binding), 'aut017_binding');
        QueueDocument::check($binding['verification'] === 'AI_WORK_PROCESS', 'aut017_simulated');
        QueueDocument::check(!isset($result['local_only']) && isset($files['inputs.json']), 'aut017_local_only');
        $inputs = Aut017Archive::document($files['inputs.json']);
        self::driveObservations($inputs, $binding, $issue);
        $request = $issue['request'];
        $started = $binding['started_at'];
        $sources = array_column($issue['authoring']['sources'], null, 'code');
        QueueDocument::check(
            Aut017Quality::same($inputs['support'] ?? null, $issue['support'])
            && Aut017Quality::same($inputs['comparison_incomplete'] ?? null, $issue['comparison']['incomplete'] ?? [])
            && count($result['slots']) === $binding['question_count'],
            'aut017_inputs',
        );
        $hasReviews = false;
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
            $history[$number][$revision] = $record;
            $hasReviews = $hasReviews || isset($record['review']) || isset($record['comparison']);
            if (isset($record['author'])) {
                $authors[Aut017Quality::event($record['author'], $started)] = true;
            }
            if (isset($record['blind']['question_id'])) {
                $group = intdiv($number - 1, 10);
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
        $contexts = [];
        foreach ($reviewers as $number => $revisions) {
            foreach ($revisions as $revision => $context) {
                $record = $history[$number][$revision] ?? [];
                $response = $record['answer']['response'];
                $group = intdiv($number - 1, 10);
                $blindHash = ImportPackage::digest($blind[$revision][$group] ?? []);
                $round = [$revision, $response['input_sha256'], $response['sent_at'], $response['received_at']];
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
        foreach ($result['slots'] as $i => $slot) {
            $number = $i + 1;
            $revisions = $history[$number] ?? [];
            $plan = $request['plan'][$i];
            QueueDocument::check($slot['number'] === $number && $plan['number'] === $number
                && (!isset($revisions[2]) || ($revisions[1]['state'] ?? null) === 'FAIL'), 'aut017_slots');
            $final = $revisions[2] ?? $revisions[1] ?? [];
            $initial = $revisions[1] ?? [];
            if (isset($revisions[2]['author'])) {
                Aut017Quality::sequence(
                    $initial['comparison']['event']['received_at'] ?? $initial['review']['received_at']
                        ?? $initial['author']['received_at'] ?? $started,
                    $final['author']['sent_at'],
                );
                QueueDocument::check(
                    !isset($initial['question_sha256'], $final['question_sha256'])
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
                $produced[$number] = $draft + [
                    'learning_goal' => $request['settings']['allocations'][$plan['allocation'] - 1]['learning_goal'],
                ];
                if ($revision === 1) {
                    $firstProduced[$number] = $produced[$number];
                }
            }
            if (isset($final['question']) && ($final['state'] ?? null) !== 'PASS') {
                Aut017Quality::project($final, $request, $plan);
            }
            $state = $final['state'] ?? 'UNPRODUCED';
            if ($result['batch_hold'] !== null) {
                $state = isset($initial['author']) || isset($final['author']) ? 'HELD' : 'UNPRODUCED';
            } elseif ($state === 'UNPRODUCED' && isset($initial['author'])) {
                $state = 'HELD';
            }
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
        $stageInputs = new Aut017Inputs($binding, $request, $sources, $history);
        $stageInputs->verifyAuthors();
        if ($comparisonOnly) {
            return compact('result', 'produced', 'producedRevisions');
        }
        $errors = $verified = $originals = $declarations = [];
        if ($hasReviews || $accepted) {
            $official = Aut017Quality::official(
                $inputs,
                $request['settings']['official_references'],
                $sources,
                $started,
            );
            $officialContext = Aut017Quality::event($inputs['official_observation'], $started);
            QueueDocument::check(
                !isset($contexts[$officialContext]) && !isset($authors[$officialContext]),
                'aut017_context',
            );
            $prior = $earlier instanceof Closure ? $earlier() : $earlier;
            [$shared, $originals] = self::population($issue, $inputs, $prior);
            $local = array_map(Aut017Comparison::projection(...), $produced);
            $first = array_map(Aut017Comparison::projection(...), $firstProduced);
            $declarations = $stageInputs->verifyReviews(
                $shared,
                $first,
                $local,
                $official,
                $result['batch_hold'] === null,
            );
        }
        if ($accepted) {
            QueueDocument::check($completion !== null && $result['batch_hold'] === null
                && !isset($inputs['unconfirmed_event']), 'aut017_binding');
            $package = Aut017Archive::content($completion['files']['content.json']);
            $content = $package->data;
            QueueDocument::check(
                Aut017Quality::same($completion['manifest']['binding'], $binding)
                && $completion['manifest']['passed_slots'] === array_keys($accepted)
                && $content['manifest']['package_id'] === $binding['attempt_id']
                && $content['manifest']['created_at'] === $started
                && $content['manifest']['created_by'] === 'shikakumo-preregistration'
                && count($content) === 3 && Aut017Quality::same($content['questions'], $questions)
                && Aut017Quality::same($content['exam_questions'], $inclusions),
                'aut017_completion',
            );
            foreach ($accepted as $number => $row) {
                try {
                    Aut017Quality::sequence(
                        $inputs['official_observation']['received_at'],
                        $row['author']['sent_at'],
                    );
                    [$question, $inclusion] = Aut017Quality::project($row, $request, $request['plan'][$number - 1]);
                    $context = Aut017Quality::review($row, $question, $sources, $authors, $started);
                    $comparison = $row['comparison'] ?? [];
                    $event = $comparison['event'] ?? [];
                    QueueDocument::check(Aut017Quality::event($event, $started) === $context, 'aut017_context');
                    Aut017Quality::sequence($row['disclosure']['disclosed_at'], $event['sent_at']);
                    if (isset($row['initial_comparison'])) {
                        Aut017Quality::sequence($row['review']['received_at'], $event['sent_at']);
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
                    );
                    $verified[$number] = compact('question', 'inclusion', 'row');
                } catch (DriveFailure | AdminDenied | TypeError | ValueError $error) {
                    $category = $error instanceof DriveFailure ? $error->category : 'aut017_quality';
                    if (in_array($category, ['aut017_context', 'aut017_timeline'], true)) {
                        throw new DriveFailure($category);
                    }
                    $errors[$number] = $category;
                }
            }
        } else {
            QueueDocument::check($completion === null && $manifest['completion'] === null, 'aut017_completion');
        }

        return compact('result', 'verified', 'counts', 'errors', 'produced', 'producedRevisions', 'originals');
    }

    /**
     * @param array<string,mixed> $inputs
     * @param array<string,mixed> $binding
     * @param array<string,mixed> $issue
     */
    private static function driveObservations(array $inputs, array $binding, array $issue): void
    {
        $environment = $binding['environment'];
        $targets = [
            'queue' => ['queue', 'aut017-queue.json', 'application/json', $issue['queue_version']],
            'day' => ['day_zip', 'aut017-requests.zip', 'application/zip', $binding['originals']['day_zip']['version']],
        ];
        foreach ($targets as $key => [$kind, $name, $mime, $version]) {
            $fixed = $binding['originals'][$kind];
            $observed = $inputs['drive_observation'][$key] ?? null;
            QueueDocument::check(
                is_array($observed) && array_is_list($observed) && count($observed) === 2,
                'aut017_inputs',
            );
            $base = $kind === 'queue' ? ($issue['queue_base_version'] ?? null) : null;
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
                        ['id' => $fixed['file_id'], 'version' => $last ?? $base ?? $version],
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
            if ($kind === 'queue' && $last !== $fixed['version']) {
                Aut017DriveCheck::reject(
                    'receipt-binding',
                    'queue',
                    $fixed['version'],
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
        $issuedRows = ['registered' => $issue['authoring']['questions'], 'prior' => $issue['comparison']['rows']];
        foreach ($issuedRows as $kind => $rows) {
            foreach ($rows as $i => $row) {
                $identity = $kind . '/' . ($i + 1);
                $shared[$identity] = Aut017Comparison::projection($row);
                if ($kind === 'registered') {
                    $originals[$row['code'] . '/' . $row['version_no']] = ImportPackage::digest($shared[$identity]);
                }
            }
        }
        $prior = count($issue['comparison']['rows']);
        foreach ($earlier as $id => $row) {
            $shared[$id] = Aut017Comparison::projection($row);
        }
        QueueDocument::check(Aut017Quality::same($inputs['population'] ?? null, [
            'method' => Aut017Comparison::METHOD,
            'count' => count($shared),
            'sha256' => ImportPackage::digest(array_map(ImportPackage::digest(...), $shared)),
            'registered' => count($issue['authoring']['questions']),
            'prior' => $prior,
            'earlier_same_day' => count($earlier),
        ]), 'aut017_population');

        return [$shared, $originals];
    }
}
