<?php

declare(strict_types=1);

namespace Inferno\Http\Exception;

use Throwable;

final class NotFoundException extends HttpException
{
    public function __construct(?string $message = null, ?Throwable $previous = null)
    {
        parent::__construct(404, $message ?? 'The requested page could not be found.', [], $previous, $message === null ? 'errors.message_404' : null);
    }
}
