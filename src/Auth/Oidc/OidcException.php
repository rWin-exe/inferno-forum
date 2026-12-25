<?php

declare(strict_types=1);

namespace Inferno\Auth\Oidc;

use RuntimeException;

/**
 * Something went wrong talking to a sign-in provider or checking what it
 * sent. The message is for the log and the administrator; members are told
 * only that signing in with the provider did not work.
 */
class OidcException extends RuntimeException
{
    public function __construct(
        string $message,
        /** The provider's name, when it is known. */
        public readonly string $provider = '',
    ) {
        parent::__construct($message);
    }
}
