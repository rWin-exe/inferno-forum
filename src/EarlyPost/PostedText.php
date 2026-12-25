<?php

declare(strict_types=1);

namespace Inferno\EarlyPost;

use Inferno\Forum\Post;
use Inferno\Forum\Thread;

/** An early post that the board has just posted for its author. */
final readonly class PostedText
{
    public function __construct(
        public Thread $thread,
        public Post $post,
        /** Whether it started the thread. */
        public bool $isThread,
        /** Whether it waits for a moderator's approval. */
        public bool $isHeld,
    ) {
    }
}
