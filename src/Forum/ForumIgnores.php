<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;

/**
 * Forums a member ignores: their threads leave What's new and its lists, the
 * forums never show as unread, and new threads there no longer reach the
 * member through followed members or tags. Ignoring a forum covers its
 * sub-forums, and it replaces watching: a forum is watched or ignored, not
 * both. Threads the member watches, quotes and mentions still reach them.
 */
final class ForumIgnores
{
    /** @var array<int, list<int>> forums each member ignores themselves, by user id */
    private array $memo = [];

    /** @var array<int, array<int, true>> the same with their sub-forums */
    private array $allMemo = [];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly NodeRepository $nodes,
    ) {
    }

    /**
     * Ignores a forum and stops watching it and its sub-forums.
     */
    public function ignore(int $userId, int $nodeId): void
    {
        $subtree = [$nodeId, ...$this->nodes->tree()->descendantIds($nodeId)];
        $this->db->transaction(function (Connection $db) use ($userId, $nodeId, $subtree): void {
            $db->insertIgnore('node_ignores', ['user_id' => $userId, 'node_id' => $nodeId, 'created_at' => $this->clock->timestamp()], ['user_id', 'node_id']);
            $db->execute('DELETE FROM node_watches WHERE user_id = ? AND node_id IN (?)', [$userId, $subtree]);
        });
        unset($this->memo[$userId], $this->allMemo[$userId]);
    }

    public function unignore(int $userId, int $nodeId): void
    {
        $this->db->delete('node_ignores', ['user_id' => $userId, 'node_id' => $nodeId]);
        unset($this->memo[$userId], $this->allMemo[$userId]);
    }

    /**
     * The forums the member ignores themselves (not those ignored with a parent).
     *
     * @return list<int>
     */
    public function own(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        return $this->memo[$userId] ??= array_map(intval(...), $this->db->column('SELECT node_id FROM node_ignores WHERE user_id = ? ORDER BY node_id', [$userId]));
    }

    /**
     * Every forum the member ignores, sub-forums of ignored forums included.
     *
     * @return array<int, true> by node id
     */
    public function all(int $userId): array
    {
        if (isset($this->allMemo[$userId])) {
            return $this->allMemo[$userId];
        }
        $tree = $this->nodes->tree();
        $ignored = [];
        foreach ($this->own($userId) as $nodeId) {
            foreach ([$nodeId, ...$tree->descendantIds($nodeId)] as $id) {
                $ignored[$id] = true;
            }
        }
        return $this->allMemo[$userId] = $ignored;
    }

    /**
     * The ignored forum that covers a forum: itself, or the nearest parent the
     * member ignores; null when the forum is not ignored.
     */
    public function coveringNode(int $userId, int $nodeId): ?int
    {
        $own = array_flip($this->own($userId));
        if ($own === []) {
            return null;
        }
        $tree = $this->nodes->tree();
        for ($id = $nodeId; $id > 0; $id = $tree->get($id)->parentId ?? 0) {
            if (isset($own[$id])) {
                return $id;
            }
        }
        return null;
    }

    /**
     * Which of these members ignore the forum, directly or through a parent.
     *
     * @param list<int> $userIds
     * @return array<int, true> by user id
     */
    public function whoIgnore(int $nodeId, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $tree = $this->nodes->tree();
        $path = [];
        for ($id = $nodeId; $id > 0; $id = $tree->get($id)->parentId ?? 0) {
            $path[] = $id;
        }
        $ignoring = [];
        foreach (array_chunk(array_values(array_unique($userIds)), 500) as $chunk) {
            foreach ($this->db->column('SELECT DISTINCT user_id FROM node_ignores WHERE node_id IN (?) AND user_id IN (?)', [$path, $chunk]) as $userId) {
                $ignoring[(int) $userId] = true;
            }
        }
        return $ignoring;
    }
}
