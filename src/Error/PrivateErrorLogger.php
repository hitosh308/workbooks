<?php
declare(strict_types=1);

namespace App\Error;

use Cake\Error\ErrorLogger;
use Cake\Error\PhpError;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/** Keep severity and source location without persisting user data from failed requests. */
final class PrivateErrorLogger extends ErrorLogger
{
    /** @inheritDoc */
    public function getRequestContext(ServerRequestInterface $request): string
    {
        return '';
    }

    /** @inheritDoc */
    protected function getMessage(Throwable $exception, bool $isPrevious = false, bool $includeTrace = false): string
    {
        return sprintf(
            '%s in %s on line %d',
            $exception::class,
            basename($exception->getFile()),
            $exception->getLine(),
        );
    }

    /** @inheritDoc */
    protected function getErrorMessage(PhpError $error, bool $includeTrace = false): string
    {
        return sprintf(
            'PHP %s in %s on line %d',
            $error->getLabel(),
            basename($error->getFile() ?? ''),
            $error->getLine(),
        );
    }
}
