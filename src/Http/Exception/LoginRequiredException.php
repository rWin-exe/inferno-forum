<?php

declare(strict_types=1);

namespace Inferno\Http\Exception;

/**
 * Raised when a guest attempts an action that requires an account; rendered
 * as a redirect to the login page (or 401 for JSON clients).
 */
final class LoginRequiredException extends HttpException
{
    public function __construct(?string $message = null)
    {
        parent::__construct(401, $message ?? 'You must be logged in to do that.', phrase: $message === null ? 'errors.message_401' : null);
    }
}
