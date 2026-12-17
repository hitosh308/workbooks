<?php
declare(strict_types=1);

use App\Service\Content\AutContentPackage;
use App\Service\Content\AutPublication;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Event\EventManager;

// Simulate revocation of a synthetic campaign on an individual result or image request.
if (
    PHP_SAPI === 'cli-server' && getenv('APP_ENV') === 'dev004-isolated' && getenv('IMP_AD005_RESULTS') === '1'
    && ($_SERVER['HTTP_HOST'] ?? '') === '127.0.0.1:' . (getenv('DEV008_HTTP_PORT') ?: '8769')
    && in_array($_SERVER['HTTP_X_RESULT_FIXTURE_REVOKE'] ?? '', ['fixture-courses', 'all'], true)
) {
    $campaigns = json_decode((string)getenv('MATERIAL_CAMPAIGNS'), true, flags: JSON_THROW_ON_ERROR);
    unset($campaigns['fixture-courses']);
    if ($_SERVER['HTTP_X_RESULT_FIXTURE_REVOKE'] === 'all') {
        $campaigns = [];
    }
    putenv('MATERIAL_CAMPAIGNS=' . json_encode($campaigns, JSON_THROW_ON_ERROR));
}

// Only this loopback TLS test backend is started with the fixture as auto_prepend_file.
if (
    PHP_SAPI === 'cli-server' && getenv('APP_ENV') === 'dev004-isolated' && (getenv('DEV014_SETTINGS') === '1' || getenv('DEV021_GUEST_RELEASE') === '1' || getenv('AUT006_PUBLICATION') === '1')
    && str_starts_with($_SERVER['HTTP_HOST'] ?? '', '127.0.0.1:')
    && ($_SERVER['HTTP_HOST'] ?? '') !== '127.0.0.1:' . (getenv('DEV008_HTTP_PORT') ?: '8769')
) {
    $_SERVER['HTTPS'] = 'on';
    if (getenv('AUT006_PUBLICATION') === '1') {
        if (($_SERVER['HTTP_X_AUT006_FIXTURE'] ?? '') === '1') {
            require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
            EventManager::instance()->on('Application.buildContainer', static function ($event, $container): void {
                /** @var \Cake\Database\Connection $db */
                $db = ConnectionManager::get('default');
                $container->add(AutPublication::class, static fn() => new AutPublication(
                    $db,
                    static fn(array $r): bool => $db instanceof Connection
                        && in_array([$r['certification'], $r['exam']], [
                            ['FIXTURE-CERT', 'FIXTURE-EXAM'], ['FIXTURE-BATCH-CERT', 'FIXTURE-BATCH-EXAM'],
                        ], true)
                        && $r['rule_version'] === AutContentPackage::RULE_VERSION,
                ));
            });
        }

        return;
    }
    if (getenv('DEV021_GUEST_RELEASE') === '1') {
        return;
    }
    if (preg_match('~\A/certifications/sample-ai(?:/2026)?(?:\?|\z)~', $_SERVER['REQUEST_URI'] ?? '')) {
        header("Content-Security-Policy: style-src 'self'");
    }
    putenv('GA4_MEASUREMENT_ID=G-FIXTURE20');
    if (($_SERVER['HTTP_X_CATALOG_FIXTURE_REVOKED'] ?? '') === 'all') {
        putenv('MATERIAL_CAMPAIGNS=[]');

        return;
    }
    $code = 'fixture-book';
    $screens = ['S005', 'S006', 'S011', 'S014'];
    $rakuten = 'https://hb.afl.rakuten.co.jp/ichiba/dev-021-aff01.fixture/'
        . '?pc=https%3A%2F%2Fshop.invalid%2Fbook&link_type=text&ut=fixture';
    $bulk = ($_SERVER['HTTP_X_CATALOG_FIXTURE_REVOKED'] ?? '') === '1' ? [] : [
        ['url' => 'https://shop.invalid/bulk-book', 'material_code' => 'bulk-book', 'screens' => $screens],
    ];
    putenv('MATERIAL_CAMPAIGNS=' . json_encode([
        'fixture' => ['hosts' => ['shop.invalid'], 'placements' => [
            ['url' => 'https://shop.invalid/book', 'material_code' => $code, 'screens' => $screens],
            ...$bulk,
        ]],
        'second' => ['hosts' => ['seller.invalid'], 'placements' => [
            ['url' => 'https://seller.invalid/book', 'material_code' => $code, 'screens' => ['S005']],
            ['url' => 'https://seller.invalid/bulk-book', 'material_code' => 'bulk-book', 'screens' => ['S005', 'S006']],
        ]],
        'rakuten' => ['hosts' => ['hb.afl.rakuten.co.jp'], 'placements' => [
            ['url' => $rakuten, 'material_code' => $code, 'screens' => $screens],
        ]],
    ], JSON_THROW_ON_ERROR));
}
