<?php

declare(strict_types=1);

namespace Inferno\User;

use Inferno\Settings\Setting;
use Inferno\Settings\Settings;

/** Who may create an account by themselves. */
enum RegistrationMode: string
{
    case Open = 'open';
    /** Only people who open a valid invitation. */
    case Invite = 'invite';
    case Closed = 'closed';

    public static function of(Settings $settings): self
    {
        return self::tryFrom($settings->string(Setting::RegistrationMode)) ?? self::Closed;
    }
}
