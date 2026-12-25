<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

/** A group of a forum of WoltLab's, whichever version it is. */
final readonly class WoltlabGroup
{
    // What kind it is, by the numbers WoltLab gives them.
    public const int EVERYBODY = 1;
    public const int GUESTS = 2;
    public const int REGISTERED = 3;
    public const int OTHER = 4;
    /** Members let themselves in, ask its leaders, or are put into it by them. */
    public const int OPEN = 5;
    public const int ON_REQUEST = 6;
    public const int LED = 7;
    /** Whom nothing is kept from. */
    public const int OWNERS = 9;

    /**
     * @param array<string, int> $rights by the names of WoltlabRight: 1 for yes, 0 for no, -1 for never
     */
    public function __construct(
        public int $id,
        public int $kind,
        public string $title,
        public string $description = '',
        /** As it stands in the forum's own style for its members. */
        public string $color = '',
        public array $rights = [],
        /** Whether its members could do all administrators, or all moderators, could. */
        public bool $administrates = false,
        public bool $moderates = false,
        /** Whether they could do some of either, but not all. */
        public bool $hasPowers = false,
    ) {
    }
}
