<?php

declare(strict_types=1);

namespace Inferno\User;

use Inferno\Database\Connection;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\View\Runtime;

/**
 * Members a member does not want to hear from. Their posts are collapsed,
 * they cannot start conversations with the member, and their activity
 * does not cause alerts or e-mails. Staff cannot be ignored.
 */
final class IgnoreService
{
    public const int LIMIT = 1000;

    /** @var array<int, list<int>> */
    private array $memo = [];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    public function ignore(User $user, User $target): void
    {
        $error = match (true) {
            $target->id === $user->id => 'ignore.error_self',
            $target->isStaff => 'ignore.error_staff',
            count($this->ignoredIds($user->id)) >= self::LIMIT => 'ignore.error_limit',
            default => null,
        };
        if ($error !== null) {
            throw new ValidationException(['username' => Runtime::translator()->get($error, ['name' => $target->username, 'max' => self::LIMIT])]);
        }
        $this->db->insertIgnore('user_ignores', [
            'user_id' => $user->id,
            'ignored_user_id' => $target->id,
            'created_at' => $this->clock->timestamp(),
        ], ['user_id', 'ignored_user_id']);
        unset($this->memo[$user->id]);
    }

    public function unignore(int $userId, int $targetId): void
    {
        $this->db->delete('user_ignores', ['user_id' => $userId, 'ignored_user_id' => $targetId]);
        unset($this->memo[$userId]);
    }

    /**
     * @return list<int>
     */
    public function ignoredIds(int $userId): array
    {
        if ($userId === 0) {
            return [];
        }
        return $this->memo[$userId] ??= array_map(intval(...), $this->db->column('SELECT ignored_user_id FROM user_ignores WHERE user_id = ?', [$userId]));
    }

    public function isIgnoring(int $userId, int $targetId): bool
    {
        return $userId > 0 && $targetId > 0 && in_array($targetId, $this->ignoredIds($userId), true);
    }

    /**
     * Of the given members, those who ignore $authorId.
     *
     * @param list<int> $userIds
     * @return array<int, true>
     */
    public function whoIgnore(int $authorId, array $userIds): array
    {
        if ($authorId <= 0 || $userIds === []) {
            return [];
        }
        return array_fill_keys(array_map(intval(...), $this->db->column(
            'SELECT user_id FROM user_ignores WHERE ignored_user_id = ? AND user_id IN (?)',
            [$authorId, array_values(array_unique($userIds))],
        )), true);
    }
}
