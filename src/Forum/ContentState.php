<?php

declare(strict_types=1);

namespace Inferno\Forum;

enum ContentState: string
{
    case Visible = 'visible';
    /** Awaiting approval; visible to the author and moderators. */
    case Moderated = 'moderated';
    /** Soft-deleted; visible to moderators with the permission. */
    case Deleted = 'deleted';
}
