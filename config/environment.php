<?php
declare(strict_types=1);

const WORKBOOKS_STAGING_ROOT = '/home/heibon-salaryman/staging.workbooks';
const WORKBOOKS_STAGING_ORIGIN = 'https://staging-shikakumo.heibon-salaryman.com';
const WORKBOOKS_STAGING_DATABASE = 'heibon-salaryman_workbooks_stg';

// Loaded before both admission decisions and Cake bootstrap. No Composer dependencies.
(static function (string $root): void {
    if (defined('WORKBOOKS_TEST_BOOTSTRAP')) {
        return;
    }
    $invalid = static fn () => new RuntimeException('Private application configuration unavailable.');
    $staging = $root === WORKBOOKS_STAGING_ROOT;
    $googleFlag = 'MEMBER_GOOGLE_STAGING_ENABLED';
    if (!$staging) {
        foreach ([getenv($googleFlag), $_SERVER[$googleFlag] ?? false, $_ENV[$googleFlag] ?? false] as $existing) {
            if (!in_array($existing, [false, '0'], true)) {
                throw $invalid();
            }
        }
    }
    if (!$staging && (basename($root) === 'staging.workbooks' || getenv('APP_ENV') === 'staging')) {
        throw $invalid();
    }
    if (!$staging && basename($root) !== 'workbooks' && !defined('WORKBOOKS_SPLIT_ENTRY')) {
        return;
    }
    $site = $staging ? 'staging.workbooks' : 'workbooks';
    $private = dirname($root) . "/.$site-private";
    $public = dirname($root) . "/www/$site";
    if (!$staging && !is_dir($public) && !file_exists($private) && !is_link($private) && !defined('WORKBOOKS_SPLIT_ENTRY')) {
        return;
    }
    $file = $private . '/environment.json';
    if (
        realpath($private) !== $private || realpath($file) !== $file || !is_file($file)
        || (fileperms($private) & 0777) !== 0700 || (fileperms($file) & 0777) !== 0600
        || stat($file)['nlink'] !== 1 || filesize($file) > 65536
    ) {
        throw $invalid();
    }
    $values = json_decode((string)file_get_contents($file), true);
    if (!is_array($values) || !isset($values['APP_ENV'], $values['DEBUG'], $values['APP_WWW_ROOT'])) {
        throw $invalid();
    }
    if ($staging && ($values['APP_ENV'] !== 'staging' || $values['DEBUG'] !== 'false'
        || ($values['APP_FULL_BASE_URL'] ?? null) !== WORKBOOKS_STAGING_ORIGIN || $values['APP_WWW_ROOT'] !== $public)) {
        throw $invalid();
    }
    if (!$staging && (!in_array($values['APP_ENV'], ['production', 'dev004-isolated'], true)
        || ($values['APP_ENV'] !== 'production' && $root === '/home/heibon-salaryman/workbooks'))) {
        throw $invalid();
    }
    $googleEnabled = $values[$googleFlag] ?? '0';
    if (!in_array($googleEnabled, $staging ? ['0', '1'] : ['0'], true)) {
        throw $invalid();
    }
    if ($staging) {
        $fixed = [
            $googleFlag => $googleEnabled,
            'QUESTION_MEDIA_ROOT' => $private . '/media',
            'MEMBER_POLICY_ROOT' => $private . '/policies',
            'MEMBER_LOGIN_SESSION_BASE' => $private . '/sessions',
            'POC_GOOGLE_OIDC_ENABLED' => '0',
        ];
        foreach (['POC_GOOGLE_CLIENT_ID', 'POC_GOOGLE_CLIENT_SECRET', 'POC_GOOGLE_CALLBACK_URL',
            'EMAIL_TRANSPORT_DEFAULT_URL', 'OPERATIONS_NOTIFICATION_TO', 'OPERATIONS_NOTIFICATION_FROM',
            'GA4_MEASUREMENT_ID', 'MATERIAL_CAMPAIGNS', 'LOG_DEBUG_URL', 'LOG_ERROR_URL', 'LOG_QUERIES_URL'] as $key) {
            $fixed[$key] = '';
        }
        if ($googleEnabled === '1') {
            $id = $values['MEMBER_GOOGLE_CLIENT_ID'] ?? null;
            $secret = $values['MEMBER_GOOGLE_CLIENT_SECRET'] ?? null;
            if (!is_string($id) || strlen($id) > 255
                || preg_match('/\A[0-9]+-[A-Za-z0-9_-]+\.apps\.googleusercontent\.com\z/', $id) !== 1
                || !is_string($secret) || preg_match('/\A[A-Za-z0-9_-]{16,256}\z/', $secret) !== 1
                || ($values['MEMBER_GOOGLE_CALLBACK_URL'] ?? null) !== WORKBOOKS_STAGING_ORIGIN . '/account/login/callback') {
                throw $invalid();
            }
        } else {
            $fixed += array_fill_keys(
                ['MEMBER_GOOGLE_CLIENT_ID', 'MEMBER_GOOGLE_CLIENT_SECRET', 'MEMBER_GOOGLE_CALLBACK_URL'],
                '',
            );
        }
        foreach ($fixed as $key => $expected) {
            if (array_key_exists($key, $values) && $values[$key] !== $expected) {
                throw $invalid();
            }
            $values[$key] = $expected;
        }
    }
    foreach ($values as $key => $value) {
        if (
            !is_string($key) || !preg_match('/\A(?:APP_|SECURITY_|OPERATION_|LEARNING_|MEMBER_|EMAIL_|'
                . 'OPERATIONS_|WITHDRAWAL_|QUESTION_|CACHE_|LOG_|POC[A-Z0-9]*_|GA4_|MATERIAL_|QUALITY_|'
                . 'DEV004_|DEPLOY_|DEBUG\z|DATABASE_URL\z)[A-Z0-9_]*\z/', $key)
            || !is_string($value) || str_contains($value, "\0")
        ) {
            throw $invalid();
        }
        // A stale SAPI/cron override must never silently change a gate or a database.
        foreach ([getenv($key), $_SERVER[$key] ?? false, $_ENV[$key] ?? false] as $existing) {
            if ($existing !== false && $existing !== $value) {
                throw $invalid();
            }
        }
        if (!putenv($key . '=' . $value)) {
            throw $invalid();
        }
    }
})(PHP_SAPI === 'cli' && defined('WORKBOOKS_DEPLOY_PREFLIGHT_ROOT') ? WORKBOOKS_DEPLOY_PREFLIGHT_ROOT : dirname(__DIR__));
