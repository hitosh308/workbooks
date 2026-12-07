<?php
declare(strict_types=1);

namespace App\Service\Admin;

/** Isolated PHPUnit process modelling a PHP build with bcrypt alone. */
function password_algos(): array
{
    return [PASSWORD_BCRYPT];
}
