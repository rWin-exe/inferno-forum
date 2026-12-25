<?php

declare(strict_types=1);

namespace Inferno\Forum;

/** Which threads the list of a suggestion forum shows. */
enum SuggestionFilter: string
{
    /** Those that can still be voted for: what a visit starts with. */
    case Active = 'active';
    case Planned = 'planned';
    case InProgress = 'in_progress';
    case Done = 'done';
    case Declined = 'declined';
    /** Duplicates as well. */
    case All = 'all';
    /** Those the visitor supports. */
    case Mine = 'mine';

    /**
     * The statuses it lists, as stored, or null for any.
     *
     * @return list<string>|null
     */
    public function statuses(): ?array
    {
        return match ($this) {
            // Other kinds of threads, such as those from before the forum took suggestions, have none.
            self::Active => ['', ...SuggestionStatus::active()],
            self::Planned, self::InProgress, self::Done, self::Declined => [$this->value],
            self::All, self::Mine => null,
        };
    }
}
