<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

/** A file of a post or message, by the forum's own numbers. */
final readonly class WoltlabFile
{
    /**
     * @param int $owner the post or message
     * @param list<string> $places where it may lie, below the forum's directory
     */
    public function __construct(
        public int $id,
        public bool $ofPost,
        public int $owner,
        public int $user,
        public string $name,
        public int $createdAt,
        public int $downloads,
        public array $places,
    ) {
    }
}
