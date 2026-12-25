<?php

declare(strict_types=1);

namespace Inferno\EarlyPost;

/**
 * What became of the texts someone wrote before they had an account, or
 * while they were signed out, once the board tried to post them.
 */
final readonly class EarlyOutcome
{
    /**
     * @param list<PostedText> $posted in the order they were written
     * @param int $failed texts that could not be posted, kept with the reason
     * @param list<EarlyPost> $waiting texts that still wait for the account to become active
     * @param bool $documents whether they wait because the member has yet to accept the board's documents
     */
    public function __construct(
        public array $posted = [],
        public int $failed = 0,
        public array $waiting = [],
        public bool $documents = false,
    ) {
    }

    /** This outcome together with what happened before in the same request. */
    public function after(self $earlier): self
    {
        return new self(
            [...$earlier->posted, ...$this->posted],
            $earlier->failed + $this->failed,
            $this->waiting,
            $this->documents,
        );
    }

    public function isEmpty(): bool
    {
        return $this->posted === [] && $this->failed === 0 && $this->waiting === [];
    }

    public function latest(): ?PostedText
    {
        return array_last($this->posted);
    }

    public function held(): int
    {
        return count(array_filter($this->posted, static fn (PostedText $text): bool => $text->isHeld));
    }
}
