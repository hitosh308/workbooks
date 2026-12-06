<?php
declare(strict_types=1);

namespace App\Service\Account;

use Cake\Http\Exception\HttpException;

final class MemberAuthException extends HttpException
{
    /** Map the internal authentication state to a public HTTP response. */
    public function __construct(public readonly MemberAuthStatus $status)
    {
        [$code, $message] = match ($status) {
            MemberAuthStatus::AccountDisabled => [403, 'このアカウントではログインできません。運営窓口にお問い合わせください。'],
            MemberAuthStatus::ReconsentRequired => [403, 'ログイン画面で新しい規約をご確認ください。'],
            MemberAuthStatus::CorruptState, MemberAuthStatus::StorageUnavailable =>
                [503, '現在ログイン状態を確認できません。復旧後にもう一度お試しください。'],
            default => [401, 'ログインし直してください。'],
        };
        parent::__construct($message, $code);
    }

    /** Expire only cookies that the server has identified as unusable. */
    public function clearCookie(): bool
    {
        return in_array($this->status, [
            MemberAuthStatus::InvalidSession, MemberAuthStatus::ExpiredSession, MemberAuthStatus::RevokedSession,
        ], true);
    }
}
