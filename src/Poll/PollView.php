<?php

declare(strict_types=1);

namespace Inferno\Poll;

/**
 * A poll as one visitor sees it: their own choices and what they may do.
 */
final readonly class PollView
{
    /**
     * @param list<int> $choices option ids the visitor voted for
     */
    public function __construct(
        public Poll $poll,
        public array $choices,
        public bool $isClosed,
        public bool $canVote,
        public bool $canChangeVote,
        public bool $showResults,
        public bool $canManage,
    ) {
    }

    public function hasVoted(): bool
    {
        return $this->choices !== [];
    }

    public function chose(PollOption $option): bool
    {
        return in_array($option->id, $this->choices, true);
    }

    /** Whether the voting form is the main content (instead of the results). */
    public function showsForm(): bool
    {
        return $this->canVote && !$this->hasVoted();
    }
}
