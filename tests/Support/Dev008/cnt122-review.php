<?php
declare(strict_types=1);

use App\Service\Admin\AdminDenied;
use App\Service\Content\AutContentPackage;
use App\Service\Content\AutQualityRule;
use App\Service\Content\ImportPackage;
use App\Service\Content\Publication;
use App\Service\Content\ReviewPlan;
use App\Service\Deletion\MemberAdmission;
use Cake\Datasource\ConnectionManager;
use Cake\Utility\Text;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/config/bootstrap.php';

$db = ConnectionManager::get('default');
if (!MemberAdmission::isolatedDatabase($db)) {
    throw new RuntimeException('An isolated MySQL socket is required.');
}
$path = $argv[1];
$legacy = ImportPackage::readReview($path)->data;
$settings = json_decode(
    file_get_contents(ROOT . '/tools/content/rules/CNT122-1.0/quality-approved-rules.web.json'),
    true,
    flags: JSON_THROW_ON_ERROR,
);
$rule = $settings['GENAI-PASSPORT']['2027-02'];
$document = array_replace($legacy, ['rule_version' => $rule['version'], 'environment' => 'staging']);
$review = &$document['reviews'][0];
$review['certification'] = 'GENAI-PASSPORT';
$review['exam'] = '2027-02';
$review['checks'] = [];
foreach ($rule['required_checks'] as $code) {
    $review['checks'][] = match ($code) {
        'MEDIA_VALIDITY' => ['check_code' => $code, 'result' => 'N/A', 'findings' => '',
            'evidence' => [], 'reason' => '架空の媒体なし問題'],
        default => ['check_code' => $code, 'result' => $code === 'DUPLICATION' ? 'WARN' : 'PASS',
            'findings' => '架空の独立レビュー', 'evidence' => ['隔離フィクスチャ']],
    };
}
unset($review);
$plan = static function (array $input) use ($db, $path): array {
    file_put_contents($path, json_encode($input, JSON_THROW_ON_ERROR));
    $package = ImportPackage::readReview($path);

    return [new ReviewPlan($db, $package), $package];
};
$need = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException($label);
    }
};

$db->begin();
try {
    // Reuse a synthetic registration in this transaction; never load a deployed configuration.
    $db->execute("UPDATE exam_versions e JOIN certifications c ON c.id=e.certification_id
        SET e.code='2027-02' WHERE c.code='publication-test' AND e.code='first'");
    $db->execute("UPDATE certifications SET code='GENAI-PASSPORT' WHERE code='publication-test'");
    putenv('APP_ENV=staging');
    [$wrongEnv] = $plan(array_replace($document, ['environment' => 'production']));
    $need($wrongEnv->counts['errors'] === 1 && str_contains($wrongEnv->issues[0]['message'], '登録先環境'), 'wrong environment');
    [$pending] = $plan(array_replace($document, ['rule_version' => 'CNT122-PENDING']));
    $need($pending->counts['errors'] === 1 && str_contains($pending->issues[0]['message'], '候補ルール'), 'candidate');
    [$preregCandidate] = $plan(array_replace($document, ['rule_version' => AutContentPackage::RULE_VERSION]));
    $need(
        $preregCandidate->counts['errors'] === 1 && str_contains($preregCandidate->issues[0]['message'], '候補ルール'),
        'preregistration candidate',
    );
    [$formal] = $plan(array_replace($document, ['rule_version' => AutQualityRule::VERSION]));
    $need(
        $formal->counts['errors'] === 1 && str_contains($formal->issues[0]['message'], '正式登録前ルール'),
        'formal preregistration in manual review',
    );
    try {
        $plan(array_diff_key($document, ['environment' => true]));
        throw new RuntimeException('missing environment was accepted');
    } catch (AdminDenied $error) {
        $need($error->getCode() === 422, 'missing environment schema');
    }
    foreach (['version_no' => 2, 'question_code' => 'WRONG', 'content_hash' => str_repeat('0', 64)] as $key => $value) {
        $modified = $document;
        $modified['reviews'][0][$key] = $value;
        [$wrongIdentity] = $plan($modified);
        $need($wrongIdentity->counts['errors'] === 1, $key);
    }
    foreach ([0 => 'N/A', 10 => 'N/A', 13 => 'PASS'] as $index => $result) {
        $modified = $document;
        $modified['reviews'][0]['checks'][$index]['result'] = $result;
        $modified['reviews'][0]['checks'][$index]['reason'] = '隔離フィクスチャ';
        $modified['reviews'][0]['checks'][$index]['evidence'] = ['隔離フィクスチャ'];
        [$wrongNa] = $plan($modified);
        $need($wrongNa->counts['errors'] === 1 && str_contains($wrongNa->issues[0]['message'], '適用外'), 'invalid N/A');
    }
    $modified = $document;
    $modified['reviews'][0]['checks'][0]['check_code'] = 'SYSTEM_BODY_MATCH';
    [$reserved] = $plan($modified);
    $need($reserved->counts['errors'] === 1, 'reserved check');

    [$valid, $package] = $plan($document);
    $need($valid->counts['errors'] === 0 && $valid->counts['created'] === 1, 'valid CNT122 plan');
    $admin = (int)$db->execute(
        'SELECT admin_id FROM import_batches WHERE package_uuid=?',
        [$document['reviews'][0]['registration_package_id']],
    )->fetchColumn(0);
    $db->execute(
        "INSERT INTO import_batches (package_uuid,admin_id,package_hash,schema_version,status,
        imported_counts,validation_result,created,modified,completed_at)
        VALUES (?,?,UNHEX(?),'review-1.0','COMMITTED','{}','{}',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
        [$document['package_id'], $admin, $package->hash],
    );
    $batch = (int)$db->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
    $records = $valid->apply($batch);
    $id = array_key_first($records);
    $db->execute(
        'UPDATE import_batches SET validation_result=? WHERE id=?',
        [json_encode(['reviews' => $records], JSON_THROW_ON_ERROR), $batch],
    );
    [$old] = $plan(array_replace($document, ['package_id' => Text::uuid()]));
    $need($old->counts['errors'] === 1 && str_contains($old->issues[0]['message'], 'より新しいレビュー'), 'stale review');

    $publication = new Publication($db);
    $select = static function () use ($publication, $id): array {
        $row = $publication->dashboard(PHP_INT_MAX, PHP_INT_MAX, null)['reviews'][0];

        return ['selected' => [$id], 'revision' => [$id => $row['revision']], 'reason' => '隔離フィクスチャ'];
    };
    $denial = static function (string $message) use ($publication, $select, $admin, $need): void {
        try {
            $publication->change('verify', $select(), $admin);
            throw new RuntimeException('verification unexpectedly passed');
        } catch (AdminDenied $error) {
            $need($error->getCode() === 409 && str_contains($error->getMessage(), $message), $message);
        }
    };
    $wrong = $settings;
    array_pop($wrong['GENAI-PASSPORT']['2027-02']['required_checks']);
    foreach ([[], $wrong, $settings] as $index => $config) {
        putenv('QUALITY_APPROVED_RULES=' . json_encode($config, JSON_THROW_ON_ERROR));
        // The final iteration has a complete rule, but its staging review is presented to production.
        putenv('APP_ENV=' . ($index === 2 ? 'production' : 'staging'));
        $denial('未設定');
    }
    putenv('APP_ENV=staging');
    $denial('公開条件');
    $warn = (int)$db->execute(
        "SELECT id FROM quality_review_items WHERE quality_review_id=? AND check_code='DUPLICATION'",
        [$id],
    )->fetchColumn(0);
    $publication->change('accept-warn', $select() + ['item' => [$id => $warn]], $admin);
    $publication->change('verify', $select(), $admin);
    $publication->change('approve', $select() + [
        'prior' => [$id => '0'], 'change' => [$id => 'INITIAL'], 'inherit' => [$id => '0'], 'parents' => [$id => '1'],
    ], $admin);
    $need($publication->dashboard(PHP_INT_MAX, PHP_INT_MAX, null)['reviews'][0]['status'] === 'APPROVED', 'approved');
    echo "PASS CNT-122 isolated Web rule, environment, N/A, stale review and manual WARN acceptance\n";
} finally {
    $db->rollback();
}
