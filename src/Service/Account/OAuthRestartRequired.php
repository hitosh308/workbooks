<?php
declare(strict_types=1);

namespace App\Service\Account;

use Cake\Http\Exception\ConflictException;

final class OAuthRestartRequired extends ConflictException
{
    /** Provide the same restart instruction to both OAuth and consent callers. */
    public function __construct()
    {
        parent::__construct('Googleログインを最初からやり直してください。');
    }
}
