<?php

declare(strict_types=1);

namespace Inferno\Invitation;

use Inferno\User\UserSummary;

/** By whose invitation, or through which link of the board, a member came. */
final readonly class InvitationOrigin
{
    public function __construct(
        /** Null for a link of the board, and when the inviter's account is gone. */
        public ?UserSummary $inviter,
        /** What administrators called the link, or ''. */
        public string $link,
        public int $at,
    ) {
    }
}
