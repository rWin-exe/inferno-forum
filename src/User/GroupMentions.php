<?php

declare(strict_types=1);

namespace Inferno\User;

use Inferno\Database\Connection;
use Inferno\Security\RateLimiter;
use Time\Duration;

/**
 * Groups that members can mention. An administrator gives a group a name
 * to be mentioned by; "@name" in a post then alerts the group's members,
 * when its author may alert the group: every member who may post, or only
 * staff and the group's own members. Group names and usernames never
 * collide: neither can take the other's name, nor one that looks alike.
 */
final readonly class GroupMentions
{
    /** Members one post alerts through groups at most, those active most recently first. */
    public const int MAX_RECIPIENTS = 200;

    /** Posts an hour in which a member who is not staff can alert groups. */
    public const int PER_HOUR = 10;

    private const string COLUMNS = 'id, title, mention_name, mention_key, mentionable_by, access';

    public function __construct(
        private Connection $db,
        private UsernamePolicy $usernames,
        private RateLimiter $limiter,
    ) {
    }

    /**
     * The groups with these names, as written after "@".
     *
     * @param list<string> $names
     * @return array<string, GroupMention> keyed by mb_strtolower(name)
     */
    public function resolve(array $names): array
    {
        $keys = [];
        foreach (array_unique($names) as $name) {
            $key = $this->usernames->key($name);
            if ($key !== '') {
                $keys[$key] = mb_strtolower($name);
            }
        }
        if ($keys === []) {
            return [];
        }
        $resolved = [];
        $rows = $this->db->select(
            'SELECT ' . self::COLUMNS . " FROM user_groups WHERE mention_name <> '' AND mention_key IN (?)",
            [array_map(strval(...), array_keys($keys))],
        );
        foreach ($rows as $row) {
            $key = (string) $row['mention_key'];
            if (isset($keys[$key])) {
                $resolved[$keys[$key]] = GroupMention::fromRow($row);
            }
        }
        return $resolved;
    }

    /**
     * The groups that can be mentioned, by title.
     *
     * @return list<GroupMention>
     */
    public function all(): array
    {
        return array_map(GroupMention::fromRow(...), $this->db->select(
            'SELECT ' . self::COLUMNS . " FROM user_groups WHERE mention_name <> '' ORDER BY title, id",
        ));
    }

    public function find(int $groupId): ?GroupMention
    {
        $row = $this->db->first('SELECT ' . self::COLUMNS . " FROM user_groups WHERE id = ? AND mention_name <> ''", [$groupId]);
        return $row !== null ? GroupMention::fromRow($row) : null;
    }

    /** Whether the member may alert the group with a mention. */
    public function mayMention(User $author, GroupMention $group): bool
    {
        return ($group->mentionableBy === GroupMention::BY_MEMBERS && !$group->isPrivate)
            || $author->isStaff
            || in_array($group->id, $author->groupIds, true);
    }

    /**
     * The groups that the members whose names start with $prefix may
     * mention, for the editor's suggestions.
     *
     * @return list<GroupMention>
     */
    public function suggest(User $author, string $prefix, int $limit = 3): array
    {
        $prefix = $this->usernames->key($prefix);
        if ($prefix === '') {
            return [];
        }
        $matching = array_filter(
            $this->all(),
            fn (GroupMention $group): bool => str_starts_with($this->usernames->key($group->name), $prefix) && $this->mayMention($author, $group),
        );
        return array_slice(array_values($matching), 0, $limit);
    }

    /**
     * The groups mentioned in a new post that its author may alert. A post
     * that alerts groups counts against the author's hourly allowance
     * (staff have none); past it, the groups are named but not alerted.
     *
     * @param list<int> $groupIds
     * @return list<int>
     */
    public function alertable(User $author, array $groupIds): array
    {
        if ($groupIds === []) {
            return [];
        }
        $allowed = [];
        foreach ($this->db->select('SELECT ' . self::COLUMNS . " FROM user_groups WHERE id IN (?) AND mention_name <> ''", [$groupIds]) as $row) {
            $group = GroupMention::fromRow($row);
            if ($this->mayMention($author, $group)) {
                $allowed[] = $group->id;
            }
        }
        if ($allowed === [] || $author->isStaff) {
            return $allowed;
        }
        $wait = $this->limiter->hit(RateLimiter::bucket('group-mention', (string) $author->id), self::PER_HOUR, Duration::fromHours(1));
        return $wait === null ? $allowed : [];
    }

    /**
     * The members of these groups to alert, each with the group that
     * reaches them: active accounts only, at most $limit, those active most
     * recently first.
     *
     * @param list<int> $groupIds
     * @return array<int, int> group id by member id
     */
    public function members(array $groupIds, int $limit = self::MAX_RECIPIENTS): array
    {
        if ($groupIds === []) {
            return [];
        }
        $rows = $this->db->select(
            "SELECT u.id, u.primary_group_id FROM users u
             WHERE u.state = 'valid' AND u.is_banned = 0
               AND (u.primary_group_id IN (?) OR EXISTS (SELECT 1 FROM user_group_members m WHERE m.user_id = u.id AND m.group_id IN (?)))
             ORDER BY u.last_activity_at DESC, u.id LIMIT " . max(1, $limit),
            [$groupIds, $groupIds],
        );
        $members = [];
        $secondary = [];
        foreach ($rows as $row) {
            $userId = (int) $row['id'];
            if (in_array((int) $row['primary_group_id'], $groupIds, true)) {
                $members[$userId] = (int) $row['primary_group_id'];
            } else {
                $members[$userId] = 0;
                $secondary[] = $userId;
            }
        }
        if ($secondary !== []) {
            $rows = $this->db->select(
                'SELECT user_id, MIN(group_id) AS group_id FROM user_group_members WHERE user_id IN (?) AND group_id IN (?) GROUP BY user_id',
                [$secondary, $groupIds],
            );
            foreach ($rows as $row) {
                $members[(int) $row['user_id']] = (int) $row['group_id'];
            }
        }
        return array_filter($members, static fn (int $groupId): bool => $groupId > 0);
    }

    /**
     * Whether a username would be taken for a group's name: the same, or
     * looking alike.
     */
    public function usernameClashes(string $username): bool
    {
        return $this->db->scalar(
            "SELECT 1 FROM user_groups WHERE mention_name <> '' AND mention_skeleton = ?",
            [$this->usernames->skeleton($username)],
        ) !== null;
    }

    /**
     * The columns that store a group's name for mentions; all empty for none.
     *
     * @return array{mention_name: string, mention_key: string, mention_skeleton: string}
     */
    public function columns(string $name): array
    {
        $name = $this->usernames->normalize($name);
        return $name === ''
            ? ['mention_name' => '', 'mention_key' => '', 'mention_skeleton' => '']
            : ['mention_name' => $name, 'mention_key' => $this->usernames->key($name), 'mention_skeleton' => $this->usernames->skeleton($name)];
    }

    /**
     * Why a group cannot be mentioned by this name, or null when it can:
     * letters, digits, ".", "_" and "-", starting and ending with a letter
     * or digit, and not the name of a member or another group, nor like it.
     *
     * @return string|null a phrase key
     */
    public function nameError(string $name, int $groupId): ?string
    {
        $name = $this->usernames->normalize($name);
        if ($name === '') {
            return null;
        }
        if (mb_strlen($name) < 2 || mb_strlen($name) > 50 || preg_match('/^[\p{L}\p{N}](?:[\p{L}\p{M}\p{N}_.\-]*[\p{L}\p{M}\p{N}])?$/u', $name) !== 1) {
            return 'admin.group_mention_name_invalid';
        }
        $skeleton = $this->usernames->skeleton($name);
        if ($this->db->scalar('SELECT 1 FROM users WHERE username_skeleton = ?', [$skeleton]) !== null) {
            return 'admin.group_mention_name_member';
        }
        if ($this->db->scalar("SELECT 1 FROM user_groups WHERE mention_name <> '' AND mention_skeleton = ? AND id <> ?", [$skeleton, $groupId]) !== null) {
            return 'admin.group_mention_name_group';
        }
        return null;
    }
}
