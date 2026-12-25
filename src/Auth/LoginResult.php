<?php

declare(strict_types=1);

namespace Inferno\Auth;

use Inferno\User\User;
use Time\Duration;

final readonly class LoginResult
{
    public function __construct(
        public LoginStatus $status,
        public ?User $user = null,
        public ?Duration $retryAfter = null,
    ) {
    }
}
