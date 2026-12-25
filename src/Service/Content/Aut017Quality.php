<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Content\Queue\QueueDocument;
use App\Service\Question\QuestionMarkdown;
use DateTimeImmutable;

final class Aut017Quality
{
    /** Compare JSON values with stable object-key ordering. */
    public static function same(mixed $left, mixed $right): bool
    {
        return ImportPackage::digest($left) === ImportPackage::digest($right);
    }

    /**
     * @param array<string,mixed> $row
     * @param list<string> $fields
     */
    public static function texts(array $row, array $fields): bool
    {
        foreach ($fields as $field) {
            $value = $row[$field] ?? null;
            if (!is_string($value) || preg_match('/\S/u', $value) !== 1 || mb_strlen($value) > 12000) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string,mixed> $event
     * @return array<string,array<string,mixed>>
     */
    public static function access(array $event): array
    {
        return self::accessBetween($event['observations'] ?? null, $event['sent_at'], $event['received_at']);
    }

    /** @return array<string,array<string,mixed>> */
    private static function accessBetween(mixed $items, string $earliest, string $latest): array
    {
        $result = [];
        QueueDocument::check(is_array($items) && array_is_list($items), 'aut017_access');
        foreach ($items as $item) {
            QueueDocument::check(
                self::texts($item, ['id', 'url', 'location', 'opened_at']) && !isset($result[$item['id']])
                && filter_var($item['url'], FILTER_VALIDATE_URL) !== false
                && parse_url($item['url'], PHP_URL_SCHEME) === 'https'
                && parse_url($item['url'], PHP_URL_USER) === null,
                'aut017_access',
            );
            self::sequence($earliest, $item['opened_at'], $latest);
            $result[$item['id']] = $item;
        }

        return $result;
    }

    /**
     * @param array<string,array<string,mixed>> $access
     * @param array<string,mixed> $reference
     */
    public static function seen(array $access, array $reference): bool
    {
        foreach ($access as $row) {
            if (self::same(array_intersect_key($row, $reference), $reference)) {
                return true;
            }
        }

        return false;
    }

    /** Keep original timestamps and enforce the recorded order independently of the decision. */
    public static function sequence(string ...$instants): void
    {
        $previous = null;
        foreach ($instants as $value) {
            $instant = AutContentPackage::instant($value);
            QueueDocument::check(
                ($previous === null || $instant >= $previous) && $instant <= new DateTimeImmutable(),
                'aut017_timeline',
            );
            $previous = $instant;
        }
    }

    /** @param array<string,mixed> $event */
    public static function event(array $event, string $started): string
    {
        QueueDocument::check(
            self::texts($event, ['context_id', 'sent_at', 'received_at'])
            && strlen($event['context_id']) <= 255 && ($event['simulated'] ?? null) === false
            && array_key_exists('model', $event) && ($event['model'] === null || self::texts($event, ['model']))
            && QueueDocument::digest($event['input_sha256'] ?? null),
            'aut017_context',
        );
        self::sequence($started, $event['sent_at'], $event['received_at']);

        return mb_convert_case($event['context_id'], MB_CASE_FOLD);
    }

    /** @param array<string,mixed> $row */
    public static function viewId(string $kind, array $row): string
    {
        $fields = ['url' => true, 'location' => true];
        if (array_key_exists('query', $row)) {
            $fields['query'] = true;
        }

        return 'view-' . $kind . '-' . substr(ImportPackage::digest(array_intersect_key($row, $fields)), 0, 32);
    }

    /**
     * @param array<string,array<string,mixed>> $access
     * @param array<string,mixed> $row
     */
    public static function viewed(array $access, array $row, string $kind): bool
    {
        $id = self::viewId($kind, $row);

        return isset($access[$id]) && self::same(
            array_intersect_key($access[$id], ['url' => true, 'location' => true]),
            array_intersect_key($row, ['url' => true, 'location' => true]),
        );
    }

    /**
     * @param array<string,mixed> $inputs
     * @param list<array<string,mixed>> $refs
     * @param array<string,array<string,mixed>> $sources
     * @return array<int,mixed>
     */
    public static function official(
        array $inputs,
        array $refs,
        array $sources,
        string $started,
        bool $strict = false,
        bool $direct = false,
    ): array {
        $event = $inputs['official_observation'] ?? [];
        if ($direct) {
            QueueDocument::check(
                is_array($event) && count($event) === 3 && array_key_exists('observations', $event)
                && self::texts($event, ['checked_at']) && QueueDocument::digest($event['input_sha256'] ?? null),
                'aut017_official',
            );
            self::sequence($started, $event['checked_at']);
            $access = self::accessBetween($event['observations'], $started, $event['checked_at']);
        } else {
            self::event($event, $started);
            $access = self::access($event);
        }
        $observations = $inputs['official'] ?? null;
        QueueDocument::check(is_array($observations) && array_is_list($observations)
            && count($refs) === count($observations), 'aut017_official');
        $published = $expectedInput = [];
        foreach ($refs as $offset => $fixed) {
            $id = $offset + 1;
            $row = $observations[$offset];
            $source = array_intersect_key(
                $sources[$fixed['source_code']] ?? [],
                array_flip(['code', 'title', 'publisher', 'url']),
            );
            $expectedInput[$id] = compact('fixed', 'source');
            $scope = $row['scope'] ?? [];
            $items = $scope['items'] ?? null;
            $exhaustive = ($fixed['verification_mode'] ?? null) === 'ALL';
            QueueDocument::check(
                ($row['reference'] ?? null) === $id && self::same($row['fixed'] ?? null, $fixed)
                && self::same($row['source'] ?? null, $source) && isset($source['url'])
                && ($row['observed'] ?? null) === $fixed['status']
                && ($scope['status'] ?? null) === $fixed['status']
                && in_array($fixed['status'], ['PUBLISHED', 'NOT_PUBLISHED'], true)
                && ($scope['complete'] ?? null) === true && self::texts($scope, ['range', 'method', 'basis'])
                && is_array($items) && (bool)$items === $exhaustive && self::seen($access, ['url' => $source['url']]),
                'aut017_official',
            );
            foreach ($items as $item) {
                QueueDocument::check(
                    self::texts($item, ['url', 'location']) && self::seen($access, $item),
                    'aut017_official',
                );
            }
            if ($strict && $fixed['status'] === 'PUBLISHED') {
                QueueDocument::check(isset($fixed['viewing_plan']), 'aut017_official');
            }
            if ($strict || isset($fixed['viewing_plan'])) {
                $plan = $fixed['viewing_plan'] ?? ['entry_location' => $fixed['scope']];
                QueueDocument::check($scope['range'] === $fixed['scope'] && self::viewed(
                    $access,
                    ['url' => $source['url'], 'location' => $plan['entry_location']],
                    'NOTICE',
                ), 'aut017_official');
                if ($exhaustive) {
                    $expected = $plan['items'] ?? [];
                    QueueDocument::check($expected !== [] && empty($plan['searches'])
                        && ($plan['item_count'] ?? null) === count($expected)
                        && count($items) === count($expected) && !array_diff_key($expected, $items), 'aut017_official');
                    $positions = [];
                    foreach ($expected as $itemId => $item) {
                        $positionKey = self::viewId('TEXT', $item);
                        QueueDocument::check(!isset($positions[$positionKey]) && self::same(
                            $items[$itemId],
                            array_intersect_key($item, ['url' => true, 'location' => true]),
                        ) && self::viewed($access, $item, $item['view']), 'aut017_official');
                        $positions[$positionKey] = true;
                    }
                } elseif ($fixed['status'] === 'PUBLISHED') {
                    QueueDocument::check(!empty($plan['searches']) && empty($plan['items'])
                        && !isset($plan['item_count']), 'aut017_official');
                    foreach ($plan['searches'] as $probe) {
                        QueueDocument::check(self::viewed($access, $probe, 'SEARCH')
                            && self::viewed($access, $probe, $probe['view']), 'aut017_official');
                    }
                }
            }
            if ($fixed['status'] === 'PUBLISHED') {
                $published[$id] = $row;
            }
        }
        QueueDocument::check(ImportPackage::digest($expectedInput) === $event['input_sha256'], 'aut017_official');

        return $published;
    }

    /**
     * @param array<string,mixed> $request
     * @param array<string,mixed> $plan
     * @return array<string,mixed>
     */
    public static function slot(array $request, array $plan): array
    {
        $format = array_column($request['settings']['formats'], null, 'code')[$plan['format_code']];
        if (isset($plan['media'])) {
            $format['media'] = $plan['media'];
        }

        return [
            'number' => $plan['number'],
            'format' => $format,
            'allocation' => $request['settings']['allocations'][$plan['allocation'] - 1],
        ] + array_intersect_key($plan, ['group' => true]);
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $request
     * @param array<string,mixed> $plan
     * @return array{array<string,mixed>,array<string,mixed>}
     */
    public static function project(array $row, array $request, array $plan): array
    {
        ['number' => $number, 'format' => $format, 'allocation' => $allocation] = self::slot($request, $plan);
        $draft = array_diff_key($row['author']['output'] ?? [], ['shared_material' => true]);
        $local = sprintf('P%04d', $number);
        $figures = $row['figures'] ?? [];
        $requireImages = ($plan['media'] ?? Aut017Media::NONE) === Aut017Media::REQUIRED;
        $sharedImages = $row['shared_material']['figures'] ?? [];
        QueueDocument::check($requireImages === ($figures !== [] || $sharedImages !== [])
            && ($figures !== [] || (!isset($draft['figures']) && ($draft['media'] ?? null) === []))
            && (isset($plan['group']) === isset($row['shared_material']))
            && (isset($plan['group']) === isset($row['author']['output']['shared_material'])), 'aut017_media_plan');
        $question = array_diff_key($draft, ['figures' => true])
            + ['local_id' => $local, 'version_no' => 1, 'certification' => $request['certification']];
        if ($figures !== []) {
            $question['media'] = array_column(array_column($figures, 'asset'), 'code');
            QueueDocument::check(count($question['media']) === count($draft['media']), 'aut017_media_reference');
            $codes = array_combine(
                array_map(static fn(string $code): string => "![](media:$code)", $draft['media']),
                array_map(static fn(string $code): string => "![](media:$code)", $question['media']),
            );
            $question = Aut017Media::replaceCodes($question, $codes);
        }
        $inclusion = [
            'question' => $local, 'version_no' => 1, 'certification' => $request['certification'],
            'exam' => $request['exam'], 'domains' => $allocation['domain_codes'], 'sort_order' => $number,
        ];
        $choices = $draft['choices'] ?? [];
        $correct = count(array_filter(
            array_column($choices, 'is_correct'),
            static fn(mixed $value): bool => $value === true,
        ));
        $references = [];
        foreach ($allocation['evidence'] as $evidence) {
            $references[$evidence['source_code']][$evidence['reference_location']] = true;
        }
        QueueDocument::check(
            ($draft['question_type'] ?? null) === $format['question_type']
            && ($draft['knowledge'] ?? null) === $allocation['knowledge_code']
            && $draft['difficulty'] === $allocation['difficulty']
            && array_key_exists('required_selection_count', $draft)
            && $draft['required_selection_count'] === $format['required_selection_count']
            && count($choices) === $format['choice_count']
            && count(array_unique(array_column($choices, 'code'))) === count($choices)
            && $correct >= $format['correct_count']['min'] && $correct <= $format['correct_count']['max']
            && self::same($question, $row['question'] ?? null) && self::same($inclusion, $row['inclusion'] ?? null)
            && ImportPackage::digest($question) === ($row['question_sha256'] ?? null)
            && !array_intersect_key($draft, array_flip(['local_id', 'code', 'certification', 'version_no', 'update']))
            && is_array($draft['sources'] ?? null) && array_intersect(
                ['ANSWER', 'EXPLANATION'],
                array_column($draft['sources'], 'purpose'),
            ) !== [],
            'aut017_question',
        );
        foreach ($draft['sources'] as $reference) {
            QueueDocument::check(
                isset($references[$reference['code']][$reference['reference_location']]),
                'aut017_question',
            );
        }

        if ($figures !== []) {
            Aut017Media::presentation($question, $figures, $sharedImages !== []);

            return [$question, $inclusion];
        }
        $renderer = new QuestionMarkdown();
        $markdown = [$question['body'], $question['explanation'], ...array_column($choices, 'body'),
            ...array_column($choices, 'explanation')];
        foreach ($markdown as $value) {
            QueueDocument::check(
                !str_contains($value, "\0") && $renderer->render($value)['violations'] === [],
                'aut017_question',
            );
        }

        return [$question, $inclusion];
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $question
     * @param array<string,array<string,mixed>> $sources
     * @param array<string,true> $authors
     * @param list<array<string,mixed>> $peers
     * @param array<string,mixed>|null $policy Policy from the issued original.
     * @return string Normalized independent reviewer context.
     */
    public static function review(
        array $row,
        array $question,
        array $sources,
        array $authors,
        string $started,
        array $peers = [],
        ?array $policy = null,
    ): string {
        $answer = $row['answer'] ?? [];
        $response = $answer['response'] ?? [];
        $disclosure = $row['disclosure'] ?? [];
        $review = $row['review'] ?? [];
        $opaque = self::event($response, $started);
        $launch = $response['launch'] ?? [];
        QueueDocument::check(
            !isset($authors[$opaque]) && self::event($review, $started) === $opaque
            && $review['context_id'] === $response['context_id'] && ($response['observations'] ?? null) === []
            && ($launch['inherited_context'] ?? null) === 'NONE'
            && ($launch['reviewer_context_id'] ?? null) === $response['context_id'],
            'aut017_context',
        );
        self::sequence($row['author']['received_at'], $row['fixed_at'], $launch['launched_at'], $response['sent_at']);
        self::sequence($response['received_at'], $answer['fixed_at'], $disclosure['disclosed_at'], $review['sent_at']);
        $blind = $row['blind'] ?? [];
        $mapping = $row['mapping'] ?? [];
        $expected = array_intersect_key($question, array_flip(['body', 'question_type', 'required_selection_count']));
        $open = ['answer_sha256' => ImportPackage::digest($response), 'disclosed_at' => $disclosure['disclosed_at'],
            'explanation' => $question['explanation'], 'choices' => []];
        $correct = $ids = [];
        QueueDocument::check(
            is_array($mapping) && array_is_list($mapping) && count($mapping) === count($question['choices'])
            && preg_match('/\AQ-[a-f0-9]{32}\z/', $blind['question_id'] ?? '') === 1,
            'aut017_answer',
        );
        $expected += ['question_id' => $blind['question_id'], 'choices' => []];
        foreach ($question['choices'] as $offset => $choice) {
            $map = $mapping[$offset];
            $id = $map['id'] ?? '';
            QueueDocument::check(preg_match('/\AC-[a-f0-9]{32}\z/', $id) === 1 && !isset($ids[$id])
                && ($map['code'] ?? null) === $choice['code'], 'aut017_answer');
            $ids[$id] = true;
            $expected['choices'][] = ['id' => $id, 'body' => $choice['body']];
            $open['choices'][] = [
                'id' => $id, 'is_correct' => $choice['is_correct'], 'explanation' => $choice['explanation'],
            ];
            if ($choice['is_correct']) {
                $correct[] = $id;
            }
        }
        [$shared, $sharedImages] = Aut017Groups::blindMaterial($row);
        $expected += $shared;
        $images = ['visible' => [], 'hidden' => []];
        if ($question['media'] !== []) {
            $images = Aut017Media::presentation($question, $row['figures'], $sharedImages !== []);
            $open['images'] = $images['hidden'];
        }
        $visible = [...$images['visible'], ...$sharedImages];
        if ($visible !== []) {
            $expected['images'] = $visible;
            QueueDocument::check(Aut017Media::seen($visible, $response['output']), 'aut017_media_evidence');
            $qualityImages = [...$visible, ...$images['hidden']];
            foreach ($peers as $peer) {
                array_push($qualityImages, ...array_values($peer['images']));
            }
            QueueDocument::check(Aut017Media::seen($qualityImages, $review['output']), 'aut017_media_evidence');
        }
        $selected = $response['output']['ids'] ?? null;
        QueueDocument::check(
            self::same($blind, $expected) && self::same($answer['input'] ?? null, $expected)
            && $open['answer_sha256'] === ($answer['sha256'] ?? null) && self::same($open, $disclosure)
            && ($response['output']['question_id'] ?? null) === $blind['question_id']
            && ($response['output']['concerns'] ?? null) === []
            && is_array($selected) && array_is_list($selected) && count($selected) === count($correct)
            && count(array_unique($selected)) === count($correct) && array_diff($selected, $correct) === [],
            'aut017_answer',
        );
        $quality = $review['output'] ?? [];
        $checks = $quality['checks'] ?? [];
        $recommendations = $quality['recommendations'] ?? null;
        $required = Aut017Media::checks($visible !== []);
        if ($shared !== []) {
            array_push($required, ...Aut017Groups::CHECKS);
        }
        QueueDocument::check(
            ($quality['major_defects'] ?? null) === [] && ($row['defects'] ?? null) === []
            && count($checks) === count($required)
            && !array_diff($required, array_column($checks, 'check_code'))
            && is_array($recommendations) && array_is_list($recommendations) && count($recommendations) <= 100
            && self::texts($quality, ['suitability_evidence']),
            'aut017_quality',
        );
        foreach ($recommendations as $note) {
            QueueDocument::check(self::texts(['note' => $note], ['note']), 'aut017_quality');
        }
        foreach ($checks as $check) {
            QueueDocument::check($check['result'] === 'PASS' && self::texts($check, ['findings'])
                && is_array($check['evidence']) && array_is_list($check['evidence'])
                && count($check['evidence']) >= 1 && count($check['evidence']) <= 100, 'aut017_quality');
            foreach ($check['evidence'] as $evidence) {
                QueueDocument::check(self::texts(['evidence' => $evidence], ['evidence']), 'aut017_quality');
            }
        }
        self::rights($question, $quality['rights'] ?? [], $sources, $review, $row['fixed_at']);
        if ($policy !== null) {
            self::productionRights($row, $quality, $review, $policy);
        }

        return $opaque;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $policy
     * @return array<string,mixed>
     */
    public static function productionInput(array $row, array $policy): array
    {
        return [
            'policy' => $policy,
            'production' => $row['author']['production'] ?? null,
            'author_context_id' => $row['author']['context_id'],
            'author_output_sha256' => ImportPackage::digest($row['author']['output']),
            'rights_location' => sprintf('output-rights:%s:r%d', $row['question']['local_id'], $row['revision']),
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $quality
     * @param array<string,mixed> $review
     * @param array<string,mixed> $policy
     */
    private static function productionRights(array $row, array $quality, array $review, array $policy): void
    {
        $expected = self::productionInput($row, $policy);
        $production = $expected['production'] ?? [];
        $location = $expected['rights_location'];
        QueueDocument::check(
            self::same($row['production_rights'] ?? null, $expected)
            && ($production['context_id'] ?? null) === $expected['author_context_id']
            && ($production['service'] ?? null) === $policy['service']
            && ($production['account_terms'] ?? null) === $policy['id']
            && ($production['method'] ?? null) === 'NEW_FROM_FIXED_PLAN'
            && ($production['collection'] ?? null) === 'TERMS_COMPLIANT_CHATGPT'
            && ($production['outputs'][$location] ?? null) === $expected['author_output_sha256']
            && self::texts($production, ['basis']),
            'aut017_sources',
        );
        QueueDocument::check(self::seen(self::access($review), [
            'id' => $location, 'location' => $location, 'url' => $policy['sources']['policy-terms']['url'],
            'opened_at' => $quality['rights']['rights_checked_at'],
        ]), 'aut017_sources');
        $assessments = $quality['rights_assessment'] ?? [];
        QueueDocument::check(is_array($assessments) && count($assessments) === 4, 'aut017_sources');
        foreach (['service', 'provenance', 'third_party', 'materials'] as $area) {
            $assessment = $assessments[$area] ?? [];
            QueueDocument::check(($assessment['result'] ?? null) === 'PASS'
                && self::texts($assessment, ['basis']), 'aut017_sources');
        }
    }

    /**
     * @param array<string,mixed> $question
     * @param array<string,mixed> $rights
     * @param array<string,array<string,mixed>> $sources
     * @param array<string,mixed> $review
     */
    private static function rights(array $question, array $rights, array $sources, array $review, string $fixed): void
    {
        $refs = [];
        $fields = array_flip(['code', 'reference_location', 'purpose']);
        foreach ($question['sources'] as $source) {
            $key = ImportPackage::digest(array_intersect_key($source, $fields));
            QueueDocument::check(!isset($refs[$key]), 'aut017_sources');
            $refs[$key] = true;
        }
        $access = self::access($review);
        $claims = $rights['sources'] ?? null;
        QueueDocument::check(is_array($claims) && array_is_list($claims) && count($claims) === count($refs)
            && self::texts($rights, ['rights_checked_at']), 'aut017_sources');
        self::permission($rights['authorship_rights'] ?? []);
        self::sequence($fixed, $rights['rights_checked_at'], $review['received_at']);
        foreach ($claims as $claim) {
            $key = ImportPackage::digest(array_intersect_key($claim, $fields));
            QueueDocument::check(
                isset($refs[$key]) && self::texts($claim, ['url', 'basis', 'checked_at'])
                && ($sources[$claim['code']]['url'] ?? null) === $claim['url']
                && self::seen($access, ['url' => $claim['url'], 'location' => $claim['reference_location'],
                    'opened_at' => $claim['checked_at']]),
                'aut017_sources',
            );
            self::permission($claim['rights'] ?? []);
            $source = $sources[$claim['code']];
            $publicUrl = $source['public_url'] ?? null;
            if ($publicUrl === null) {
                QueueDocument::check(!array_key_exists('public_link', $claim), 'aut017_public_link');
            } else {
                $link = $claim['public_link'] ?? null;
                QueueDocument::check(
                    is_string($publicUrl) && QuestionMarkdown::isAllowedLink($publicUrl)
                    && self::texts($source, ['link_conditions', 'link_basis'])
                    && is_array($link) && count($link) === 4 && ($link['url'] ?? null) === $publicUrl
                    && self::seen($access, ['url' => $publicUrl]),
                    'aut017_public_link',
                );
                self::permission($link);
            }
            unset($refs[$key]);
        }
    }

    /** @param array<string,mixed> $rights */
    private static function permission(array $rights): void
    {
        QueueDocument::check(
            ($rights['status'] ?? null) === 'PERMITTED' && self::texts($rights, ['terms', 'basis']),
            'aut017_sources',
        );
    }
}
