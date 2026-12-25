<?php

declare(strict_types=1);

namespace Inferno\Import;

/**
 * What a group of the old board could do in one of its forums.
 *
 * Several of its groups can be one here (all kinds of members are
 * "Registered"). Then what any of them could do, all may: see with().
 */
final readonly class ForumAccess
{
    /**
     * @param list<ForumRight> $never what its members may not, whatever their other groups may;
     *        without seeing the forum, nothing in it
     */
    public function __construct(
        public bool $view,
        public bool $read,
        /** Read the threads of others too, not only those its members started. */
        public bool $others = true,
        /** Start threads and reply; null where the old board did not decide it by forum. */
        public ?bool $start = null,
        public ?bool $reply = null,
        /** What its members wrote waited until somebody approved it. */
        public bool $threadsHeld = false,
        public bool $repliesHeld = false,
        public array $never = [],
    ) {
    }

    /** Neither sees the forum nor writes there. */
    public static function none(): self
    {
        return new self(view: false, read: false, others: false, start: false, reply: false);
    }

    public static function all(): self
    {
        return new self(view: true, read: true, start: true, reply: true);
    }

    /** Whether its members may do this there, by this group alone: nobody reads what they do not see, or answers what they do not read. */
    public function may(ForumRight $right): bool
    {
        return match ($right) {
            ForumRight::View => $this->view,
            ForumRight::Read => $this->view && $this->read,
            ForumRight::Others => $this->view && $this->read && $this->others,
            ForumRight::Start => $this->view && $this->read && $this->start === true,
            ForumRight::Reply => $this->view && $this->read && $this->reply === true,
        };
    }

    /** Whether what its members write waits for approval. */
    public function holds(ForumRight $right): bool
    {
        return ($right === ForumRight::Start && $this->threadsHeld) || ($right === ForumRight::Reply && $this->repliesHeld);
    }

    /** The same, but refusing its members this for good, whatever their other groups may. */
    public function refusing(ForumRight $right): self
    {
        return clone($this, ['never' => [...$this->never, $right]]);
    }

    public function refuses(ForumRight $right): bool
    {
        return in_array($right, $this->never, true) || in_array(ForumRight::View, $this->never, true);
    }

    /** Together with another group of the old board that is the same one here. */
    public function with(?self $other): self
    {
        if ($other === null) {
            return $this;
        }
        $startsFreely = ($this->start === true && !$this->threadsHeld) || ($other->start === true && !$other->threadsHeld);
        $repliesFreely = ($this->reply === true && !$this->repliesHeld) || ($other->reply === true && !$other->repliesHeld);
        return new self(
            view: $this->view || $other->view,
            read: $this->read || $other->read,
            others: ($this->read && $this->others) || ($other->read && $other->others),
            start: $this->start === null && $other->start === null ? null : $this->start === true || $other->start === true,
            reply: $this->reply === null && $other->reply === null ? null : $this->reply === true || $other->reply === true,
            threadsHeld: !$startsFreely && ($this->threadsHeld || $other->threadsHeld),
            repliesHeld: !$repliesFreely && ($this->repliesHeld || $other->repliesHeld),
            never: [...$this->never, ...$other->never],
        );
    }

    /** The same for somebody who sees the forum and reads it, whatever else. */
    public function reading(): self
    {
        return clone($this, ['view' => true, 'read' => true]);
    }

    /** The same without the right to write. */
    public function silent(): self
    {
        return clone($this, ['start' => $this->start === null ? null : false, 'reply' => $this->reply === null ? null : false]);
    }
}
