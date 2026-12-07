<?php
declare(strict_types=1);

// Loaded before both admission decisions and Cake bootstrap. No Composer dependencies.
(static function (string $root): void {
    if (defined('WORKBOOKS_TEST_BOOTSTRAP')) {
        return;
    }
    if (basename($root) !== 'workbooks' && !defined('WORKBOOKS_SPLIT_ENTRY')) {
        return;
    }
    $private = dirname($root) . '/.workbooks-private';
    $split = is_dir(dirname($private) . '/www/workbooks');
    if (!$split && !file_exists($private) && !is_link($private) && !defined('WORKBOOKS_SPLIT_ENTRY')) {
        return;
    }
    $file = $private . '/environment.json';
    $invalid = static fn () => new RuntimeException('Private application configuration unavailable.');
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
    if (!in_array($values['APP_ENV'], ['production', 'staging', 'dev004-isolated'], true)
        || ($values['APP_ENV'] !== 'production' && $root === '/home/heibon-salaryman/workbooks')) {
        throw $invalid();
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
