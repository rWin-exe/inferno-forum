<?php

declare(strict_types=1);

namespace Inferno\Event;

use Inferno\Forum\ContentState;
use Inferno\Forum\Post;
use Inferno\Forum\Thread;
use Inferno\User\User;

/**
 * A member started a thread; $post is its first post. Dispatched once both
 * are saved, after the page has been sent, also when the thread waits for
 * approval: check isVisible() before sharing it anywhere.
 */
final readonly class ThreadCreated
{
    public function __construct(
        public Thread $thread,
        public Post $post,
        public User $author,
    ) {
    }

    /** Whether everyone who may read the forum sees it (it does not wait for approval). */
    public function isVisible(): bool
    {
        return $this->thread->state === ContentState::Visible;
    }
}
