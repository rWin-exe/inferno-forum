<?php

declare(strict_types=1);

namespace Inferno\Forum;

use SortDirection;

enum ThreadSort: string
{
    case LastPost = 'last_post';
    case Created = 'created';
    case Replies = 'replies';
    case Views = 'views';
    case Title = 'title';
    /** How many members support a suggestion; for the other kinds of threads always 0. */
    case Votes = 'votes';

    public function column(): string
    {
        return match ($this) {
            // The last post's time; for a sunk thread, when it was started.
            self::LastPost => 't.bumped_at',
            self::Created => 't.created_at',
            self::Replies => 't.reply_count',
            self::Views => 't.view_count',
            self::Title => 't.title',
            self::Votes => 't.vote_count',
        };
    }

    public function defaultDirection(): SortDirection
    {
        return $this === self::Title ? SortDirection::Ascending : SortDirection::Descending;
    }

    /**
     * The orders a forum of this kind offers, votes first where there are any.
     *
     * @return list<self>
     */
    public static function offeredIn(ForumMode $mode): array
    {
        $sorts = [self::LastPost, self::Created, self::Replies, self::Views, self::Title];
        return $mode->hasSuggestions() ? [self::Votes, ...$sorts] : $sorts;
    }
}
