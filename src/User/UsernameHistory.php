<?php

declare(strict_types=1);

namespace Inferno\User;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;

/**
 * The names members gave up. For a while (Setting::FormerNameDays) an old
 * name stays its former holder's: nobody else can take it, and mentions of
 * it still reach them. Who was called what before is shown to the member and
 * to the team, not to everyone: a new name may be meant to leave an old one
 * behind.
 */
final readonly class UsernameHistory
{
    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Settings $settings,
        private UsernamePolicy $usernames,
    ) {
    }

    /**
     * Newest first.
     *
     * @return list<array{old_name: string, new_name: string, changed_at: int, by_member: bool}>
     */
    public function forUser(int $userId): array
    {
        return array_map(static fn (array $row): array => [
            'old_name' => (string) $row['old_name'],
            'new_name' => (string) $row['new_name'],
            'changed_at' => (int) $row['created_at'],
            'by_member' => (int) $row['changed_by_user_id'] === $userId,
        ], $this->db->select(
            'SELECT old_name, new_name, changed_by_user_id, created_at FROM username_changes WHERE user_id = ? ORDER BY created_at DESC, id DESC',
            [$userId],
        ));
    }

    /** The member themself, and those of the team who deal with members. */
    public static function visibleTo(Visitor $visitor, int $memberId): bool
    {
        return (!$visitor->isGuest && $visitor->id === $memberId)
            || $visitor->can(Permission::AdminMembers)
            || $visitor->can(Permission::ModWarnMembers)
            || $visitor->can(Permission::ModBanMembers);
    }

    /** When the member may choose a new name themself again; 0 when they may now. */
    public function nextChangeAt(int $userId): int
    {
        $days = $this->settings->int(Setting::UsernameChangeDays);
        if ($days === 0) {
            return 0;
        }
        // Only the member's own changes count: a name the team gave them can be replaced right away.
        $last = (int) $this->db->scalar('SELECT MAX(created_at) FROM username_changes WHERE user_id = ? AND changed_by_user_id = ?', [$userId, $userId]);
        $next = $last + $days * 86_400;
        return $last > 0 && $next > $this->clock->timestamp() ? $next : 0;
    }

    /** Whether someone other than $exceptUserId gave the name, or one that looks like it, up too recently for it to be taken. */
    public function heldForAnother(string $name, int $exceptUserId): bool
    {
        $since = $this->holdStart();
        return $since !== null && $this->db->scalar(
            'SELECT 1 FROM username_changes WHERE (old_key = ? OR old_skeleton = ?) AND user_id <> ? AND created_at >= ?',
            [$this->usernames->key($name), $this->usernames->skeleton($name), $exceptUserId, $since],
        ) !== null;
    }

    /**
     * Who gave each of the names up while it is still held for them, by
     * the name's key; a name given up twice belongs to whoever had it last.
     *
     * @param list<string> $keys
     * @return array<string, int>
     */
    public function recentHolders(array $keys): array
    {
        $since = $this->holdStart();
        if ($keys === [] || $since === null) {
            return [];
        }
        $holders = [];
        foreach ($this->db->select(
            'SELECT old_key, user_id FROM username_changes WHERE old_key IN (?) AND created_at >= ? ORDER BY created_at DESC, id DESC',
            [$keys, $since],
        ) as $row) {
            $holders[(string) $row['old_key']] ??= (int) $row['user_id'];
        }
        return $holders;
    }

    private function holdStart(): ?int
    {
        $days = $this->settings->int(Setting::FormerNameDays);
        return $days > 0 ? $this->clock->timestamp() - $days * 86_400 : null;
    }
}
