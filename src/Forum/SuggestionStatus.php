<?php

declare(strict_types=1);

namespace Inferno\Forum;

/** What the team says about a suggestion. */
enum SuggestionStatus: string
{
    case Open = 'open';
    case Planned = 'planned';
    case InProgress = 'in_progress';
    case Done = 'done';
    case Declined = 'declined';
    /** The same as another suggestion, which gets its votes. */
    case Duplicate = 'duplicate';

    /** Whether it can still be voted for. */
    public function isActive(): bool
    {
        return $this === self::Open || $this === self::Planned || $this === self::InProgress;
    }

    /** The status a new thread of this kind starts with, as stored: only suggestions have one. */
    public static function initial(ThreadType $type): string
    {
        return $type === ThreadType::Suggestion ? self::Open->value : '';
    }

    /**
     * The statuses that can still be voted for, as stored.
     *
     * @return list<string>
     */
    public static function active(): array
    {
        return array_values(array_map(
            static fn (self $status): string => $status->value,
            array_filter(self::cases(), static fn (self $status): bool => $status->isActive()),
        ));
    }

    /**
     * Those that can be given to a suggestion without saying more: a
     * duplicate also needs its original.
     *
     * @return list<self>
     */
    public static function settable(): array
    {
        return [self::Open, self::Planned, self::InProgress, self::Done, self::Declined];
    }

    public function icon(): string
    {
        return match ($this) {
            self::Open => 'lightbulb',
            self::Planned => 'calendar',
            self::InProgress => 'wrench',
            self::Done => 'check-circle',
            self::Declined => 'x',
            self::Duplicate => 'copy',
        };
    }

    /** The colour of its label (see .pill--* in app.css). */
    public function pill(): string
    {
        return match ($this) {
            self::Open => 'pill--question',
            self::Planned => 'pill--accent',
            self::InProgress => 'pill--sticky',
            self::Done => 'pill--success',
            self::Declined, self::Duplicate => '',
        };
    }
}
