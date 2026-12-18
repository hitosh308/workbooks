<?php
declare(strict_types=1);

namespace App\Service\Admin;

use RuntimeException;
use Throwable;

final class PresentationApprovalFailure extends RuntimeException
{
    /** Report the failed item without exposing the database error in the response. */
    public function __construct(int $id, Throwable $previous)
    {
        parent::__construct('明細 #' . $id . ' の更新または監査の記録に失敗しました。', 503, $previous);
    }
}
