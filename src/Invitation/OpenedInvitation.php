<?php

declare(strict_types=1);

namespace Inferno\Invitation;

use Inferno\User\UserSummary;

/** An invitation as the invited sees it: whether it works, from whom it comes and into which group it leads. */
final readonly class OpenedInvitation
{
    public function __construct(
        public Invitation $invitation,
        public InvitationState $state,
        /** Null for a link of the board. */
        public ?UserSummary $inviter,
        /** The group's name, or '' for none. */
        public string $group,
    ) {
    }

    public function isUsable(): bool
    {
        return $this->state === InvitationState::Open;
    }
}
