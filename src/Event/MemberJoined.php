<?php

declare(strict_types=1);

namespace Inferno\Event;

use Inferno\User\User;

/**
 * An account became active: right after registering, or once its e-mail
 * address was confirmed or an administrator approved it, where the board
 * asks for that. Dispatched after the page has been sent.
 */
final readonly class MemberJoined
{
    public function __construct(public User $member)
    {
    }
}
