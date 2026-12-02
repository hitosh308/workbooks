<?php
declare(strict_types=1);

namespace App\Service\Account;

enum MemberAuthStatus: string
{
    case Authenticated = 'AUTHENTICATED';
    case Anonymous = 'ANONYMOUS';
    case InvalidSession = 'INVALID_SESSION';
    case ExpiredSession = 'EXPIRED_SESSION';
    case RevokedSession = 'REVOKED_SESSION';
    case AccountDisabled = 'ACCOUNT_DISABLED';
    case ReconsentRequired = 'RECONSENT_REQUIRED';
    case CorruptState = 'CORRUPT_STATE';
    case StorageUnavailable = 'STORAGE_UNAVAILABLE';
}
