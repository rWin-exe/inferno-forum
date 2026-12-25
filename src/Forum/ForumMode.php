<?php

declare(strict_types=1);

namespace Inferno\Forum;

/** Which kind of threads a forum holds. */
enum ForumMode: string
{
    case Discussions = 'discussions';
    /** The author chooses: a discussion or a question. */
    case Mixed = 'mixed';
    case Questions = 'questions';
    /** Members vote for the threads, and the team gives them a status. */
    case Suggestions = 'suggestions';
    /** Listed as cards with a cover image and a teaser. */
    case Articles = 'articles';

    /** The kind every thread of the forum has, or null where several kinds may stand side by side. */
    public function fixedType(): ?ThreadType
    {
        return match ($this) {
            self::Questions => ThreadType::Question,
            self::Suggestions => ThreadType::Suggestion,
            self::Articles => ThreadType::Article,
            self::Discussions, self::Mixed => null,
        };
    }

    /** The kind a new thread gets when its author asks for this one. */
    public function typeFor(ThreadType $requested): ThreadType
    {
        return match ($this) {
            self::Discussions => ThreadType::Discussion,
            self::Mixed => $requested === ThreadType::Question ? ThreadType::Question : ThreadType::Discussion,
            self::Questions => ThreadType::Question,
            self::Suggestions => ThreadType::Suggestion,
            self::Articles => ThreadType::Article,
        };
    }

    /** Whether members can ask questions here (and list the unsolved ones). */
    public function hasQuestions(): bool
    {
        return $this === self::Mixed || $this === self::Questions;
    }

    public function hasSuggestions(): bool
    {
        return $this === self::Suggestions;
    }

    public function hasArticles(): bool
    {
        return $this === self::Articles;
    }

    /** The phrase of the button that starts a thread here. */
    public function startPhrase(): string
    {
        return match ($this) {
            self::Suggestions => 'suggestions.new',
            self::Articles => 'articles.new',
            default => 'forum.new_thread',
        };
    }

    /** What the forum's own threads are first sorted by, unless its settings say otherwise. */
    public function naturalSort(): ThreadSort
    {
        return match ($this) {
            self::Suggestions => ThreadSort::Votes,
            // A new comment does not make an old article news.
            self::Articles => ThreadSort::Created,
            default => ThreadSort::LastPost,
        };
    }
}
