<?php

declare(strict_types=1);

namespace Inferno\Layout;

use Inferno\Auth\Visitor;

/** Who sees a link of a menu or a block. It hides nothing that is secret: what a link leads to has rights of its own. */
enum Audience: string
{
    case Everyone = 'everyone';
    case Guests = 'guests';
    case Members = 'members';
    /** Members of a group marked as staff. */
    case Staff = 'staff';

    public function includes(Visitor $visitor): bool
    {
        return match ($this) {
            self::Everyone => true,
            self::Guests => $visitor->isGuest,
            self::Members => !$visitor->isGuest,
            self::Staff => $visitor->user?->isStaff === true,
        };
    }
}
