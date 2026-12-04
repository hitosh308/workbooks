<?php
declare(strict_types=1);

namespace App\Service\Practice;

use Cake\Http\Exception\ConflictException;

final class DuplicateConflict extends ConflictException
{
}
