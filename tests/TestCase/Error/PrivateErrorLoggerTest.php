<?php
declare(strict_types=1);

namespace App\Test\TestCase\Error;

use Cake\Core\Configure;
use Cake\Error\ErrorTrap;
use Cake\Error\ExceptionTrap;
use Cake\Error\PhpError;
use Cake\Http\ServerRequest;
use Cake\Log\Engine\FileLog;
use Cake\Log\Log;
use Cake\TestSuite\TestCase;
use RuntimeException;

final class PrivateErrorLoggerTest extends TestCase
{
    public function testConfiguredTrapsWriteOnlySafeDiagnostics(): void
    {
        $name = 'error-test-' . bin2hex(random_bytes(8));
        $file = TMP . $name . '.log';
        Log::setConfig($name, ['className' => FileLog::class, 'path' => TMP, 'file' => $name]);
        try {
            $config = Configure::read('Error');
            $request = (new ServerRequest([
                'url' => '/pages/home?marker=fixture-query',
                'environment' => ['REMOTE_ADDR' => '192.0.2.17'],
            ]))->withHeader('Referer', 'https://example.invalid/fixture-ref');
            (new ExceptionTrap($config))->logException(new RuntimeException('fixture-exception'), $request);
            (new ErrorTrap($config))->logger()->logError(
                new PhpError(E_USER_WARNING, 'fixture-warning', __FILE__, __LINE__),
                $request,
                true,
            );

            $log = (string)file_get_contents($file);
            $this->assertStringContainsString('RuntimeException in PrivateErrorLoggerTest.php', $log);
            $this->assertStringContainsString('PrivateErrorLoggerTest.php on line', $log);
            $this->assertStringContainsString('PHP warning', $log);
            foreach (['fixture-', '192.0.2.17', 'Request URL', 'Stack Trace'] as $private) {
                $this->assertStringNotContainsString($private, $log);
            }
        } finally {
            Log::drop($name);
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
}
