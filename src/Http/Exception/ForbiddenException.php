<?php

declare(strict_types=1);

namespace Inferno\Http\Exception;

use Throwable;

final class ForbiddenException extends HttpException
{
    /** @param string $code a code of its own for programs, or '' for "forbidden" */
    public function __construct(?string $message = null, ?Throwable $previous = null, string $code = '')
    {
        parent::__construct(403, $message ?? 'You do not have permission to view this page or perform this action.', [], $previous, $message === null ? 'errors.message_403' : null, fixedCode: $code);
    }
}
