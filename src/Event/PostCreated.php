<?php

declare(strict_types=1);

namespace Inferno\Event;

use Inferno\Forum\ContentState;
use Inferno\Forum\Post;
use Inferno\Forum\Thread;
use Inferno\User\User;

/**
 * A member replied in a thread (a thread's first post comes with
 * ThreadCreated instead). Dispatched once the reply is saved, after the page
 * has been sent, also when it waits for approval: check isVisible() before
 * sharing it anywhere.
 */
final readonly class PostCreated
{
    public function __construct(
        public Thread $thread,
        public Post $post,
        public User $author,
    ) {
    }

    /** Whether everyone who may read the thread sees the reply (neither waits for approval). */
    public function isVisible(): bool
    {
        return $this->post->state === ContentState::Visible && $this->thread->state === ContentState::Visible;
    }
}
