<?php

declare(strict_types=1);

namespace Inferno\Invitation;

use Inferno\User\UserSummary;

/** An invitation in the list of whoever gave it out, or of the administrators. */
final readonly class ListedInvitation
{
    /**
     * @param string $url the link to pass on
     * @param list<UserSummary> $joined members who came through it, latest first; not more than a few of them
     * @param int $joinedCount how many there are in all
     * @param int $pendingCount accounts made with it that are not active yet: the address is not confirmed, or the team has to decide
     */
    public function __construct(
        public Invitation $invitation,
        public InvitationState $state,
        public string $url,
        public ?UserSummary $creator,
        public string $group,
        public array $joined,
        public int $joinedCount,
        public int $pendingCount,
    ) {
    }
}
