<?php

declare(strict_types=1);

namespace Inferno\Profile;

use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Database\Connection;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\User\User;
use Inferno\User\UserState;
use Inferno\User\UserSummary;
use Inferno\View\Runtime;

/**
 * Members following each other. Following someone fills the "Following"
 * page of What's new with what they write and, unless turned off, brings an
 * alert when they start a thread the follower can read. The followed member
 * gets an alert too; it goes away again when they are unfollowed.
 */
final readonly class FollowService
{
    /** How many members one member may follow. */
    public const int LIMIT = 1000;

    /** How many followers hear about a new thread at most: those who followed most recently. */
    public const int NOTIFY_LIMIT = 2000;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private AlertService $alerts,
    ) {
    }

    /**
     * @return bool whether the member was not followed before
     * @throws ValidationException when the member cannot be followed
     */
    public function follow(User $user, User $target): bool
    {
        $error = match (true) {
            $target->id === $user->id => 'follow.error_self',
            $target->state !== UserState::Valid => 'follow.error_unavailable',
            $this->followingCount($user->id) >= self::LIMIT => 'follow.error_limit',
            default => null,
        };
        if ($error !== null) {
            throw new ValidationException(['follow' => Runtime::translator()->get($error, ['name' => $target->username, 'max' => self::LIMIT])]);
        }
        $added = $this->db->insertIgnore('member_follows', [
            'user_id' => $user->id,
            'followed_user_id' => $target->id,
            'created_at' => $this->clock->timestamp(),
        ], ['user_id', 'followed_user_id']);
        if ($added) {
            // The alert is about this pair: content is the followed member, the actor the follower.
            $this->alerts->send($target->id, $user->summary(), AlertType::Follow, 'user', $target->id);
        }
        return $added;
    }

    public function unfollow(int $userId, int $targetId): void
    {
        if ($this->db->delete('member_follows', ['user_id' => $userId, 'followed_user_id' => $targetId]) > 0) {
            $this->alerts->retract(AlertType::Follow, 'user', $targetId, $userId);
        }
    }

    public function isFollowing(int $userId, int $targetId): bool
    {
        return $userId > 0 && $targetId > 0
            && $this->db->scalar('SELECT 1 FROM member_follows WHERE user_id = ? AND followed_user_id = ?', [$userId, $targetId]) !== null;
    }

    public function followingCount(int $userId): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM member_follows WHERE user_id = ?', [$userId]);
    }

    public function followerCount(int $userId): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM member_follows WHERE followed_user_id = ?', [$userId]);
    }

    /**
     * The members someone follows who still have an active account.
     *
     * @return list<int>
     */
    public function followedIds(int $userId): array
    {
        return array_map(intval(...), $this->db->column(
            "SELECT f.followed_user_id FROM member_follows f INNER JOIN users u ON u.id = f.followed_user_id
             WHERE f.user_id = ? AND u.state = 'valid'",
            [$userId],
        ));
    }

    /**
     * Followers who may hear about a new thread, those who followed most recently first.
     *
     * @return list<int>
     */
    public function followersToNotify(int $userId): array
    {
        return array_map(intval(...), $this->db->column(
            'SELECT user_id FROM member_follows WHERE followed_user_id = ? ORDER BY created_at DESC, user_id DESC LIMIT ' . self::NOTIFY_LIMIT,
            [$userId],
        ));
    }

    /**
     * The members someone follows (or with $followers, who follow them), by name.
     *
     * @return list<array{member: UserSummary, since: int}>
     */
    public function list(int $userId, bool $followers = false, int $limit = 100, int $offset = 0): array
    {
        [$mine, $theirs] = $followers ? ['followed_user_id', 'user_id'] : ['user_id', 'followed_user_id'];
        $rows = $this->db->select(
            "SELECT u.id, u.username, u.avatar_version, g.style, f.created_at FROM member_follows f
             INNER JOIN users u ON u.id = f.{$theirs} LEFT JOIN user_groups g ON g.id = u.primary_group_id
             WHERE f.{$mine} = ? AND u.state = 'valid' ORDER BY u.username, u.id LIMIT ? OFFSET ?",
            [$userId, $limit, $offset],
        );
        return array_map(static fn (array $row): array => [
            'member' => new UserSummary((int) $row['id'], (string) $row['username'], (int) $row['avatar_version'], (string) ($row['style'] ?? '')),
            'since' => (int) $row['created_at'],
        ], $rows);
    }
}
