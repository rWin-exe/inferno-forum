<?php

declare(strict_types=1);

namespace Inferno\Poll;

/**
 * A validated poll definition from a form.
 */
final readonly class PollInput
{
    /**
     * @param list<string> $newOptions options to add, in order
     * @param array<int, string> $existingOptions option id => label (edits only)
     * @param ?int $closeInDays null = keep the current end date (edits), 0 = no end date
     */
    public function __construct(
        public string $question,
        public array $newOptions,
        public array $existingOptions,
        public int $maxChoices,
        public bool $changeVote,
        public PollResults $results,
        public ?int $closeInDays,
    ) {
    }
}
