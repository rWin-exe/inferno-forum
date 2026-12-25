<?php

declare(strict_types=1);

namespace Inferno\User;

enum UserState: string
{
    case Valid = 'valid';
    /** Registered but has not confirmed the e-mail address yet. */
    case EmailPending = 'email_pending';
    /** Awaiting manual approval by staff. */
    case Moderated = 'moderated';
    /** Account closed; cannot sign in. */
    case Disabled = 'disabled';

    /** Whether the member may act with their full group permissions. */
    public function isActive(): bool
    {
        return $this === self::Valid;
    }
}
