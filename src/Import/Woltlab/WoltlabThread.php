<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

/** A thread of a forum of WoltLab's, by its own numbers. */
final readonly class WoltlabThread
{
    /**
     * @param 'visible'|'moderated'|'deleted' $state
     * @param array{int, int, string}|null $deletion by whom, when and why
     * @param list<string> $prefixes their keys (see WoltlabPrefix); one could have several
     * @param list<int> $announcedIn the forums it stands above all others in, when it is an announcement
     */
    public function __construct(
        public int $id,
        public int $forum,
        public string $title,
        public int $user,
        public string $username,
        public int $createdAt,
        public int $views,
        public bool $isSticky,
        public bool $isClosed,
        public string $state,
        public ?array $deletion = null,
        public array $prefixes = [],
        public array $announcedIn = [],
        /** Marked as done, which is up to whoever started it. */
        public bool $isDone = false,
    ) {
    }
}
