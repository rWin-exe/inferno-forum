<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Database\Connection;
use Inferno\Formatter\GroupMentionResolver;
use Inferno\Formatter\MentionResolver as MentionResolverContract;
use Inferno\User\GroupMentions;
use Inferno\User\UsernameHistory;
use Inferno\User\UsernamePolicy;
use Inferno\User\UserSummary;
use Override;

/**
 * Resolves @mentions to members (by normalised username key). A name its
 * holder gave up recently still reaches them, unless someone has it now.
 * Where groups can be mentioned, the remaining names may be a group's.
 */
final readonly class MentionResolver implements MentionResolverContract, GroupMentionResolver
{
    private const int MAX_MENTIONS = 25;

    public function __construct(
        private Connection $db,
        private UsernamePolicy $usernames,
        private UsernameHistory $history,
        private GroupMentions $groups,
    ) {
    }

    #[Override]
    public function resolveGroups(array $names): array
    {
        return $this->groups->resolve(array_slice($names, 0, self::MAX_MENTIONS));
    }

    #[Override]
    public function resolve(array $names): array
    {
        $keys = [];
        foreach (array_slice(array_unique($names), 0, self::MAX_MENTIONS) as $name) {
            $keys[$this->usernames->key($name)] = mb_strtolower($name);
        }
        if ($keys === []) {
            return [];
        }

        $resolved = [];
        $unresolved = $keys;
        foreach ($this->members('u.username_key IN (?)', array_map(strval(...), array_keys($keys))) as $row) {
            $key = (string) $row['username_key'];
            if (isset($keys[$key])) {
                $resolved[$keys[$key]] = UserSummary::fromRow($row);
                unset($unresolved[$key]);
            }
        }

        $holders = $this->history->recentHolders(array_map(strval(...), array_keys($unresolved)));
        if ($holders !== []) {
            $members = [];
            foreach ($this->members('u.id IN (?)', array_values(array_unique($holders))) as $row) {
                $members[(int) $row['id']] = UserSummary::fromRow($row);
            }
            foreach ($holders as $key => $userId) {
                if (isset($members[$userId], $unresolved[$key])) {
                    $resolved[$unresolved[$key]] = $members[$userId];
                }
            }
        }
        return $resolved;
    }

    /**
     * @param list<int|string> $values
     * @return list<array<string, scalar|null>>
     */
    private function members(string $condition, array $values): array
    {
        return $this->db->select(
            "SELECT u.id, u.username, u.username_key, u.avatar_version, g.style FROM users u
             LEFT JOIN user_groups g ON g.id = u.primary_group_id WHERE {$condition}",
            [$values],
        );
    }
}
