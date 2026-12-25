<?php

declare(strict_types=1);

namespace Inferno\Group;

/** Where a member and a group stand that the member is not in. */
enum RequestState: string
{
    /** The member asked to join; the leaders decide. */
    case Requested = 'requested';
    /** A leader invited the member, who decides. */
    case Invited = 'invited';
    /** The leaders declined the request. */
    case Declined = 'declined';
    /** A leader took the member out of the group. */
    case Removed = 'removed';
    /** The member refused the invitation. */
    case Refused = 'refused';
}
