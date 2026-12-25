<?php

declare(strict_types=1);

namespace Inferno\Invitation;

/** Whether an invitation still lets someone in, and if not, why. */
enum InvitationState: string
{
    case Open = 'open';
    case UsedUp = 'used_up';
    case Expired = 'expired';
    case Revoked = 'revoked';
    /** The member who gave it out may not invite people at the moment, or is banned. */
    case Suspended = 'suspended';
}
