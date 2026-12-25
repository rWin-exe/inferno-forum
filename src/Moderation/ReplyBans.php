<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\ContentState;
use Inferno\Forum\Thread;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionSet;
use Inferno\Support\Str;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\View\Runtime;

/**
 * Keeps one member from replying to one thread: a lighter step than a
 * warning when a member derails a single discussion. Whoever may ban members
 * from replying in a forum may do it there, but not to themselves, to staff
 * or to moderators of that forum. A ban ends by itself or when lifted; ended
 * bans stop applying at once and are cleared away later.
 */
final readonly class ReplyBans
{
    /** Lengths offered, in days; 0 lasts until a moderator lifts the ban. */
    public const array DURATIONS = [1, 3, 7, 30, 0];

    public const int REASON_MAX = 200;

    private const string SELECT = 'SELECT b.thread_id, b.reason, b.expires_at, b.created_at,
            m.id AS member_id, m.username AS member_username, m.avatar_version AS member_avatar_version, mg.style AS member_style,
            o.id AS moderator_id, o.username AS moderator_username, o.avatar_version AS moderator_avatar_version, og.style AS moderator_style
        FROM thread_reply_bans b
        JOIN users m ON m.id = b.user_id
        LEFT JOIN user_groups mg ON mg.id = m.primary_group_id
        LEFT JOIN users o ON o.id = b.banned_by_user_id
        LEFT JOIN user_groups og ON og.id = o.primary_group_id';

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private UserRepository $users,
        private PermissionService $permissions,
        private AlertService $alerts,
        private ModerationLog $log,
    ) {
    }

    /** The ban that keeps a member from replying to a thread now, if there is one. */
    public function active(int $threadId, int $userId): ?ReplyBan
    {
        $now = $this->clock->timestamp();
        // Hardly anybody is banned: who did it, and when, is looked up only then.
        if ($userId <= 0 || $this->db->scalar('SELECT 1 FROM thread_reply_bans WHERE thread_id = ? AND user_id = ? AND (expires_at = 0 OR expires_at > ?)', [$threadId, $userId, $now]) === null) {
            return null;
        }
        $row = $this->db->first(
            self::SELECT . ' WHERE b.thread_id = ? AND b.user_id = ? AND (b.expires_at = 0 OR b.expires_at > ?)',
            [$threadId, $userId, $now],
        );
        return $row === null ? null : ReplyBan::fromRow($row);
    }

    /**
     * The bans that apply in a thread now, newest first.
     *
     * @return list<ReplyBan>
     */
    public function forThread(int $threadId): array
    {
        return array_map(ReplyBan::fromRow(...), $this->db->select(
            self::SELECT . ' WHERE b.thread_id = ? AND (b.expires_at = 0 OR b.expires_at > ?) ORDER BY b.created_at DESC, b.user_id',
            [$threadId, $this->clock->timestamp()],
        ));
    }

    public function countActive(int $threadId): int
    {
        return (int) $this->db->scalar(
            'SELECT COUNT(*) FROM thread_reply_bans WHERE thread_id = ? AND (expires_at = 0 OR expires_at > ?)',
            [$threadId, $this->clock->timestamp()],
        );
    }

    /**
     * The ban that keeps the visitor from replying to a thread, if one does.
     * A member who has since joined the staff or come to moderate the forum
     * is no longer kept out.
     */
    public function against(Visitor $visitor, Thread $thread): ?ReplyBan
    {
        if ($visitor->isGuest || ($visitor->user->isStaff ?? false)
            || $visitor->can(Permission::ModReplyBan, $thread->nodeId) || $visitor->can(Permission::ModLockThreads, $thread->nodeId)) {
            return null;
        }
        return $this->active($thread->id, $visitor->id);
    }

    public function canManage(Visitor $visitor, Thread $thread): bool
    {
        return !$visitor->isGuest && $visitor->can(Permission::ModReplyBan, $thread->nodeId);
    }

    /**
     * Keeps a member from replying, or changes the ban they already have. The
     * member is told when they can open the thread.
     */
    public function ban(Visitor $visitor, Thread $thread, string $username, int $days, string $reason): User
    {
        if (!$this->canManage($visitor, $thread)) {
            throw new ForbiddenException();
        }
        $translator = Runtime::translator();
        // "@Name", as in a mention, names the same member.
        $username = ltrim(Str::squish(Str::clean($username, multiline: false)), '@');
        $reason = Str::squish(Str::clean($reason, multiline: false));
        $member = $username === '' ? null : $this->users->findByUsername($username);
        $rights = $member !== null ? $this->permissions->load($member->permissionCombinationId) : PermissionSet::none();

        $errors = [];
        if ($member === null) {
            $errors['username'] = $translator->get('moderation.reply_ban_error_member');
        } elseif ($this->isProtected($visitor, $thread, $member, $rights)) {
            $errors['username'] = $translator->get('moderation.reply_ban_refused');
        }
        if (!in_array($days, self::DURATIONS, true)) {
            $errors['days'] = $translator->get('moderation.reply_ban_error_days');
        }
        if (mb_strlen($reason) > self::REASON_MAX) {
            $errors['reason'] = $translator->get('moderation.reply_ban_error_reason', ['max' => self::REASON_MAX]);
        }
        if ($errors !== [] || $member === null) {
            throw new ValidationException($errors, ['username' => $username, 'days' => (string) $days, 'reason' => $reason]);
        }

        $now = $this->clock->timestamp();
        $this->db->transaction(function (Connection $db) use ($visitor, $thread, $member, $days, $reason, $now): void {
            $db->upsert('thread_reply_bans', [
                'thread_id' => $thread->id,
                'user_id' => $member->id,
                'banned_by_user_id' => $visitor->id,
                'reason' => $reason,
                'expires_at' => $days === 0 ? 0 : $now + $days * 86_400,
                'created_at' => $now,
            ], ['thread_id', 'user_id']);
            $this->log->record($visitor, 'thread_reply_ban', 'thread', $thread->id, $thread->title, $member->id, [
                'member' => $member->username,
                'days' => $days,
                'reason' => $reason,
            ]);
        });
        // An alert about a thread the member cannot open would lead nowhere.
        if ($thread->state === ContentState::Visible && $rights->has(Permission::ViewNode, $thread->nodeId)) {
            $this->alerts->send($member->id, $visitor->user?->summary(), AlertType::ReplyBan, 'thread', $thread->id, ['title' => $thread->title]);
        }
        return $member;
    }

    /** Lets a member reply again; false when they were not banned. */
    public function lift(Visitor $visitor, Thread $thread, int $userId): bool
    {
        if (!$this->canManage($visitor, $thread)) {
            throw new ForbiddenException();
        }
        return $this->db->transaction(function (Connection $db) use ($visitor, $thread, $userId): bool {
            $username = (string) $db->scalar('SELECT username FROM users WHERE id = ?', [$userId]);
            // Two moderators lifting the same ban: only one of them lifts it.
            if ($db->execute('DELETE FROM thread_reply_bans WHERE thread_id = ? AND user_id = ?', [$thread->id, $userId]) === 0) {
                return false;
            }
            $this->log->record($visitor, 'thread_reply_unban', 'thread', $thread->id, $thread->title, $userId, ['member' => $username]);
            return true;
        });
    }

    /** Clears bans that have ended; they stopped applying when they ended. */
    public function purgeExpired(): int
    {
        return $this->db->execute('DELETE FROM thread_reply_bans WHERE expires_at > 0 AND expires_at <= ?', [$this->clock->timestamp()]);
    }

    /** Yourself, staff and whoever moderates the forum are not kept out by a reply ban. */
    private function isProtected(Visitor $visitor, Thread $thread, User $member, PermissionSet $rights): bool
    {
        return $member->id === $visitor->id
            || $member->isStaff
            || $rights->has(Permission::ModReplyBan, $thread->nodeId)
            || $rights->has(Permission::ModLockThreads, $thread->nodeId);
    }
}
