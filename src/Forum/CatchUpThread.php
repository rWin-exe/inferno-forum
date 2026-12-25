<?php

declare(strict_types=1);

namespace Inferno\Forum;

/** One watched thread on the catch-up page with the first of its unread replies. */
final readonly class CatchUpThread
{
    /**
     * @param list<Post> $posts the unread replies shown, oldest first, with their authors
     * @param int $unreadCount all unread replies, the shown ones included (capped at CatchUp::MAX_COUNT)
     * @param int $readUpTo where the read mark goes once the shown replies are read
     * @param ?int $nextPostId the first unread reply not shown, if there is one
     */
    public function __construct(
        public Thread $thread,
        public array $posts,
        public int $unreadCount,
        public int $readUpTo,
        public ?int $nextPostId,
    ) {
    }
}
