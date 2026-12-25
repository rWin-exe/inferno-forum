<?php

declare(strict_types=1);

namespace Inferno\Event;

use Inferno\Forum\Post;
use Inferno\Forum\Thread;
use Inferno\User\User;

/**
 * A post was edited, by its author or a moderator ($editor). $post is the
 * post as it is now; $previousMessage what it said before. Dispatched after
 * the page has been sent.
 */
final readonly class PostEdited
{
    public function __construct(
        public Thread $thread,
        public Post $post,
        public User $editor,
        public string $previousMessage,
    ) {
    }
}
