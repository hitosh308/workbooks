<?php
declare(strict_types=1);

namespace App\Service\Admin;

use Closure;
use JsonException;
use LogicException;

// The Web SAPI uses the same CLI lock and environment checks as the scheduled commands.
// phpcs:disable Generic.PHP.NoSilencedErrors
final readonly class AutAdHocProcess
{
    /** @param (\Closure(list<string>):?string)|null $invoke Isolated transport substitute. */
    public function __construct(private ?Closure $invoke = null)
    {
    }

    /**
     * Return the CLI reason only. The page reads the authoritative job status from the database.
     *
     * @param array<string,mixed> $intent Authorized, server-generated operation.
     */
    public function publish(array $intent): ?string
    {
        $uuid = $intent['request'];
        $args = match ($intent['operation']) {
            'extra' => ['aut017-issue-extra', $uuid, (string)$intent['profile'], (string)$intent['count']],
            'retry' => ['aut017-issue-retry', $uuid, $intent['source']],
            'recover' => ['aut017-issue-recover', $uuid],
            default => throw new LogicException('Unknown AUT-017 issue operation.'),
        };
        $args = [...$args, '--date', $intent['date']];
        $bytes = ($this->invoke ?? $this->run(...))($args);
        try {
            $result = $bytes === null || strlen($bytes) > 4096 ? null : json_decode(
                $bytes,
                true,
                8,
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException) {
            $result = null;
        }
        if (
            in_array($result['state'] ?? null, ['ISSUED', 'ALREADY_ISSUED'], true)
            && ($result['request_uuid'] ?? null) === $uuid
            && ($result['production_date'] ?? null) === $intent['date']
        ) {
            return null;
        }
        $reason = $result['reason'] ?? null;
        if (is_string($reason) && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $reason) === 1) {
            return $reason;
        }

        return match ($result['state'] ?? null) {
            'BLOCKED' => 'aut017_preparation',
            'STOPPED' => 'aut017_stopped',
            default => 'aut017_result_unknown',
        };
    }

    /** @param list<string> $args Fixed command and validated positional arguments. */
    private function run(array $args): ?string
    {
        $root = realpath(ROOT);
        $environment = match ($root) {
            WORKBOOKS_STAGING_ROOT => 'staging',
            WORKBOOKS_PRODUCTION_ROOT => 'production',
            default => null,
        };
        $php = '/usr/local/bin/php';
        if (
            $environment === null || getenv('APP_ENV') !== $environment || !function_exists('proc_open')
            || !is_executable($php)
        ) {
            return '{"state":"BLOCKED","reason":"aut017_cli_unavailable"}';
        }
        $output = @tmpfile();
        if ($output === false) {
            return null;
        }
        try {
            $child = @proc_open([$php, $root . '/bin/content-drive', ...$args], [
                0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => ['file', '/dev/null', 'w'],
            ], $pipes, $root, ['APP_ENV' => $environment, 'PATH' => '/usr/local/bin:/usr/bin:/bin']);
            if (!is_resource($child)) {
                return '{"state":"BLOCKED","reason":"aut017_cli_unavailable"}';
            }
            $exit = proc_close($child);
            if (!in_array($exit, [0, 1], true) || !rewind($output)) {
                return null;
            }
            $bytes = stream_get_contents($output, 4097);

            return $bytes === false ? null : $bytes;
        } finally {
            fclose($output);
        }
    }
}
