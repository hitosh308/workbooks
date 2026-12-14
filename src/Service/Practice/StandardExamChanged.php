<?php
declare(strict_types=1);

namespace App\Service\Practice;

use Cake\Http\Exception\ConflictException;

final class StandardExamChanged extends ConflictException
{
    /** Explain that the learner must confirm the current target. */
    public function __construct()
    {
        parent::__construct('演習対象の試験版が変更されました。資格詳細で確認してください。');
    }
}
