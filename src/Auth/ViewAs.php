<?php

declare(strict_types=1);

namespace Inferno\Auth;

use Inferno\Permission\Permission;
use Inferno\Permission\PermissionSet;
use Inferno\Session\Session;
use Inferno\Support\Value;

/**
 * Looking at the board as a group or as a guest sees it, to check
 * permissions: kept in the administrator's session, honoured only while
 * they still may manage groups, and strictly read-only (ViewAsGuard).
 */
final readonly class ViewAs
{
    private const string KEY = 'view_as';

    /**
     * @param list<int> $groupIds the groups to look through; [] for guests
     */
    public function start(Session $session, int $adminId, array $groupIds, string $label): void
    {
        $session->set(self::KEY, ['by' => $adminId, 'groups' => array_values(array_unique($groupIds)), 'label' => $label]);
    }

    public function stop(Session $session): void
    {
        $session->remove(self::KEY);
    }

    public function active(Session $session): bool
    {
        return is_array($session->get(self::KEY));
    }

    /**
     * What the session looks through, for this member with these (their own)
     * permissions; null when nothing, or when they may no longer manage groups.
     *
     * @return array{groups: list<int>, label: string}|null
     */
    public function current(Session $session, int $userId, PermissionSet $ownPermissions): ?array
    {
        $state = Value::map($session->get(self::KEY));
        if ($state === [] || Value::int($state['by'] ?? null) !== $userId || $userId === 0 || !$ownPermissions->has(Permission::AdminGroups)) {
            return null;
        }
        return ['groups' => Value::ints($state['groups'] ?? null), 'label' => Value::string($state['label'] ?? null)];
    }
}
