<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Auth\Visitor;
use Inferno\Formatter\Formatter;
use Inferno\Forum\Node;
use Inferno\Forum\Thread;
use Inferno\Support\Str;

/**
 * The placeholders of macro replies and saved replies: {member} (who started
 * the thread), {thread} (its title), {forum} (where it is) and {moderator}
 * (who writes). Each value shows as written: a title with asterisks or an @
 * adds no formatting and mentions nobody.
 */
final class Placeholders
{
    public const array NAMES = ['{member}', '{thread}', '{forum}', '{moderator}'];

    public static function fill(string $text, Visitor $moderator, Thread $thread, ?Node $forum): string
    {
        $values = [$thread->username, $thread->title, $forum->title ?? '', $moderator->username];
        return strtr($text, array_combine(
            self::NAMES,
            array_map(static fn (string $value): string => Formatter::escapeText(Str::squish($value)), $values),
        ));
    }
}
