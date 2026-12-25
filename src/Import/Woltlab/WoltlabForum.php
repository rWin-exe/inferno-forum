<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

/** A forum of WoltLab's, which calls it a board, whichever version it is. */
final readonly class WoltlabForum
{
    public function __construct(
        public int $id,
        /** The forum it is in; 0 at the top. */
        public int $parent,
        public string $title,
        public string $description,
        public int $order,
        /** @var 'forum'|'category'|'link' */
        public string $kind = 'forum',
        /** Where it leads, if it only leads elsewhere. */
        public string $link = '',
        public bool $isClosed = false,
        /** Left out of the list of forums. */
        public bool $isHidden = false,
        /** Behind a password, as forums of version 2 could be. */
        public bool $isLocked = false,
        /** Members read only the threads they started. */
        public bool $isPrivate = false,
        /** A post can be marked as the best answer. */
        public bool $takesAnswers = false,
        public bool $countsPosts = true,
        public string $sort = '',
    ) {
    }
}
