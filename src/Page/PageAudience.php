<?php

declare(strict_types=1);

namespace Inferno\Page;

/** Who can open a page of the board's own. */
enum PageAudience: string
{
    case Everyone = 'everyone';
    case Members = 'members';
    case Staff = 'staff';
}
