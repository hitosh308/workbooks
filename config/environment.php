<?php
declare(strict_types=1);

require_once __DIR__ . '/private-json.php';

const WORKBOOKS_PRODUCTION_ROOT = '/home/heibon-salaryman/workbooks';
const WORKBOOKS_PRODUCTION_ORIGIN = 'https://shikakumo.heibon-salaryman.com';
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
    $environmentSources = static fn (string $key): array => [
        getenv($key), getenv($key, true),
        array_key_exists($key, $_SERVER) ? $_SERVER[$key] : false,
        array_key_exists($key, $_ENV) ? $_ENV[$key] : false,
    ];
    if ($root !== WORKBOOKS_PRODUCTION_ROOT && in_array('production', $environmentSources('APP_ENV'), true)) {
        throw $invalid();
    }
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
    if (!$staging && $root !== WORKBOOKS_PRODUCTION_ROOT && !is_dir($public) && !file_exists($private)
        && !is_link($private) && !defined('WORKBOOKS_SPLIT_ENTRY')) {
        return;
    }
    WorkbooksPrivateJson::directory($private);
    [$values, $digest] = WorkbooksPrivateJson::read($private . '/environment.json');
    if (!isset($values['APP_ENV'], $values['DEBUG'], $values['APP_WWW_ROOT'])) {
        throw $invalid();
    }
    if ($staging && ($values['APP_ENV'] !== 'staging' || $values['DEBUG'] !== 'false'
        || ($values['APP_FULL_BASE_URL'] ?? null) !== WORKBOOKS_STAGING_ORIGIN || $values['APP_WWW_ROOT'] !== $public)) {
        throw $invalid();
    }
    if (!$staging && $values['APP_ENV'] !== ($root === WORKBOOKS_PRODUCTION_ROOT ? 'production' : 'dev004-isolated')) {
        throw $invalid();
    }
    $production = $root === WORKBOOKS_PRODUCTION_ROOT;
    if ($production) {
        if (!in_array($values['APP_RELEASE_MODE'] ?? null, ['guest', 'member'], true)
            || $values['DEBUG'] !== 'false' || $values['APP_WWW_ROOT'] !== $public
            || ($values['APP_FULL_BASE_URL'] ?? null) !== WORKBOOKS_PRODUCTION_ORIGIN) {
            throw $invalid();
        }
        if ($values['APP_RELEASE_MODE'] === 'guest') {
            foreach (['QUESTION_MEDIA_ROOT' => "$private/media", 'MEMBER_POLICY_ROOT' => "$private/policies"] as $key => $path) {
                if (($values[$key] ?? null) !== $path) {
                    throw $invalid();
                }
                WorkbooksPrivateJson::directory($path);
            }
            foreach (['SECURITY_SALT', 'LEARNING_SESSION_EPOCH', 'OPERATION_CONTEXT_EPOCH',
                'OPERATION_CONTEXT_KEYS', 'OPERATION_CONTEXT_ACTIVE_KEY', 'APP_GUEST_OWNER_KEY_SHA256'] as $key) {
                if (!isset($values[$key]) || $values[$key] === '') {
                    throw $invalid();
                }
            }
            if (!in_array($values['OPERATION_RECEIPT_PURGE'] ?? '0', ['0', '1'], true)) {
                throw $invalid();
            }
            $values['OPERATION_RECEIPT_PURGE'] ??= '0';
            foreach (array_unique(array_merge(array_keys($values), array_keys(getenv()), array_keys($_SERVER),
                array_keys($_ENV))) as $key) {
                if (is_string($key) && (str_starts_with($key, 'WITHDRAWAL_')
                    || str_starts_with($key, 'POC') || str_starts_with($key, 'MEMBER_GOOGLE_')
                    || in_array($key, ['EMAIL_TRANSPORT_DEFAULT_URL', 'OPERATIONS_NOTIFICATION_TO',
                        'OPERATIONS_NOTIFICATION_FROM', 'MEMBER_LOGIN_SESSION_BASE', 'LOG_DEBUG_URL', 'LOG_ERROR_URL',
                        'LOG_QUERIES_URL'], true))) {
                    foreach ([$values[$key] ?? false, ...$environmentSources($key)] as $value) {
                        $disabled = $key === $googleFlag || $key === 'POC_GOOGLE_OIDC_ENABLED';
                        if (!in_array($value, $disabled ? [false, '', '0'] : [false, ''], true)) {
                            throw $invalid();
                        }
                    }
                }
            }
        }
    } elseif ($staging && (isset($values['APP_RELEASE_MODE'])
        || $environmentSources('APP_RELEASE_MODE') !== [false, false, false, false])) {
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
            !is_string($key)
            || (!($staging && in_array($key, ['AUT_QUALITY_APPROVED_RULE', 'AUT_QUALITY_APPROVED_RULE_V2'], true))
                && !preg_match('/\A(?:APP_|SECURITY_|OPERATION_|LEARNING_|MEMBER_|EMAIL_|'
                . 'OPERATIONS_|WITHDRAWAL_|QUESTION_|CACHE_|LOG_|POC[A-Z0-9]*_|GA4_|MATERIAL_|QUALITY_|'
                . 'DEV004_|DEPLOY_|DEBUG\z|DATABASE_URL\z)[A-Z0-9_]*\z/', $key))
            || !is_string($value) || str_contains($value, "\0")
        ) {
            throw $invalid();
        }
        // A stale SAPI/cron override must never silently change a gate or a database.
        foreach ($environmentSources($key) as $existing) {
            if ($existing !== false && $existing !== $value) {
                throw $invalid();
            }
        }
    }
    foreach ($values as $key => $value) {
        if (!putenv($key . '=' . $value)) {
            throw $invalid();
        }
    }
    if ($production) {
        define('WORKBOOKS_PRIVATE_RELEASE_MODE', $values['APP_RELEASE_MODE']);
        define('WORKBOOKS_PRIVATE_RELEASE_DIGEST', $digest);
    }
})(PHP_SAPI === 'cli' && defined('WORKBOOKS_DEPLOY_PREFLIGHT_ROOT') ? WORKBOOKS_DEPLOY_PREFLIGHT_ROOT : dirname(__DIR__));
