<?php

declare(strict_types=1);

namespace Inferno\Profile;

use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\MessageRenderer;
use Inferno\Forum\PostingService;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\Moderation\ModerationLog;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Security\ContentFilter;
use Inferno\Security\RateLimiter;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\User\IgnoreService;
use Inferno\User\User;
use Inferno\User\UserState;
use Inferno\View\Runtime;
use Inferno\Warning\PostingHolds;
use Time\Duration;

/**
 * Profile posts: short messages on a member's profile ("Congratulations on
 * the new job!"). They take the inline formatting of signatures. The member
 * decides who may write them: any member, only the members they follow, or
 * nobody; members they ignore never can. The author, the member and
 * moderators can delete them.
 *
 * There is no approval queue for them, so whoever still needs approval for
 * forum posts (new members, members with many warning points) waits until
 * that is over, and the word filter refuses what it would hold.
 */
final readonly class ProfilePostService
{
    public const int MAX_LENGTH = 1000;
    public const int PER_PAGE = 20;

    /** postingStatus(): may write. */
    public const string ALLOWED = 'allowed';
    /** The member does not take profile posts from the visitor. */
    public const string CLOSED = 'closed';
    /** The visitor's own posts still need approval elsewhere. */
    public const string NOT_YET = 'not_yet';
    /** No right to write on profiles at all. */
    public const string DENIED = 'denied';

    private const string AUTHOR_SQL = 'SELECT pp.*, a.avatar_version AS author_avatar_version, ag.style AS author_style FROM profile_posts pp
        LEFT JOIN users a ON a.id = pp.user_id LEFT JOIN user_groups ag ON ag.id = a.primary_group_id';

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private MessageRenderer $renderer,
        private ContentFilter $filter,
        private Settings $settings,
        private AlertService $alerts,
        private FollowService $follows,
        private IgnoreService $ignores,
        private ModerationLog $log,
        private RateLimiter $limiter,
        private PermissionService $permissions,
        private PostingHolds $holds,
    ) {
    }

    /** Whether the visitor may write on the member's profile, as one of the constants above. */
    public function postingStatus(Visitor $visitor, User $owner): string
    {
        $user = $visitor->user;
        if ($user === null || $owner->state !== UserState::Valid || !$visitor->can(Permission::PostOnProfiles)) {
            return self::DENIED;
        }
        if (!$visitor->can(Permission::ModProfilePosts)) {
            $held = $this->settings->int(Setting::NewMemberModeratedPosts);
            if (($held > 0 && $user->messageCount < $held) || $this->holds->isHeld($user)) {
                return self::NOT_YET;
            }
        }
        if ($user->id === $owner->id || $visitor->can(Permission::ModProfilePosts)) {
            return self::ALLOWED;
        }
        $open = match ($owner->profilePostsFrom) {
            'nobody' => false,
            'followed' => $this->follows->isFollowing($owner->id, $user->id),
            default => true,
        };
        return $open && !$this->ignores->isIgnoring($owner->id, $user->id) ? self::ALLOWED : self::CLOSED;
    }

    /**
     * @throws ValidationException|TooManyRequestsException
     */
    public function create(Visitor $visitor, User $owner, string $message): ProfilePost
    {
        $user = $visitor->requireMember();
        $status = $this->postingStatus($visitor, $owner);
        if ($status !== self::ALLOWED) {
            throw new ValidationException(['message' => Runtime::translator()->get('profile_posts.cannot_' . $status, ['name' => $owner->username])]);
        }
        $message = mb_trim(Str::clean($message));
        $length = Str::length($message);
        if ($length === 0) {
            throw new ValidationException(['message' => Runtime::translator()->get('validation.required')]);
        }
        if ($length > self::MAX_LENGTH) {
            throw new ValidationException(['message' => Runtime::translator()->get('validation.max_length', ['max' => self::MAX_LENGTH])], ['message' => $message]);
        }
        $moderator = $visitor->can(Permission::ModProfilePosts);
        if (!$moderator && ($word = $this->filter->match($message)) !== null) {
            // There is no queue to hold it in, so filtered words are refused.
            throw new ValidationException(['message' => Runtime::translator()->get('posting.filtered', ['word' => $word])], ['message' => $message]);
        }
        $formatted = $this->renderer->render($message, inline: true, allowImages: false);
        if (!$moderator && $user->messageCount < PostingService::NEW_MEMBER_MESSAGES && $formatted->linkCount > $this->settings->int(Setting::NewMemberMaxLinks)) {
            throw new ValidationException(['message' => Runtime::translator()->get('profile_posts.too_many_links')], ['message' => $message]);
        }
        if (!$visitor->can(Permission::BypassFloodCheck)) {
            $wait = $this->limiter->hit(RateLimiter::bucket('profile-post', (string) $user->id), 20, Duration::fromMinutes(10));
            if ($wait !== null) {
                throw new TooManyRequestsException($wait, Runtime::translator()->get('posting.flood', ['seconds' => $wait->seconds]));
            }
        }

        $now = $this->clock->timestamp();
        $id = $this->db->insert('profile_posts', [
            'profile_user_id' => $owner->id,
            'user_id' => $user->id,
            'username' => $user->username,
            'message' => $message,
            'message_html' => $formatted->html,
            'render_version' => $this->renderer->version(),
            'state' => ProfilePost::VISIBLE,
            'ip' => $visitor->ip,
            'created_at' => $now,
        ]);
        $author = $user->summary();
        $data = ['title' => $owner->username];
        if ($owner->id !== $user->id) {
            $this->alerts->send($owner->id, $author, AlertType::ProfilePost, 'profile_post', $id, $data);
        }
        // Mentioned members who may see profiles hear of it; the member whose profile it is already did.
        $mentioned = array_values(array_diff($formatted->mentionedUserIds, [$owner->id, $user->id]));
        if ($mentioned !== []) {
            foreach ($this->db->select("SELECT id, permission_combination_id FROM users WHERE id IN (?) AND state = 'valid' AND is_banned = 0", [array_slice($mentioned, 0, 25)]) as $row) {
                if ($this->permissions->load((int) $row['permission_combination_id'])->has(Permission::ViewProfiles)) {
                    $this->alerts->send((int) $row['id'], $author, AlertType::Mention, 'profile_post', $id, $data);
                }
            }
        }
        return $this->find($id) ?? throw new \LogicException('The profile post vanished after it was written.');
    }

    public function find(int $id): ?ProfilePost
    {
        $row = $this->db->first(self::AUTHOR_SQL . ' WHERE pp.id = ?', [$id]);
        return $row === null ? null : ProfilePost::fromRow($row);
    }

    /** Moderators also see deleted profile posts, marked as such. */
    public function seesDeleted(Visitor $visitor): bool
    {
        return $visitor->can(Permission::ModProfilePosts);
    }

    /**
     * One page of the posts on a profile, newest first, without those by
     * members the visitor ignores.
     *
     * @return list<ProfilePost>
     */
    public function forProfile(Visitor $visitor, int $profileUserId, int $page): array
    {
        [$where, $params] = $this->profileWhere($visitor, $profileUserId);
        $rows = $this->db->select(
            self::AUTHOR_SQL . " WHERE {$where} ORDER BY pp.created_at DESC, pp.id DESC LIMIT ? OFFSET ?",
            [...$params, self::PER_PAGE, (max(1, $page) - 1) * self::PER_PAGE],
        );
        return $this->freshen(array_map(ProfilePost::fromRow(...), $rows));
    }

    public function countForProfile(Visitor $visitor, int $profileUserId): int
    {
        [$where, $params] = $this->profileWhere($visitor, $profileUserId);
        return (int) $this->db->scalar("SELECT COUNT(*) FROM profile_posts pp WHERE {$where}", $params);
    }

    /** The page of the profile a post is on, for links to it. */
    public function pageOf(Visitor $visitor, ProfilePost $post): int
    {
        [$where, $params] = $this->profileWhere($visitor, $post->profileUserId);
        $newer = (int) $this->db->scalar(
            "SELECT COUNT(*) FROM profile_posts pp WHERE {$where} AND (pp.created_at > ? OR (pp.created_at = ? AND pp.id > ?))",
            [...$params, $post->createdAt, $post->createdAt, $post->id],
        );
        return intdiv($newer, self::PER_PAGE) + 1;
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function profileWhere(Visitor $visitor, int $profileUserId): array
    {
        $where = 'pp.profile_user_id = ?';
        $params = [$profileUserId];
        if (!$this->seesDeleted($visitor)) {
            $where .= ' AND pp.state = ?';
            $params[] = ProfilePost::VISIBLE;
        }
        $ignored = $this->ignores->ignoredIds($visitor->id);
        if ($ignored !== []) {
            $where .= ' AND pp.user_id NOT IN (?)';
            $params[] = $ignored;
        }
        return [$where, $params];
    }

    /**
     * Visible profile posts by the given members since $since, newest first,
     * with the members whose profiles they are on (for What's new).
     *
     * @param list<int> $userIds
     * @return list<ProfilePost>
     */
    public function byMembers(array $userIds, int $since, int $limit, int $beforeTime = 0, int $beforeId = 0, bool $olderOnly = false): array
    {
        if ($userIds === []) {
            return [];
        }
        [$cursorSql, $cursorParams] = match (true) {
            $beforeTime === 0 => ['', []],
            $olderOnly => [' AND pp.created_at < ?', [$beforeTime]],
            default => [' AND (pp.created_at < ? OR (pp.created_at = ? AND pp.id < ?))', [$beforeTime, $beforeTime, $beforeId]],
        };
        $rows = $this->db->select(
            "SELECT pp.*, a.avatar_version AS author_avatar_version, ag.style AS author_style,
                    o.username AS owner_username, o.avatar_version AS owner_avatar_version, og.style AS owner_style
             FROM profile_posts pp
             INNER JOIN users o ON o.id = pp.profile_user_id LEFT JOIN user_groups og ON og.id = o.primary_group_id
             LEFT JOIN users a ON a.id = pp.user_id LEFT JOIN user_groups ag ON ag.id = a.primary_group_id
             WHERE pp.user_id IN (?) AND pp.created_at >= ?{$cursorSql} AND pp.state = 'visible' AND o.state = 'valid'
             ORDER BY pp.created_at DESC, pp.id DESC LIMIT ?",
            [$userIds, $since, ...$cursorParams, $limit],
        );
        return $this->freshen(array_map(ProfilePost::fromRow(...), $rows));
    }

    public function canDelete(Visitor $visitor, ProfilePost $post): bool
    {
        if ($visitor->isGuest || !$post->isVisible()) {
            return false;
        }
        return $visitor->id === $post->userId || $visitor->id === $post->profileUserId || $visitor->can(Permission::ModProfilePosts);
    }

    public function canRestore(Visitor $visitor, ProfilePost $post): bool
    {
        return !$post->isVisible() && $visitor->can(Permission::ModProfilePosts);
    }

    public function canReport(Visitor $visitor, ProfilePost $post): bool
    {
        return !$visitor->isGuest && $post->isVisible() && $post->userId !== $visitor->id && $visitor->can(Permission::Report);
    }

    /** Deletes softly: moderators can still read and restore it. Moderators deleting someone else's post log it. */
    public function delete(Visitor $visitor, ProfilePost $post, User $owner): void
    {
        $changed = $this->db->update('profile_posts', [
            'state' => ProfilePost::DELETED,
            'deleted_at' => $this->clock->timestamp(),
            'deleted_by_user_id' => $visitor->id,
        ], ['id' => $post->id, 'state' => ProfilePost::VISIBLE]);
        if ($changed === 0) {
            return;
        }
        $this->alerts->retract(AlertType::ProfilePost, 'profile_post', $post->id);
        $this->alerts->retract(AlertType::Mention, 'profile_post', $post->id);
        if ($visitor->id !== $post->userId && $visitor->id !== $post->profileUserId) {
            $this->log->record($visitor, 'profile_post_delete', 'user', $owner->id, $owner->username, $post->userId, ['profile_post' => $post->id]);
        }
    }

    public function restore(Visitor $visitor, ProfilePost $post, User $owner): void
    {
        $changed = $this->db->update('profile_posts', ['state' => ProfilePost::VISIBLE, 'deleted_at' => 0, 'deleted_by_user_id' => 0], ['id' => $post->id, 'state' => ProfilePost::DELETED]);
        if ($changed > 0) {
            $this->log->record($visitor, 'profile_post_restore', 'user', $owner->id, $owner->username, $post->userId, ['profile_post' => $post->id]);
        }
    }

    /**
     * Re-renders posts stored by an older formatter version, persisting the result.
     *
     * @param list<ProfilePost> $posts
     * @return list<ProfilePost>
     */
    private function freshen(array $posts): array
    {
        $version = $this->renderer->version();
        return array_map(function (ProfilePost $post) use ($version): ProfilePost {
            if ($post->renderVersion === $version) {
                return $post;
            }
            $html = $this->renderer->render($post->message, inline: true, allowImages: false)->html;
            $this->db->update('profile_posts', ['message_html' => $html, 'render_version' => $version], ['id' => $post->id]);
            return $post->withHtml($html, $version);
        }, $posts);
    }
}
