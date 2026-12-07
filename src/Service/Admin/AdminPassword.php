<?php
declare(strict_types=1);

namespace App\Service\Admin;

use InvalidArgumentException;

final class AdminPassword
{
    private const BCRYPT_MAX_BYTES = 72;

    /** Select the writer using the algorithms registered by this PHP build. */
    private static function usesBcrypt(): bool
    {
        return !in_array('argon2id', password_algos(), true);
    }

    /** Describe the active length policy on both the form and its rejection page. */
    public static function lengthRequirement(): string
    {
        return self::usesBcrypt() ? '15〜128文字、かつUTF-8で72バイト以内' : '15〜128文字';
    }

    /** Exclude inputs that bcrypt cannot represent in full. */
    private static function fitsBcrypt(string $password): bool
    {
        return strlen($password) <= self::BCRYPT_MAX_BYTES && !str_contains($password, "\0");
    }

    /** Hash a validated password or a generated temporary credential. */
    public static function hash(string $password): string
    {
        if (!self::usesBcrypt()) {
            return password_hash($password, PASSWORD_ARGON2ID);
        }
        if (!self::fitsBcrypt($password)) {
            throw new InvalidArgumentException('bcryptの入力はNULを含まない72バイト以内の文字列に限ります。');
        }

        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    /** Apply the stored hash's input limits across login, reauthentication and reuse checks. */
    public static function verify(string $password, string $hash): bool
    {
        if (strlen($password) > 512 || (str_starts_with($hash, '$2') && !self::fitsBcrypt($password))) {
            return false;
        }

        return password_verify($password, $hash);
    }

    /** Reject known compromised values, account identifiers, and common predictable constructions. */
    public static function allowed(string $password, string $login): bool
    {
        if (
            strlen($password) > 512 || (self::usesBcrypt() && !self::fitsBcrypt($password))
            || !mb_check_encoding($password, 'UTF-8')
        ) {
            return false;
        }
        $length = mb_strlen($password, 'UTF-8');
        $folded = mb_strtolower($password, 'UTF-8');
        $predictable = '/^(?:\s*|(.{1,12})\1+|(?:password|qwerty|letmein|administrator|1234567890)[\W\d]*)$/iuD';
        if (
            $length < 15 || $length > 128 || preg_match('/\p{C}/u', $password)
            || strcasecmp(trim($password), $login) === 0
            || preg_match($predictable, $password)
        ) {
            return false;
        }
        $blocked = file(RESOURCES . 'admin/common-passwords.sha256', FILE_IGNORE_NEW_LINES);

        return is_array($blocked) && $blocked !== [] && !in_array(hash('sha256', $folded), $blocked, true);
    }
}
