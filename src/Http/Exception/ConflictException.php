<?php

declare(strict_types=1);

namespace Inferno\Http\Exception;

use Throwable;

final class ConflictException extends HttpException
{
    public function __construct(?string $message = null, ?Throwable $previous = null)
    {
        parent::__construct(409, $message ?? 'This action conflicts with the current state.', [], $previous, $message === null ? 'errors.message_409' : null);
    }
}
