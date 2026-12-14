<?php
declare(strict_types=1);

namespace App\Service\Practice;

use App\Service\Deletion\IsolatedRestoreEpoch;
use App\Service\Release\ReleaseMode;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\ServiceUnavailableException;
use Cake\Utility\Text;
use JsonException;
use Throwable;

final class OperationContext
{
    public const LIFETIME = 30 * 86400;
    private const GUEST_OPERATIONS = [
        'start', 'preferences', 'register', 'remove', 'pause', 'resume', 'terminate', 'submit',
        'answer', 'navigate', 'draft',
    ];
    private const FORMAT = 1;
    private const MAX_LENGTH = 2048;

    private ?string $operationId = null;
    private ?string $generation = null;
    private ?int $deadline = null;
    private ?int $formTime = null;
    /**
     * @var array<string,string>
     */
    private array $keys;

    /** @param \Cake\Database\Connection $db Authoritative UTC clock and practice writer. */
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * @param array<string,mixed> $input Submitted fields.
     * @return list<string|int|null> Canonical target fields in signed order.
     */
    public static function target(string $operation, array $input, mixed $id = null): array
    {
        return match ($operation) {
            'certification-requests' => [],
            'question-reports' => [
                Practice::code($input['certification_code'] ?? null),
                Practice::code($input['exam_version_code'] ?? null),
                Practice::code($input['question_code'] ?? null),
                Practice::number($input['question_version'] ?? null),
            ],
            'start' => [
                Practice::code($input['certification_code'] ?? null),
                Practice::code($input['exam_version_code'] ?? null),
                Practice::code($input['mode'] ?? null),
                isset($input['question_code']) ? Practice::code($input['question_code']) : null,
                isset($input['repeat_from']) ? Practice::uuid($input['repeat_from']) : null,
                isset($input['exclude_from']) ? Practice::uuid($input['exclude_from']) : null,
                ...(array_key_exists('standard_review', $input)
                    ? [Practice::code($input['standard_review'])] : []),
            ],
            'preferences' => [Practice::code($input['certification_code'] ?? null), Practice::code($id)],
            'register', 'remove' => [Practice::code($id)],
            'pause', 'resume', 'terminate', 'submit' => [Practice::uuid($id)],
            'answer', 'navigate', 'draft' => [Practice::uuid($id), Practice::number($input['position'] ?? null)],
            default => throw new BadRequestException('操作種別が無効です。'),
        };
    }

    /**
     * Mint a fresh UUID. The subject is represented by a purpose-bound digest, including its generation.
     *
     * @param array{string,string,?string} $subject Resolved actor type, identifier and generation.
     * @param string $operation Approved operation.
     * @param list<string|int|null> $target Canonical target.
     * @param string|null $bookmarkBase Latest accepted bookmark operation, or an empty string for none.
     * @return array{operation_id:string,operation_context:string,expires_at:string}
     */
    public function issue(array $subject, string $operation, array $target, ?string $bookmarkBase = null): array
    {
        self::requireActor($subject[0], $operation);
        [$active, $epoch] = $this->configuration();
        $now = $this->formTime ??= self::now($this->db);
        $expires = $now + ($subject[0] === 'guest' ? 86400 : self::LIFETIME);
        $id = Text::uuid();
        $key = $this->keys[$active];
        if ($bookmarkBase !== null) {
            $target[] = $bookmarkBase;
        }
        $body = rtrim(strtr(base64_encode(json_encode([
            self::FORMAT, $active, $epoch, $id, $subject[0], $this->subjectDigest($subject, $key),
            $operation, $target, $now, $expires,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');

        return [
            'operation_id' => $id,
            'operation_context' => $body . '.' . hash_hmac('sha256', 'operation:' . $body, $key),
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $expires),
        ];
    }

    /**
     * Sign a withdrawal context once, while publishing the verified proof.
     *
     * @param list<string|int> $claims Existing operation, identity, challenge, and time bindings.
     * @return string Internal withdrawal context.
     */
    public function issueWithdrawal(array $claims): string
    {
        ReleaseMode::requireMember();
        [$kid, $epoch] = $this->configuration();
        $body = self::withdrawalBody($kid, $epoch, $claims);

        return $kid . '.' . hash_hmac('sha256', $body, $this->keys[$kid]);
    }

    /**
     * Verify the internal withdrawal signature against the current bindings.
     *
     * @param mixed $token Submitted context.
     * @param list<string|int> $claims Expected proof and identity bindings.
     * @return bool Whether the token uses an accepted key and matches the claims.
     */
    public function matchesWithdrawal(mixed $token, array $claims): bool
    {
        ReleaseMode::requireMember();
        [, $epoch] = $this->configuration();
        if (
            !is_string($token) || strlen($token) > 97
            || !preg_match('/\A([A-Za-z][A-Za-z0-9_-]{0,31})\.([0-9a-f]{64})\z/', $token, $parts)
        ) {
            return false;
        }
        $key = $this->keys[$parts[1]] ?? null;

        return $key !== null
            && hash_equals(hash_hmac('sha256', self::withdrawalBody($parts[1], $epoch, $claims), $key), $parts[2]);
    }

    /** @param list<string|int> $claims Canonical withdrawal bindings. */
    private static function withdrawalBody(string $kid, string $epoch, array $claims): string
    {
        return 'withdrawal:' . json_encode([self::FORMAT, $kid, $epoch, $claims], JSON_THROW_ON_ERROR);
    }

    /**
     * Verify signature and bindings before allowing the request to open a write transaction.
     *
     * @param mixed $token Supplied signed context.
     * @param string $id UUID sent by the client.
     * @param array{string,string,?string} $subject Current authenticated actor.
     * @param string $operation Actual operation.
     * @param list<string|int|null> $target Actual target.
     * @return string|null Signed bookmark base, when the context includes one.
     */
    public function authorize(mixed $token, string $id, array $subject, string $operation, array $target): ?string
    {
        self::requireActor($subject[0], $operation);
        [, $epoch] = $this->configuration();
        if (!is_string($token) || $token === '') {
            throw new BadRequestException('署名付き操作文脈が必要です。画面を開き直してください。');
        }
        $invalid = new ForbiddenException('操作文脈が無効です。画面を開き直してください。');
        if (
            strlen($token) > self::MAX_LENGTH || !preg_match('/\A([A-Za-z0-9_-]+)\.([0-9a-f]{64})\z/', $token, $parts)
        ) {
            throw $invalid;
        }
        $decoded = base64_decode(strtr($parts[1], '-_', '+/'), true);
        try {
            $claims = $decoded === false ? null : json_decode($decoded, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $invalid;
        }
        if (!is_array($claims) || !array_is_list($claims) || count($claims) !== 10 || !is_string($claims[1])) {
            throw $invalid;
        }
        [$version, $kid, $issuedEpoch, $uuid, $kind, $digest, $action, $scope, $issued, $expires] = $claims;
        $key = $this->keys[$kid] ?? null;
        $bookmarkBase = in_array($operation, ['register', 'remove'], true) && is_string($scope[1] ?? null)
            && preg_match('/\A(?:[a-f0-9-]{36})?\z/', $scope[1]) && $scope === [...$target, $scope[1]]
            ? $scope[1] : null;
        if (
            $version !== self::FORMAT || $key === null
            || !hash_equals(hash_hmac('sha256', 'operation:' . $parts[1], $key), $parts[2])
            || $issuedEpoch !== $epoch || $uuid !== $id || $kind !== $subject[0] || !is_string($digest)
            || !hash_equals($this->subjectDigest($subject, $key), $digest)
            || $action !== $operation || ($scope !== $target && $bookmarkBase === null)
            || !is_int($issued) || !is_int($expires) || $issued < 1 || $expires <= $issued
            || $expires - $issued > ($kind === 'guest' ? 86400 : self::LIFETIME)
        ) {
            throw $invalid;
        }
        $now = self::now($this->db);
        if ($issued > $now) {
            throw $invalid;
        }
        if ($now >= $expires) {
            throw self::expired();
        }
        $this->operationId = $id;
        $this->generation = $subject[2];
        $this->deadline = $expires;

        return $bookmarkBase;
    }

    /** Recheck the operation under the storage lock before reading the receipt. */
    public function checkWrite(?string $id, ?string $generation = null): void
    {
        if ($id === null || $id !== $this->operationId || $generation !== $this->generation) {
            throw new ForbiddenException('操作文脈が現在の利用者と一致しません。');
        }
        $this->checkDeadline();
    }

    /** Use the same MySQL clock as expiry cleanup immediately before the commit/write. */
    public function checkDeadline(): void
    {
        if ($this->deadline === null || self::now($this->db) >= $this->deadline) {
            throw self::expired();
        }
    }

    /** @return array{string,string} Active key ID and external epoch. */
    public function configuration(): array
    {
        $active = getenv('OPERATION_CONTEXT_ACTIVE_KEY');
        $epoch = getenv('OPERATION_CONTEXT_EPOCH');
        $raw = getenv('OPERATION_CONTEXT_KEYS');
        $failure = new ServiceUnavailableException('操作文脈を利用できません。時間をおいてお試しください。');
        if (
            !is_string($active) || !is_string($epoch) || !preg_match('/\A[A-Za-z0-9_-]{16,128}\z/', $epoch)
            || !is_string($raw) || strlen($raw) > 4096
        ) {
            throw $failure;
        }
        try {
            $epoch = IsolatedRestoreEpoch::effective($epoch);
        } catch (Throwable) {
            throw $failure;
        }
        try {
            $ring = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $failure;
        }
        if (!is_array($ring) || !isset($ring[$active])) {
            throw $failure;
        }
        $keys = [];
        foreach ($ring as $kid => $hex) {
            if (
                !is_string($kid) || !preg_match('/\A[A-Za-z][A-Za-z0-9_-]{0,31}\z/', $kid)
                || !is_string($hex) || !preg_match('/\A[0-9a-fA-F]{64}\z/', $hex)
            ) {
                throw $failure;
            }
            $keys[$kid] = (string)hex2bin($hex);
        }
        $this->keys = $keys;

        return [$active, $epoch];
    }

    /** Return seconds from the authoritative writer, independent of PHP or proxy wall clocks. */
    public static function now(Connection $db): int
    {
        try {
            if ($db->getDriver() instanceof Mysql) {
                $now = (int)$db->execute('SELECT UNIX_TIMESTAMP()')->fetchColumn(0);
                if ($now > 0) {
                    return $now;
                }
            }
        } catch (Throwable) {
            // Emit no underlying DSN, signature or database error details.
        }

        throw new ServiceUnavailableException('操作時刻を確認できません。');
    }

    /** @param array{string,string,?string} $subject Resolved actor. */
    private function subjectDigest(array $subject, string $key): string
    {
        return hash_hmac('sha256', 'subject:' . json_encode($subject, JSON_THROW_ON_ERROR), $key);
    }

    /** Guest mode cannot sign or authorize an operation for a member or a member-only action. */
    private static function requireActor(string $kind, string $operation): void
    {
        if (ReleaseMode::guest() && ($kind !== 'guest' || !in_array($operation, self::GUEST_OPERATIONS, true))) {
            throw new ForbiddenException('操作種別が無効です。');
        }
    }

    /** Ask the client to refresh the state instead of reissuing a request automatically. */
    private static function expired(): ConflictException
    {
        return new ConflictException('操作文脈の有効期限が切れました。最新の状態を確認してください。');
    }
}
