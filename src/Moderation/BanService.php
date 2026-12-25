<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Support\Str;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\View\Runtime;

/**
 * Banning and unbanning members. Banned members can still sign in (they
 * see the ban notice) but act with guest permissions; temporary bans are
 * lifted by the cron task. Every ban and every lifted ban is in the
 * moderation log, whichever page it came from, so a member's case file
 * shows them all.
 */
final readonly class BanService
{
    public function __construct(
        private Connection $db,
        private Clock $clock,
        private UserRepository $users,
        private ModerationLog $log,
    ) {
    }

    /** Why the visitor may not ban this member or lift their ban, or null: not the team, nor oneself. */
    public function refusal(Visitor $visitor, User $member): ?string
    {
        return match (true) {
            !$visitor->can(Permission::ModBanMembers) => Runtime::translator()->get('errors.no_permission'),
            $member->isStaff || $member->id === $visitor->id => Runtime::translator()->get('admin.cannot_ban_staff'),
            default => null,
        };
    }

    /**
     * Bans for $days days, or permanently with 0.
     *
     * @param array<string, scalar|null> $details more for the log, such as the warning points that led to the ban
     */
    public function ban(Visitor $by, User $member, int $days, string $reason, array $details = []): void
    {
        $now = $this->clock->timestamp();
        $days = max(0, $days);
        $reason = mb_substr(Str::squish(Str::clean($reason, multiline: false)), 0, 255);
        $this->db->transaction(function (Connection $db) use ($by, $member, $days, $reason, $details, $now): void {
            $db->upsert('bans', [
                'user_id' => $member->id,
                'banned_by_user_id' => $by->id,
                'reason' => $reason,
                'created_at' => $now,
                'expires_at' => $days === 0 ? 0 : $now + $days * 86_400,
            ], ['user_id']);
            $this->users->update($member->id, ['is_banned' => true]);
            $this->log->record($by, 'member_ban', 'user', $member->id, $member->username, $member->id, ['days' => $days, 'reason' => $reason, ...$details]);
        });
    }

    /** Lifts the member's ban; false when there was none. */
    public function lift(Visitor $by, User $member): bool
    {
        return $this->db->transaction(function (Connection $db) use ($by, $member): bool {
            $lifted = $db->delete('bans', ['user_id' => $member->id]) > 0 || $member->isBanned;
            $this->users->update($member->id, ['is_banned' => false]);
            if ($lifted) {
                $this->log->record($by, 'member_unban', 'user', $member->id, $member->username, $member->id);
            }
            return $lifted;
        });
    }

    /**
     * The member's current ban: when it ends (0: never), why, and who made it.
     *
     * @return array{expires_at: int, reason: string, created_at: int, banned_by_user_id: int}|null
     */
    public function current(int $userId): ?array
    {
        $row = $this->db->first('SELECT expires_at, reason, created_at, banned_by_user_id FROM bans WHERE user_id = ?', [$userId]);
        return $row === null ? null : [
            'expires_at' => (int) $row['expires_at'],
            'reason' => (string) $row['reason'],
            'created_at' => (int) $row['created_at'],
            'banned_by_user_id' => (int) $row['banned_by_user_id'],
        ];
    }
}
