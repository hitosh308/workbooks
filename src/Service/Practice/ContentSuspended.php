<?php
declare(strict_types=1);

namespace App\Service\Practice;

use Cake\Http\Exception\GoneException;

final class ContentSuspended extends GoneException
{
}
