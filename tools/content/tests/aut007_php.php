<?php
declare(strict_types=1);

use App\Service\Admin\AdminDenied;
use App\Service\Content\AutContentArchive;
use App\Service\Content\AutContentPackage;
use App\Service\Content\AutEvidenceVerification;
use App\Service\Content\AutQualityRule;
use App\Service\Content\AutRegistrationRequest;
use App\Service\Content\Cnt122QualityRule;
use App\Service\Content\ImportPackage;
use App\Service\Content\PreregistrationReview;
use App\Service\Content\QualityScore;
use App\Service\Content\QuestionContent;
use App\Service\Content\Queue\BatchEvidence;
use App\Service\Content\Queue\OfficialExampleIndex;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Content\Queue\QueueEvidence;
use App\Service\Content\Queue\QueueEvidenceArchive;
use App\Service\Content\Queue\QueueProfile;
use App\Service\Drive\SupportArchive;
use App\Service\Drive\SupportReceipts;

require dirname(__DIR__) . '/bootstrap.php';
require ROOT . '/vendor/autoload.php';
require ROOT . '/config/private-json.php';

/**
 * Exercise the production PHP contracts from Python with the exact same fixture bytes.
 *
 * @param list<string> $args
 */
function aut007Fixture(array $args): mixed
{
    $data = stream_get_contents(STDIN);
    $input = AutContentArchive::decode($data, true);
    switch ($args[0]) {
        case 'batch-sources':
            $verify = new ReflectionMethod(PreregistrationReview::class, 'verifySources');
            $scope = ['certification' => 'CERT', 'exam' => 'EXAM', 'knowledge' => 'KNOWLEDGE',
                'domain' => 'DOMAIN', 'status' => 'PUBLISHED'];
            $target = $scope + ['domains' => ['DOMAIN']];
            $plan = ['practice_only' => false, 'sort_order' => 1, 'knowledge' => 'KNOWLEDGE',
                'domains' => ['DOMAIN'], 'difficulty' => 'BASIC', 'choice_count' => 4,
                'learning_goal' => 'fixture', 'syllabus_ids' => ['fixture']];
            $coverage = array_fill_keys(['certifications', 'exam_versions', 'exam_domains', 'knowledge_items'], [$scope]);
            $verdicts = [];
            foreach ($input as $case) {
                $item = $case['rights'] + ['target' => $target];
                $sources = [];
                foreach ($case['catalog'] as $code => $url) {
                    $sources[] = ['code' => $code, 'url' => $url];
                }
                try {
                    $verify->invoke(
                        null,
                        $item,
                        $case['question'],
                        [],
                        AutContentPackage::instant($case['fixed']),
                        AutContentPackage::instant($case['reviewed']),
                    );
                    AutEvidenceVerification::masters(
                        $item,
                        $case['question'] + ['difficulty' => 'BASIC', 'choices' => [1, 2, 3, 4]],
                        ['sort_order' => 1],
                        $plan,
                        [
                            'coverage' => $coverage,
                            'authoring' => ['domain_knowledge' => [$scope], 'sources' => $sources],
                        ],
                    );
                    $verdicts[] = true;
                } catch (AdminDenied) {
                    $verdicts[] = false;
                }
            }

            return $verdicts;
        case 'batch-receive':
            [, $fixture, $supportPath] = $args;
            $limit = 32 * 1024 * 1024;
            $queue = QueueDocument::read($fixture . '/queue.json');
            $manifest = SupportArchive::verify($supportPath, 'staging', $limit);
            $support = new ZipArchive();
            if ($support->open($supportPath, ZipArchive::RDONLY) !== true) {
                throw new RuntimeException('Invalid support fixture');
            }
            try {
                $readMember = static function (string $name) use ($support): array {
                    $bytes = $support->getFromName($name);
                    if ($bytes === false) {
                        throw new RuntimeException('Unreadable support fixture member: ' . $name);
                    }

                    return QueueDocument::decode($bytes);
                };
                $data = [
                    'authoring' => $readMember(SupportArchive::AUTHORING),
                    'coverage' => $readMember(SupportArchive::COVERAGE),
                    'projection' => $readMember(SupportArchive::COMPARISON),
                ];
            } finally {
                $support->close();
            }
            $completion = $fixture . '/completion.zip';
            $pkg = is_file($completion) ? AutContentPackage::verify(
                $completion,
                'staging',
                AutQualityRule::CERTIFICATION,
                AutQualityRule::EXAM,
                $manifest,
                rule: AutQualityRule::BATCH,
            ) : null;
            $evidence = new QueueEvidenceArchive($fixture . '/evidence.zip', $limit);
            try {
                return BatchEvidence::verify($evidence, $queue['request'], $data, $queue['official_examples'], $pkg)->report;
            } finally {
                $evidence->close();
            }
        case 'parity':
            $logical = AutContentArchive::decode($data);
            $freshness = [];
            foreach ($input['support_clocks'] as $times) {
                $support = array_combine(['acquired_at', 'generated_at', 'verified_at', 'use_started_at'], $times);
                $a = str_repeat('a', 64);
                $b = str_repeat('b', 64);
                $support['comparison_digest'] = SupportArchive::comparisonDigest($a, $b);
                try {
                    AutContentPackage::validateSupport(['environment' => 'staging', 'support' => $support], [
                        'environment' => 'staging', 'identity' => $support,
                        'authoring_sha256' => $a, 'coverage_sha256' => $b,
                    ], null);
                    $freshness[] = true;
                } catch (AdminDenied) {
                    $freshness[] = false;
                }
            }

            return [
                'associative' => ImportPackage::digest($input['canonical']),
                'objects' => ImportPackage::digest($logical->canonical),
                'scores' => array_map(QualityScore::calculate(...), $input['scores']),
                'checks' => Cnt122QualityRule::CHECKS,
                'section_hash' => AutContentPackage::masterDigest([]),
                'freshness' => $freshness,
                'normalized' => AutEvidenceVerification::duplicateKey($input['normalized']),
            ];
        case 'official':
            $profile = QueueProfile::load($args[1]);
            $population = (new OfficialExampleIndex($args[1], $profile))->population();

            return [
                'population' => $population,
                'keys' => array_map(AutEvidenceVerification::duplicateKey(...), $population['rows']),
                'matches' => array_map(static function (array $target) use ($population): bool {
                    $key = AutEvidenceVerification::duplicateKey($target);
                    foreach ($population['rows'] as $row) {
                        if ($target['body'] === $row['body'] || $key === AutEvidenceVerification::duplicateKey($row)) {
                            return true;
                        }
                    }

                    return false;
                }, $input['targets']),
            ];
        case 'quality':
            PreregistrationReview::verifyQuality($input, formal: true);

            return 'PASS';
        case 'active':
            putenv('APP_ENV=' . $input['app_env']);
            putenv('AUT_QUALITY_APPROVED_RULE=' . json_encode($input['config'], JSON_THROW_ON_ERROR));
            AutQualityRule::requireActive($input['identity'], AutContentPackage::instant($input['created_at']));

            return 'ACTIVE';
        case 'work-receive':
            [, $home, $zip, $supportPath, $evidence] = $args;
            putenv('APP_ENV=staging');
            putenv('AUT_QUALITY_APPROVED_RULE=' . json_encode($input['rule'], JSON_THROW_ON_ERROR));
            $support = SupportArchive::verify($supportPath, 'staging', 32 * 1024 * 1024);
            $entry = $input['entry'];
            $issuance = $entry['request']['support'];
            SupportReceipts::confirm($home, $support);
            SupportReceipts::confirmIssuance($home, $support, [
                'id' => $issuance['file_id'], 'version' => $issuance['version'], 'size' => $issuance['size'],
                'sha256Checksum' => $issuance['sha256'], 'mimeType' => $issuance['mime_type'],
            ], $issuance['parent_id']);
            $profile = QueueProfile::load($home);
            $entry['approval_sha256'] = $profile->digest;
            $provider = new QueueEvidence(
                $home,
                $home,
                $profile,
                32 * 1024 * 1024,
                'pending-folder',
                $issuance['parent_id'],
                $issuance['file_id'],
            );
            $provider->verify($entry, $evidence, $zip, null);

            return QueueDocument::read($home . '/verification-' . $entry['request']['run_id'] . '.json');
        case 'receive':
            [, $zip, $supportPath, $objects] = $args;
            $support = SupportArchive::verify($supportPath, 'staging', 32 * 1024 * 1024);
            $pkg = AutContentPackage::verify(
                $zip,
                'staging',
                'GENAI-PASSPORT',
                '2027-02',
                $support,
                rule: AutQualityRule::VERSION,
            );
            $index = $input['index'];
            $proof = AutEvidenceVerification::verify(
                $pkg,
                $input['intake'],
                json_encode($index, JSON_THROW_ON_ERROR),
                static function (string $ref, string $version) use ($objects, $input): array {
                    if ($version !== '1' || !isset($input['fixture_origins'][$ref]) || !is_file("$objects/$ref")) {
                        throw new AdminDenied('fixture original unavailable', 422);
                    }

                    $bytes = file_get_contents("$objects/$ref");
                    if ($bytes === false || !is_string($input['fixture_origins'][$ref])) {
                        throw new AdminDenied('fixture original unreadable', 422);
                    }

                    return ['bytes' => $bytes, 'origin' => $input['fixture_origins'][$ref]];
                },
            );
            $binding = $input['intake']['binding'];
            $request = new AutRegistrationRequest(
                $binding['environment'],
                $binding['request_id'],
                $binding['run_id'],
                $binding['certification'],
                $binding['exam'],
                $binding['requested'],
                $binding['rule_version'],
                $binding['drive_file_id'],
                $input['request_version'] ?? $binding['drive_version'],
                $binding['zip_sha256'],
                $binding['snapshot_id'],
                evidenceVerification: $proof,
            );

            return [
                'bound' => $proof->matches($request, $pkg),
                'score' => $pkg->reviews['reviews'][0]['score'],
                'content_sha256' => $pkg->content->hash,
                'projection_sha256' => QuestionContent::registrationDigest($pkg->content->data['questions'][0]),
            ];
        default:
            throw new InvalidArgumentException('Test operation unavailable.');
    }
}

try {
    echo json_encode(aut007Fixture(array_slice($argv, 1)), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
