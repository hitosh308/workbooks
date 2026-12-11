<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Release;

use App\Service\Content\Cnt122QualityRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WorkbooksPrivateJson;

final class PrivateConfigurationTest extends TestCase
{
    public function testStrictPrivateObject(): void
    {
        self::assertSame(
            ['APP_RELEASE_MODE' => 'guest', 'APP_ENV' => 'production', 'VALUE' => '"a":b'],
            WorkbooksPrivateJson::decode('{"APP_RELEASE_MODE":"guest","APP_ENV":"production","VALUE":"\\"a\\":b"}'),
        );
    }

    #[DataProvider('invalidRecords')]
    public function testRejectsAmbiguousOrTypedPrivateRecords(string $record): void
    {
        $this->expectException(RuntimeException::class);
        WorkbooksPrivateJson::decode($record);
    }

    /** @return iterable<string,array{string}> */
    public static function invalidRecords(): iterable
    {
        yield 'duplicate mode' => ['{"APP_RELEASE_MODE":"guest","APP_RELEASE_MODE":"member"}'];
        yield 'escaped duplicate' => ['{"APP_RELEASE_MODE":"guest","APP_RELEASE_MOD\\u0045":"member"}'];
        yield 'duplicate unrelated setting' => ['{"APP_ENV":"production","DEBUG":"false","DEBUG":"true"}'];
        yield 'boolean mode' => ['{"APP_RELEASE_MODE":false}'];
        yield 'null mode' => ['{"APP_RELEASE_MODE":null}'];
        yield 'array mode' => ['{"APP_RELEASE_MODE":["guest"]}'];
        yield 'numeric mode' => ['{"APP_RELEASE_MODE":1}'];
        yield 'array document' => ['[]'];
        yield 'nul byte' => ['{"APP_RELEASE_MODE":"guest\\u0000"}'];
    }

    /** Exercise the real loader in a fresh CLI, without WORKBOOKS_TEST_BOOTSTRAP. */
    #[DataProvider('autSettings')]
    public function testAutPrivateLoading(
        string $environment,
        string $key,
        mixed $value,
        string $override,
        string $expected,
    ): void {
        $directory = sys_get_temp_dir() . '/aut-config-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $site = $environment === 'staging' ? 'staging.workbooks' : 'workbooks';
        $private = $directory . '/.' . $site . '-private';
        mkdir($private, 0700);
        $rule = json_decode(file_get_contents(
            ROOT . '/tools/content/skills/shikakumo-preregistration/templates/approved-rule.staging.json',
        ), true);
        $rule['enabled'] = $value === 'enabled';
        $rule['starts_at'] = '2020-01-01T00:00:00Z';
        if ($value === 'unapproved') {
            $rule['enabled'] = true;
            $rule['approval_ref'] = 'UNAPPROVED';
        }
        $manual = json_encode(['GENAI-PASSPORT' => ['2027-02' => [
            'version' => 'CNT122-1.0', 'required_checks' => Cnt122QualityRule::CHECKS,
        ]]]);
        $settings = [
            'APP_ENV' => $environment, 'DEBUG' => 'false', 'APP_WWW_ROOT' => "$directory/www/$site",
            'APP_FULL_BASE_URL' => 'https://' . ($environment === 'staging' ? 'staging-' : '')
                . 'shikakumo.heibon-salaryman.com',
            'QUALITY_APPROVED_RULES' => $manual,
        ];
        if ($environment === 'production') {
            $settings['APP_RELEASE_MODE'] = 'member';
        }
        if ($key !== '') {
            $settings[$key] = in_array($value, ['enabled', 'disabled', 'unapproved'], true) ? json_encode($rule) : $value;
        }
        file_put_contents($private . '/environment.json', json_encode($settings));
        chmod($private . '/environment.json', 0600);
        // The deployment fixtures also relocate only the fixed account root to a private sandbox.
        file_put_contents($directory . '/environment.php', str_replace(
            '/home/heibon-salaryman',
            $directory,
            file_get_contents(ROOT . '/config/environment.php'),
        ));
        copy(ROOT . '/config/private-json.php', $directory . '/private-json.php');
        $script = <<<'PHP'
use App\Service\Admin\AdminDenied;
use App\Service\Content\AutQualityRule;
use App\Service\Content\Publication;

require $argv[1] . '/vendor/autoload.php';
define('WORKBOOKS_DEPLOY_PREFLIGHT_ROOT', $argv[2] . '/' . $argv[3]);
$key = 'AUT_QUALITY_APPROVED_RULE';
foreach (array_keys(getenv()) as $name) {
    putenv($name);
}
$_SERVER = $_ENV = [];
$override = $argv[4];
if ($override === 'getenv' || $override === 'local') {
    putenv($key . '=conflict');
} elseif ($override === 'server') {
    $_SERVER[$key] = 'conflict';
} elseif ($override === 'env') {
    $_ENV[$key] = 'conflict';
} elseif ($override === 'same') {
    $settings = json_decode(file_get_contents($argv[2] . '/.' . $argv[3] . '-private/environment.json'), true);
    putenv($key . '=' . $settings[$key]);
}
try {
    require $argv[2] . '/environment.php';
} catch (RuntimeException) {
    echo 'rejected';
    exit;
}
$manual = new ReflectionMethod(Publication::class, 'requiredChecks');
$checks = $manual->invoke(null, ['rule_version' => 'CNT122-1.0', 'record' => [
    'certification' => 'GENAI-PASSPORT', 'exam' => '2027-02', 'environment' => getenv('APP_ENV'),
]]);
try {
    AutQualityRule::requireActive([
        'rule_version' => 'CNT122-PRE-1.0', 'approval_ref' => 'AUT007-J01', 'environment' => 'staging',
        'certification' => 'GENAI-PASSPORT', 'exam' => '2027-02',
    ], new DateTimeImmutable('2021-01-01T00:00:00Z'));
    $status = 'active';
} catch (AdminDenied) {
    $status = 'inactive';
}
echo $status . ':' . count($checks);
PHP;
        try {
            $process = proc_open(
                [PHP_BINARY, '-r', $script, ROOT, $directory, $site, $override],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($process);
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $error);
            self::assertSame($expected, $output, $error);
        } finally {
            unlink($private . '/environment.json');
            rmdir($private);
            unlink($directory . '/environment.php');
            unlink($directory . '/private-json.php');
            rmdir($directory);
        }
    }

    /** @return iterable<string,array{string,string,mixed,string,string}> */
    public static function autSettings(): iterable
    {
        $key = 'AUT_QUALITY_APPROVED_RULE';
        yield 'approved active and manual coexist' => ['staging', $key, 'enabled', '', 'active:14'];
        yield 'missing is inactive' => ['staging', '', '', '', 'inactive:14'];
        yield 'disabled is inactive' => ['staging', $key, 'disabled', '', 'inactive:14'];
        yield 'unapproved rule is inactive' => ['staging', $key, 'unapproved', '', 'inactive:14'];
        yield 'matching external value' => ['staging', $key, 'enabled', 'same', 'active:14'];
        foreach (['getenv', 'local', 'server', 'env'] as $source) {
            yield 'conflicting ' . $source => ['staging', $key, 'enabled', $source, 'rejected'];
        }
        foreach (['AUT_UNKNOWN', $key . '_EXTRA', $key . "\n"] as $unknown) {
            yield 'unknown ' . $unknown => ['staging', $unknown, 'enabled', '', 'rejected'];
        }
        yield 'production rejects even disabled' => ['production', $key, 'disabled', '', 'rejected'];
        yield 'production manual only' => ['production', '', '', '', 'inactive:14'];
        yield 'production rejects enabled' => ['production', $key, 'enabled', '', 'rejected'];
        yield 'nonstring value' => ['staging', $key, true, '', 'rejected'];
        yield 'nul value' => ['staging', $key, "\0", '', 'rejected'];
    }
}
