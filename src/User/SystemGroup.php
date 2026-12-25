<?php

declare(strict_types=1);

namespace Inferno\User;

/**
 * Groups created by the installer. Their ids are stable; admins can rename
 * them and change their permissions, but not delete them.
 */
enum SystemGroup: int
{
    case Guest = 1;
    case Registered = 2;
    case Administrator = 3;
    case Moderator = 4;
}
