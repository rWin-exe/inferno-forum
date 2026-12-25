<?php

declare(strict_types=1);

namespace Inferno\Poll;

final readonly class Poll
{
    /**
     * @param int $maxChoices 1 = one answer, 0 = any number, n = up to n answers
     * @param int $closeAt 0 = no end date
     * @param list<PollOption> $options in display order
     */
    public function __construct(
        public int $threadId,
        public string $question,
        public int $maxChoices,
        public bool $changeVote,
        public PollResults $results,
        public int $closeAt,
        public int $voterCount,
        public int $createdAt,
        public array $options,
    ) {
    }

    public function isClosed(int $now): bool
    {
        return $this->closeAt !== 0 && $this->closeAt <= $now;
    }

    public function isMultipleChoice(): bool
    {
        return $this->maxChoices !== 1;
    }

    /** How many options a member may choose. */
    public function choiceLimit(): int
    {
        $count = count($this->options);
        return $this->maxChoices === 0 ? $count : min($this->maxChoices, $count);
    }

    /**
     * Share of voters who chose the option, 0–100. In multiple-choice polls
     * the shares add up to more than 100.
     */
    public function percentage(PollOption $option): int
    {
        return $this->voterCount === 0 ? 0 : (int) round(100 * $option->voteCount / $this->voterCount);
    }

    public function option(int $id): ?PollOption
    {
        return array_find($this->options, static fn (PollOption $o): bool => $o->id === $id);
    }
}
