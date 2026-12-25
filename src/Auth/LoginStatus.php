<?php

declare(strict_types=1);

namespace Inferno\Auth;

enum LoginStatus
{
    case Success;
    case TwoFactorRequired;
    case InvalidCredentials;
    case Throttled;
    case Disabled;
}
