<?php

declare(strict_types=1);

namespace Inferno\Auth\Oidc;

/** What a service with fixed addresses says about the board's client ID and secret. */
enum ClientCheck
{
    case Accepted;
    case Refused;
    /** The client is known, but the board's redirect address is not entered there. */
    case RedirectUnknown;
}
