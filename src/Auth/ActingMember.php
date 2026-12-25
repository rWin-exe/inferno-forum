<?php

declare(strict_types=1);

namespace Inferno\Auth;

use Inferno\Permission\StaffRights;
use Inferno\Session\Session;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\User\UserRepository;
use Inferno\User\UserState;

/**
 * A member acting without a request, for work they asked for earlier (a
 * thread change planned for later, a thread to publish later): with the
 * rights they have when it is carried out, never the ones they had when
 * they asked.
 */
final readonly class ActingMember
{
    public function __construct(
        private UserRepository $users,
        private Settings $settings,
    ) {
    }

    /**
     * The member as a visitor, or null when the account can no longer act.
     * $ip is where they asked from, for content kept with an address.
     */
    public function visitor(int $userId, string $ip = ''): ?Visitor
    {
        $user = $userId > 0 ? $this->users->findWithPermissions($userId) : null;
        if ($user === null || $user->state !== UserState::Valid || $user->isBanned || $user->permissions === null) {
            return null;
        }
        $permissions = $user->permissions;
        // Staff rights that wait for two-step verification wait here as well.
        if (!$user->hasTwoFactor && StaffRights::heldIn($permissions) && $this->settings->bool(Setting::StaffTwoStep)) {
            $permissions = StaffRights::withheldFrom($permissions);
        }
        return new Visitor($user, $permissions, Session::start(), $ip);
    }
}
