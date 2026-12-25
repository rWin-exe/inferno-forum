<?php

declare(strict_types=1);

namespace Inferno\Group;

/** What a visitor is to a group, and what they may do there. */
final readonly class GroupStanding
{
    public function __construct(
        public bool $isMember = false,
        /** The group is the member's main group, which only administrators change. */
        public bool $isMainGroup = false,
        public bool $isLeader = false,
        /** May decide about requests, invite members and remove them: leaders, and who may manage members. */
        public bool $canManage = false,
        /** The open request or invitation, or the last answer. */
        public ?RequestState $state = null,
        /** What the leaders wrote when they declined or removed the member, or the inviting leader's note. */
        public string $reason = '',
        /** Until when the member can neither ask nor join after being declined or removed (0: now). */
        public int $waitsUntil = 0,
        public bool $canJoin = false,
        public bool $canRequest = false,
        public bool $canLeave = false,
    ) {
    }

    public function isInvited(): bool
    {
        return $this->state === RequestState::Invited;
    }

    public function hasRequested(): bool
    {
        return $this->state === RequestState::Requested;
    }
}
