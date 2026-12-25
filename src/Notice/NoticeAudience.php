<?php

declare(strict_types=1);

namespace Inferno\Notice;

enum NoticeAudience: string
{
    case All = 'all';
    case Guests = 'guests';
    case Members = 'members';
    /** Members of a group marked as staff. */
    case Staff = 'staff';

    /** Whether the notice can be limited to members below a message count. */
    public function allowsNewcomers(): bool
    {
        return $this === self::All || $this === self::Members;
    }
}
