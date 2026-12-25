<?php

declare(strict_types=1);

namespace Inferno\Http\Exception;

use Throwable;

final class BadRequestException extends HttpException
{
    public function __construct(?string $message = null, ?Throwable $previous = null)
    {
        parent::__construct(400, $message ?? 'The request could not be understood.', [], $previous, $message === null ? 'errors.message_400' : null);
    }
}
