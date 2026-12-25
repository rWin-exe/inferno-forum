<?php

declare(strict_types=1);

namespace Inferno\Event;

use Inferno\Forum\Post;
use Inferno\Forum\Thread;
use Inferno\User\User;

/**
 * A moderator approved a thread or a reply that waited for approval: from
 * now on everyone who may read the thread sees it. ThreadCreated or
 * PostCreated came when it was written, with isVisible() false; this is the
 * moment to share it. Dispatched after the page has been sent.
 */
final readonly class ContentApproved
{
    public function __construct(
        public Thread $thread,
        public Post $post,
        /** The post's author, if the account still exists. */
        public ?User $author,
        public User $moderator,
    ) {
    }

    /** Whether a whole thread was approved (its first post), not a reply. */
    public function isThread(): bool
    {
        return $this->post->id === $this->thread->firstPostId;
    }
}
