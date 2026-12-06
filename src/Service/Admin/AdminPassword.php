<?php
declare(strict_types=1);

namespace App\Service\Admin;

final class AdminPassword
{
    /** Reject known compromised values, account identifiers, and common predictable constructions. */
    public static function allowed(string $password, string $login): bool
    {
        if (strlen($password) > 512 || !mb_check_encoding($password, 'UTF-8')) {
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
