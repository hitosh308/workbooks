<?php
declare(strict_types=1);

use App\Service\Admin\AutProduction;
use App\Service\Content\Aut017Skill;
use App\Service\Content\AutQualityRule;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Drive\Aut017Preservation;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;

final class StagingSettingsFailure extends RuntimeException
{
}

function requireStagingSettings(bool $condition, string $phase): void
{
    if (!$condition) {
        throw new StagingSettingsFailure($phase);
    }
}

/** The snapshot excludes only the two fields this deployment may change and its own audit entry. */
function stagingSettingsSnapshot(Connection $db, string $private): array
{
    $tables = $db->execute("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME IN ('aut_system_settings','aut_profiles','aut_profile_revisions','aut_jobs','aut_job_attempts')")
        ->fetchAll('num');
    if ($tables === []) {
        return ['skill' => null, 'rule' => null, 'system' => null, 'preserved' => null];
    }
    requireStagingSettings(count($tables) === 5 && class_exists(Aut017Preservation::class), 'aut_settings_mismatch');
    $system = (new AutProduction($db))->system(lock: true);
    $preservation = Aut017Preservation::inspect($db, $private . '/drive-work', 'staging', forDeployment: true);
    requireStagingSettings($preservation['unconfirmed'] === [], 'aut_unresolved_requests');
    $pending = $db->execute("SELECT 1 FROM aut_jobs WHERE status IN ('ISSUING','ISSUED','RECEIPT_PENDING')
        OR (status='RESERVED' AND (issued_revision_id IS NOT NULL OR adopted_attempt_id IS NOT NULL
            OR registration_result_id IS NOT NULL OR EXISTS (SELECT 1 FROM aut_job_attempts WHERE job_id=aut_jobs.id)))
        LIMIT 1")->fetchColumn(0);
    requireStagingSettings($pending === false && !glob($private . '/drive-work/.aut017-build-*'),
        'aut_unresolved_requests');
    $skill = $system['skill_version'];
    $rule = $system['quality_rule_version'];
    unset($system['skill_version'], $system['quality_rule_version'], $preservation['tables']['aut_system_settings'],
        $preservation['tables']['admin_audit_logs']);

    return ['skill' => $skill, 'rule' => $rule, 'system' => $system, 'preserved' => $preservation];
}

/** Match the captured Drive generation to registered or reconciled comparison originals. */
function checkStagingSubmissions(string $private, array $submissions): void
{
    $inventory = QueueDocument::read($private . '/deploy-aut/inventory.json', 16777216);
    $remote = $inventory['remote'] ?? [];
    $required = array_filter(
        $submissions,
        static fn(array $original): bool => str_starts_with($original['name'] ?? '', 'aut018-'),
    );
    foreach ($remote['files'] ?? [] as $id => $file) {
        $metadata = $file['metadata'];
        $adoptedResult = isset($required[$id]);
        if (!$adoptedResult && str_starts_with($metadata['name'], 'aut018-')) {
            continue;
        }
        requireStagingSettings(($file['state'] ?? null) !== 'UNCONFIRMED', 'aut_external_unconfirmed');
        if (
            !$adoptedResult && (!str_starts_with($metadata['name'], 'aut017-')
            || !isset($remote['folders'][$metadata['parents'][0] ?? '']))
        ) {
            continue;
        }
        $original = $submissions[$id] ?? [];
        requireStagingSettings(($original['id'] ?? null) === $id && ($metadata['id'] ?? null) === $id
            && ($original['name'] ?? null) === $metadata['name']
            && [$original['parent'] ?? null] === $metadata['parents']
            && ($original['mimeType'] ?? null) === $metadata['mimeType']
            && ($original['version'] ?? null) === $metadata['version']
            && ($original['sha256Checksum'] ?? null) === ($metadata['sha256Checksum'] ?? null)
            && (string)($original['size'] ?? '') === ($metadata['size'] ?? null), 'aut_external_unconfirmed');
        unset($required[$id]);
    }
    requireStagingSettings($required === [], 'aut_external_unconfirmed');
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');
ini_set('zend.exception_ignore_args', '1');
umask(0077);
set_error_handler(static function (): never {
    throw new RuntimeException();
});
$phase = 'aut_settings_deployment';
try {
    $root = '/home/heibon-salaryman/staging.workbooks';
    $private = dirname($root) . '/.staging.workbooks-private';
    [$script, $action, $previous, $target, $run] = array_pad($argv, 5, '');
    requireStagingSettings(PHP_SAPI === 'cli' && $argc === 5 && getcwd() === $root && realpath($root) === $root
        && in_array($action, ['snapshot', 'preserved', 'sync', 'verify'], true)
        && preg_match('/\A[0-9a-f]{40}\z/', $previous) === 1 && preg_match('/\A[0-9a-f]{40}\z/', $target) === 1
        && preg_match('/\Adeploy-run-[0-9]{8}T[0-9]{6}Z-[0-9a-f]{16}\.json\z/', $run) === 1
        && __DIR__ === $private . '/deploy-tools-' . $target
        && getenv('WORKBOOKS_DEPLOY_LOCK_FD') === '3', $phase);
    require_once __DIR__ . '/deploy-lock.php';
    $lock = workbooksDeployLock($private . '/deploy.lock');
    require $root . '/config/environment.php';
    requireStagingSettings(WORKBOOKS_STAGING_ROOT === $root && getenv('APP_ENV') === 'staging', $phase);
    if ($action !== 'snapshot') {
        [$pending] = WorkbooksPrivateJson::read($private . '/deploy-auto.pending.json');
        requireStagingSettings($pending === ['target' => $target, 'run_id' => $run], $phase);
        foreach (['write-window', 'aut-queue.stop'] as $marker) {
            fclose(WorkbooksPrivateJson::open($private . '/' . $marker));
        }
    }
    [$deployed] = WorkbooksPrivateJson::read($private . '/success.json');
    $afterApply = in_array($action, ['sync', 'verify'], true);
    requireStagingSettings(($deployed['commit'] ?? null) === ($afterApply ? $target : $previous), $phase);
    require $root . '/vendor/autoload.php';
    // Apply the target's checks to the still-deployed checkout before any update.
    require __DIR__ . '/Aut017Preservation.php';
    require $root . '/config/bootstrap.php';
    if ($afterApply) {
        requireStagingSettings(Aut017Skill::deployed() === $target, $phase);
    }
    $phase = 'aut_settings_database';
    $db = ConnectionManager::get('default');
    WorkbooksStaging::database($db, WorkbooksStaging::profile(), checkGrants: true);
    $before = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $result = $db->transactional(function () use ($db, $private, $action, $before, $previous, $target, $run): array {
        $current = stagingSettingsSnapshot($db, $private);
        if ($action !== 'snapshot') {
            checkStagingSubmissions($private, $current['preserved']['submissions'] ?? []);
        }
        if (in_array($action, ['snapshot', 'preserved'], true)) {
            requireStagingSettings(($current['skill'] === null && $current['rule'] === null
                && !(bool)($current['system']['enabled'] ?? false))
                || ($current['skill'] === $previous && $current['rule'] === AutQualityRule::BATCH),
                'aut_settings_mismatch');

            return $current;
        }

        requireStagingSettings(is_array($before) && $current['system'] !== null, 'aut_settings_mismatch');
        $preservedFields = array_flip(['system', 'preserved']);
        if ($before['system'] === null) {
            // First migration into AUT-017: only the migration's disabled singleton may be new.
            foreach ($current['preserved']['tables'] as $table) {
                requireStagingSettings($table['count'] === 0, 'aut_state_changed');
            }
            requireStagingSettings(!$current['preserved']['files'] && !(bool)$current['system']['enabled'],
                'aut_state_changed');
        } else {
            requireStagingSettings(array_intersect_key($before, $preservedFields)
                === array_intersect_key($current, $preservedFields), 'aut_state_changed');
        }
        if ($action === 'verify') {
            requireStagingSettings($current['skill'] === $target && $current['rule'] === AutQualityRule::BATCH,
                'aut_settings_mismatch');

            return ['result' => 'verified'];
        }
        requireStagingSettings($current['skill'] === $before['skill'] && $current['rule'] === $before['rule'],
            'aut_settings_mismatch');
        $changed = (new AutProduction($db))->apply('skill', [
            'deployment' => $target, 'expected' => (string)$current['skill'],
        ]);
        $db->execute("INSERT INTO admin_audit_logs (admin_id,action,target_type,target_id,result,details,created)
            VALUES (NULL,'aut-production-deploy','aut_system_settings',1,'OK',?,UTC_TIMESTAMP(6))", [
            json_encode($changed['context'] + ['deployment' => $target, 'previous_deployment' => $previous,
                'run_id' => $run, 'actor' => 'deploy-stg'], JSON_THROW_ON_ERROR),
        ]);

        return ['result' => 'synced'];
    });
    echo json_encode($result, JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
    if ($error instanceof StagingSettingsFailure) {
        $phase = $error->getMessage();
    }
    echo json_encode(['result' => 'failure', 'phase' => $phase]) . "\n";
    exit(1);
}
