<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

/** A poll in a post of a forum of WoltLab's, by its own numbers. */
final readonly class WoltlabPoll
{
    /**
     * @param array<int, string> $options by their numbers, in their order
     * @param list<array{int, int}> $votes member and option
     * @param int $closesAt 0 for never
     */
    public function __construct(
        public int $thread,
        public string $question,
        public array $options,
        public array $votes,
        public int $maxChoices,
        public int $createdAt,
        public int $closesAt,
        public bool $canChange = false,
        public bool $showsAfterVote = false,
    ) {
    }
}
