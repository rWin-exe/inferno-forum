<?php

declare(strict_types=1);

namespace Inferno\Forum;

enum ThreadType: string
{
    case Discussion = 'discussion';
    /** Has an unsolved or solved state: one reply can be marked as the solution. */
    case Question = 'question';
    /** Members vote for it, and the team gives it a status (see SuggestionStatus). */
    case Suggestion = 'suggestion';
    /** Read from top to bottom, with a cover image and the replies as comments (see Articles). */
    case Article = 'article';

    public function icon(): string
    {
        return match ($this) {
            self::Discussion => 'messages',
            self::Question => 'question',
            self::Suggestion => 'lightbulb',
            self::Article => 'book',
        };
    }
}
