<?php
declare(strict_types=1);

namespace App\Service\Drive;

use Google\Auth\Credentials\ServiceAccountCredentials;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use Throwable;

final class DriveTokens
{
    public const READ = 'https://www.googleapis.com/auth/drive.readonly';
    public const WRITE = 'https://www.googleapis.com/auth/drive';

    /**
     * @var array<string,array{value:string,expires:int}>
     */
    private array $tokens = [];

    /** @param array<string,string> $credentials OAuth signing fields. */
    public function __construct(
        #[SensitiveParameter] private readonly array $credentials,
        private readonly DriveHttp $http,
    ) {
    }

    /** Fetch or reuse a short-lived token for the requested scope. */
    public function authorization(bool $write, bool $sheet = false): string
    {
        $scope = $sheet ? 'https://www.googleapis.com/auth/spreadsheets' : ($write ? self::WRITE : self::READ);
        $cached = $this->tokens[$scope] ?? null;
        if ($cached !== null && $cached['expires'] > time() + 30) {
            return 'Bearer ' . $cached['value'];
        }
        try {
            $account = new ServiceAccountCredentials($scope, $this->credentials);
            $reply = $account->fetchAuthToken(
                fn(RequestInterface $request): ResponseInterface => $this->http->request($request, 65536),
            );
        } catch (DriveFailure $failure) {
            throw $failure;
        } catch (Throwable) {
            throw new DriveFailure('authentication');
        }
        $token = $reply['access_token'] ?? null;
        $expires = $reply['expires_in'] ?? null;
        if (
            !is_string($token) || !preg_match('#\A[A-Za-z0-9._~+/=-]{1,8192}\z#', $token)
            || ($reply['token_type'] ?? '') !== 'Bearer' || !is_int($expires) || $expires < 1 || $expires > 3600
        ) {
            throw new DriveFailure('authentication');
        }
        $this->tokens[$scope] = ['value' => $token, 'expires' => time() + $expires];

        return 'Bearer ' . $token;
    }
}
