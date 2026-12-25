<?php

declare(strict_types=1);

namespace Inferno\Event;

use Inferno\Auth\Visitor;
use Inferno\Forum\Node;
use Inferno\Forum\Post;
use Inferno\Forum\Thread;

/**
 * A member is about to post: a new thread ($thread is null), a reply, or an
 * edit ($post is the post as it is). Nothing is saved yet, and the board's
 * own checks have passed. Listeners can refuse it, with a reason the member
 * sees, or hold a new thread or reply back until a moderator approves it.
 *
 * An edit cannot be held back, only refused. Nor is anything held back that
 * $visitor may post without approval (moderators): use reject() for what
 * nobody may post.
 */
final class PostSubmitting
{
    private ?string $rejection = null;
    private bool $held = false;
    private string $holdReason = '';

    public function __construct(
        /** Who posts it: the author of a new post, or whoever edits one. */
        public readonly Visitor $visitor,
        public readonly Node $node,
        public readonly ?Thread $thread,
        public readonly ?Post $post,
        /** A new thread's title, or the title an edit of a thread's first post gives it ("" otherwise). */
        public readonly string $title,
        public readonly string $message,
        /** @var array<int, string> texts and web addresses entered into the fields of the thread, by field */
        public readonly array $fields = [],
    ) {
    }

    public function isEdit(): bool
    {
        return $this->post !== null;
    }

    /** Refuses it; the member sees $reason (the first one given) and can change what they wrote. */
    public function reject(string $reason): void
    {
        $this->rejection ??= $reason;
    }

    /**
     * Saves a new thread or reply, but only its author and moderators see it
     * until a moderator approves it. $reason tells the moderators why it
     * waits, never the author: a few words for people to read (the first one
     * given counts).
     */
    public function holdForApproval(string $reason = ''): void
    {
        $this->held = true;
        if ($this->holdReason === '') {
            $this->holdReason = $reason;
        }
    }

    public function rejection(): ?string
    {
        return $this->rejection;
    }

    public function isHeld(): bool
    {
        return $this->held && $this->post === null;
    }

    /** What moderators are told about why it is held, if a listener said anything. */
    public function holdReason(): string
    {
        return $this->holdReason;
    }
}
