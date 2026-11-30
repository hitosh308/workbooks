<?php
declare(strict_types=1);

namespace App\Error;

use Cake\Error\Renderer\WebExceptionRenderer;
use Throwable;

final class UiExceptionRenderer extends WebExceptionRenderer
{
    /**
     * Render safe messages for every web exception, including in development.
     */
    protected function _template(Throwable $exception, string $method, int $code): string
    {
        return $this->template = $code < 500 ? 'error400' : 'error500';
    }
}
