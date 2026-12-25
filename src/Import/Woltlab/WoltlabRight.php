<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

/** What groups may in forums, by the names WoltLab has had for it since version 3 of Burning Board. */
enum WoltlabRight: string
{
    /** See that the forum is there, go into it, and read what is in it. */
    case View = 'canViewBoard';
    case Enter = 'canEnterBoard';
    case Read = 'canReadThread';
    case ReadOwn = 'canReadOwnThread';
    case Start = 'canStartThread';
    case Reply = 'canReplyThread';
    case ReplyOwn = 'canReplyOwnThread';
    case StartFreely = 'canStartThreadWithoutModeration';
    case ReplyFreely = 'canReplyThreadWithoutModeration';
    /** A moderator's: read the threads of others where members read only their own. */
    case ReadPrivate = 'canReadPrivateThread';

    /** What it is called among what a group may everywhere. */
    public function option(): string
    {
        return ($this === self::ReadPrivate ? 'mod.board.' : 'user.board.') . $this->value;
    }
}
