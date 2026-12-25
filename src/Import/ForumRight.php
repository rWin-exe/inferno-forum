<?php

declare(strict_types=1);

namespace Inferno\Import;

use Inferno\Permission\Permission;

/**
 * What an import carries over about a group in a forum. The numbers are bits,
 * so that several fit in one.
 */
enum ForumRight: int
{
    /** See the forum in the list; without it, none of the others counts. */
    case View = 1;
    case Read = 2;
    /** Read what others started, too. */
    case Others = 4;
    case Start = 8;
    case Reply = 16;

    public function permission(): Permission
    {
        return match ($this) {
            self::View => Permission::ViewNode,
            self::Read => Permission::ViewThreads,
            self::Others => Permission::ViewOthersThreads,
            self::Start => Permission::PostThread,
            self::Reply => Permission::PostReply,
        };
    }

    public function isWriting(): bool
    {
        return $this === self::Start || $this === self::Reply;
    }
}
