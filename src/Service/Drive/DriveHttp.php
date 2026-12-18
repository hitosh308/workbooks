<?php
declare(strict_types=1);

namespace App\Service\Drive;

use Closure;
use CurlHandle;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

// Low-level transport errors can include sensitive request data.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class DriveHttp
{
    public const API = 'https://www.googleapis.com/drive/v3/files';
    private const UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files/';

    private readonly int $deadline;
    private readonly Closure $send;

    /**
     * @param \Closure():void $admit Check the current maintenance state.
     * @param (\Closure(\Psr\Http\Message\RequestInterface,int,\Closure(string):int):array{int,int})|null $send Transport test double.
     */
    public function __construct(
        private readonly DriveSettings $settings,
        private readonly DriveFiles $files,
        private readonly Closure $admit,
        ?Closure $send = null,
        private readonly bool $driveOnly = false,
    ) {
        $this->send = $send ?? self::send(...);
        $this->deadline = hrtime(true) + $settings->runTimeout() * 1000000000;
    }

    /** Build the media-only update endpoint for one fixed file. */
    public static function uploadUrl(string $id): string
    {
        return self::UPLOAD . $id . '?uploadType=media&supportsAllDrives=true';
    }

    /** Reserve enough time for an upload and its verification requests. */
    public function requireVerificationTime(): void
    {
        // Leave time for the upload, two metadata requests and the readback.
        if ($this->deadline - hrtime(true) < 4 * $this->settings->timeout() * 1000000000) {
            throw new DriveFailure('deadline', true);
        }
    }

    /** Send a bounded request and retry only token exchanges and reads. */
    public function request(RequestInterface $request, int $limit): ResponseInterface
    {
        if (PHP_SAPI !== 'cli') {
            throw new DriveFailure('cli_only');
        }
        $uri = (string)$request->getUri();
        $method = $request->getMethod();
        $sheet = !$this->driveOnly && $this->settings->id('results_sheet_id') !== '';
        $allowed = match ($method) {
            'POST' => $uri === DriveSettings::TOKEN_URI || ($sheet && $uri === $this->settings->resultsSheetUrl(true)),
            'GET' => preg_match('~\A' . preg_quote(self::API, '~') . '(?:/[A-Za-z0-9_-]+)?(?:\?[^#]*)?\z~', $uri) === 1
                || ($sheet && $uri === $this->settings->resultsSheetUrl())
                || (!$this->driveOnly && $this->settings->id('queue_sheet_id') !== ''
                    && in_array($uri, [
                        $this->settings->queueSheetUrl(),
                        $this->settings->profilesSheetUrl(),
                        ...($this->settings->id('legacy_results_sheet_id') === ''
                            ? [] : [$this->settings->legacyResultsSheetUrl()]),
                    ], true)),
            'PATCH' => in_array($uri, array_map(
                fn(string $role): string => self::uploadUrl($this->settings->writable($role)['id']),
                $this->settings->writableRoles(),
            ), true),
            default => false,
        };
        if (!$allowed || $request->getUri()->getHost() !== $request->getHeaderLine('Host')) {
            throw new DriveFailure('endpoint');
        }

        $attempts = $method === 'PATCH' || ($method === 'POST'
            && $uri !== DriveSettings::TOKEN_URI) ? 1 : $this->settings->attempts();
        for ($attempt = 1;; $attempt++) {
            ($this->admit)();
            $remaining = intdiv($this->deadline - hrtime(true), 1000000);
            if ($remaining < 1) {
                throw new DriveFailure('deadline', true);
            }
            $body = $this->files->scratch();
            $retryAfter = 0;
            try {
                [$status, $retryAfter] = $this->receive(
                    $request,
                    min($remaining, $this->settings->timeout() * 1000),
                    $body,
                    $limit,
                );
                if ($status === 200) {
                    rewind($body);

                    return new Response($status, [], Utils::streamFor($body));
                }
                throw match (true) {
                    $status === 401 || ($method === 'POST' && $status === 400) => new DriveFailure('authentication'),
                    $status === 403 && self::rateLimited($body) => new DriveFailure('rate_limit', true),
                    $status === 403 || $status === 404 => new DriveFailure('permission'),
                    $status === 408 || $status === 429 || $status >= 500 => new DriveFailure('transport', true),
                    $method === 'PATCH' && $status >= 200 && $status < 300 => new DriveFailure('transport', true),
                    $status >= 300 && $status < 400 => new DriveFailure('redirect'),
                    default => new DriveFailure('remote_response'),
                };
            } catch (DriveFailure $failure) {
                fclose($body);
                $delay = max($retryAfter, 1 << $attempt - 1);
                if (
                    !$failure->retryable || $attempt >= $attempts || $delay > 4
                    || $this->deadline - hrtime(true) <= $delay * 1000000000
                ) {
                    throw $failure;
                }
                sleep($delay);
            }
        }
    }

    /** @param resource $body Private response spool. */
    private static function rateLimited($body): bool
    {
        rewind($body);
        $bytes = stream_get_contents($body, 65536);
        $payload = is_string($bytes) ? json_decode($bytes, true) : null;
        $errors = $payload['error']['errors'] ?? null;
        if (!is_array($errors) || !$errors) {
            return false;
        }
        foreach ($errors as $error) {
            $reason = is_array($error) ? $error['reason'] ?? null : null;
            if (!in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param resource $body Private response spool.
     * @return array{int,int} HTTP status and Retry-After delay.
     */
    private function receive(RequestInterface $request, int $timeout, $body, int $limit): array
    {
        $problem = null;
        $received = 0;
        $write = static function (string $bytes) use ($body, $limit, &$problem, &$received): int {
            $length = strlen($bytes);
            if ($length > $limit - $received) {
                $problem = 'capacity';

                return 0;
            }
            if (@fwrite($body, $bytes) !== $length) {
                $problem = 'local_io';

                return 0;
            }
            $received += $length;

            return $length;
        };
        try {
            $result = ($this->send)($request, $timeout, $write);
        } catch (Throwable $failure) {
            if ($problem !== null) {
                throw new DriveFailure($problem);
            }
            if ($failure instanceof DriveFailure) {
                throw $failure;
            }
            throw new DriveFailure('transport', true);
        }
        if ($problem !== null) {
            throw new DriveFailure($problem);
        }

        return $result;
    }

    /**
     * @param \Closure(string):int $write Bounded response writer.
     * @return array{int,int}
     */
    private static function send(RequestInterface $request, int $timeout, Closure $write): array
    {
        if (!function_exists('curl_init')) {
            throw new DriveFailure('configuration');
        }
        $curl = curl_init((string)$request->getUri());
        if ($curl === false) {
            throw new DriveFailure('configuration');
        }
        $retryAfter = 0;
        $headers = ['Accept-Encoding: identity', 'Expect:'];
        foreach ($request->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                $headers[] = $name . ': ' . $value;
            }
        }
        $method = match ($request->getMethod()) {
            'GET' => 'GET',
            'POST' => 'POST',
            'PATCH' => 'PATCH',
            default => throw new DriveFailure('endpoint'),
        };
        $body = $request->getBody();
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROXY => '',
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CONNECTTIMEOUT_MS => min(5000, $timeout),
            CURLOPT_TIMEOUT_MS => $timeout,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_WRITEFUNCTION => static fn(CurlHandle $connection, string $data): int => $write($data),
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $connection, string $header) use (&$retryAfter): int {
                if (stripos($header, 'Retry-After:') === 0) {
                    $value = trim(substr($header, 12));
                    $retryAfter = ctype_digit($value) ? (int)$value : max(0, (strtotime($value) ?: time()) - time());
                }

                return strlen($header);
            },
        ];
        if ($method === 'POST') {
            $options[CURLOPT_POSTFIELDS] = (string)$body;
        }
        if ($method === 'PATCH') {
            $body->rewind();
            $size = $body->getSize();
            if ($size === null) {
                throw new DriveFailure('local_io');
            }
            $options[CURLOPT_UPLOAD] = true;
            $options[CURLOPT_INFILESIZE] = $size;
            $options[CURLOPT_READFUNCTION] = static fn(
                CurlHandle $connection,
                mixed $file,
                int $length,
            ): string => $body->read($length);
        }
        if (!curl_setopt_array($curl, $options)) {
            throw new DriveFailure('configuration');
        }
        if (curl_exec($curl) === false) {
            $errno = curl_errno($curl);
            // libcurl certificate, trust store, TLS handshake and certificate-status errors.
            if (in_array($errno, [35, 51, 58, 59, 60, 66, 77, 82, 83, 90, 91, 98], true)) {
                throw new DriveFailure('tls');
            }
            throw new DriveFailure('transport', true);
        }

        return [(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $retryAfter];
    }
}
