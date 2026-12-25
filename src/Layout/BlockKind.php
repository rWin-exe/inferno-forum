<?php

declare(strict_types=1);

namespace Inferno\Layout;

/** What a block shows. */
enum BlockKind: string
{
    /** A text of the administrators' own. */
    case Text = 'text';
    case Featured = 'featured';
    case Online = 'online';
    case Birthdays = 'birthdays';
    case LatestPosts = 'latest_posts';
    case Popular = 'popular';
    case Unanswered = 'unanswered';
    case Statistics = 'statistics';

    /** @return non-empty-list<BlockPlace> */
    public function places(): array
    {
        return match ($this) {
            self::Text => BlockPlace::cases(),
            // Cards with pictures need the room.
            self::Featured => [BlockPlace::Top, BlockPlace::Bottom],
            default => [BlockPlace::Sidebar],
        };
    }

    /** Whether it lists something, so that administrators choose how much. */
    public function isList(): bool
    {
        return in_array($this, [self::LatestPosts, self::Popular, self::Unanswered], true);
    }

    /** The phrase over it, unless an administrator wrote another title; '' for a text, which may go without. */
    public function phrase(): string
    {
        return match ($this) {
            self::Text => '',
            self::Featured => 'featured.title',
            self::Online => 'forum.online_members',
            self::Birthdays => 'forum.birthdays_today',
            self::LatestPosts => 'forum.latest_posts',
            self::Popular => 'layout.popular',
            self::Unanswered => 'layout.unanswered',
            self::Statistics => 'common.board_statistics',
        };
    }
}
