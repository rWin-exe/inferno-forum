<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;

final class WatchService
{
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly NodeRepository $nodes,
    ) {
    }

    public function watch(int $userId, int $threadId, bool $email = false): void
    {
        $this->db->upsert('thread_watches', [
            'user_id' => $userId,
            'thread_id' => $threadId,
            'notify_email' => $email,
            'created_at' => $this->clock->timestamp(),
        ], ['user_id', 'thread_id'], ['notify_email']);
    }

    public function unwatch(int $userId, int $threadId): void
    {
        $this->db->delete('thread_watches', ['user_id' => $userId, 'thread_id' => $threadId]);
    }

    public function isWatching(int $userId, int $threadId): bool
    {
        return $userId > 0 && $this->db->scalar('SELECT 1 FROM thread_watches WHERE user_id = ? AND thread_id = ?', [$userId, $threadId]) !== null;
    }

    /**
     * @return array<int, bool> watcher user id => wants e-mail
     */
    public function watchers(int $threadId): array
    {
        return array_map(boolval(...), $this->db->intPairs('SELECT user_id, notify_email FROM thread_watches WHERE thread_id = ?', [$threadId]));
    }

    /**
     * @return list<int> thread ids, most recently active first
     */
    public function watchedThreadIds(int $userId, int $limit, int $offset): array
    {
        return array_map(intval(...), $this->db->column(
            'SELECT w.thread_id FROM thread_watches w INNER JOIN threads t ON t.id = w.thread_id
             WHERE w.user_id = ? ORDER BY t.last_post_at DESC LIMIT ? OFFSET ?',
            [$userId, $limit, $offset],
        ));
    }

    public function countWatched(int $userId): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM thread_watches WHERE user_id = ?', [$userId]);
    }

    /**
     * Watches a forum for new threads ("thread") or for every new message
     * ("message"), with the forums below it when $withChildren (as a whole
     * category is always watched).
     */
    public function watchNode(int $userId, int $nodeId, string $notifyOn, bool $email, bool $withChildren = false): void
    {
        $this->db->upsert('node_watches', [
            'user_id' => $userId,
            'node_id' => $nodeId,
            'notify_on' => $notifyOn === 'message' ? 'message' : 'thread',
            'notify_email' => $email,
            'include_children' => $withChildren,
            'created_at' => $this->clock->timestamp(),
        ], ['user_id', 'node_id'], ['notify_on', 'notify_email', 'include_children']);
    }

    public function unwatchNode(int $userId, int $nodeId): void
    {
        $this->db->delete('node_watches', ['user_id' => $userId, 'node_id' => $nodeId]);
    }

    /**
     * @return array{notify_on: string, email: bool, children: bool}|null
     */
    public function nodeWatch(int $userId, int $nodeId): ?array
    {
        $row = $userId > 0 ? $this->db->first('SELECT notify_on, notify_email, include_children FROM node_watches WHERE user_id = ? AND node_id = ?', [$userId, $nodeId]) : null;
        return $row === null ? null : ['notify_on' => (string) $row['notify_on'], 'email' => (bool) $row['notify_email'], 'children' => (bool) $row['include_children']];
    }

    /**
     * Who watches a forum: on the forum itself, or on a forum or category
     * above it that they watch with what lies below. A member's closest watch
     * decides, so a forum watched without e-mails inside a category watched
     * with them sends none. "email_due" is false while an e-mail about the
     * watch went out after the member was last back.
     *
     * @return array<int, array{notify_on: string, email: bool, node_id: int, email_due: bool}> by user id
     */
    public function nodeWatchers(int $nodeId): array
    {
        $ancestorIds = $this->ancestorIds($nodeId);
        $rows = $ancestorIds === []
            ? $this->db->select('SELECT user_id, node_id, notify_on, notify_email, emailed_at, visited_at FROM node_watches WHERE node_id = ?', [$nodeId])
            : $this->db->select(
                'SELECT user_id, node_id, notify_on, notify_email, emailed_at, visited_at FROM node_watches
                 WHERE node_id = ? OR (include_children = ? AND node_id IN (?))',
                [$nodeId, true, $ancestorIds],
            );
        // Nearest first: the forum itself, then its parent, and so on up.
        $distance = [$nodeId => 0];
        foreach (array_reverse($ancestorIds) as $i => $id) {
            $distance[$id] = $i + 1;
        }
        usort($rows, static fn (array $a, array $b): int => ($distance[(int) $a['node_id']] ?? PHP_INT_MAX) <=> ($distance[(int) $b['node_id']] ?? PHP_INT_MAX));

        $watchers = [];
        foreach ($rows as $row) {
            $watchers[(int) $row['user_id']] ??= [
                'notify_on' => (string) $row['notify_on'],
                'email' => (bool) $row['notify_email'],
                'node_id' => (int) $row['node_id'],
                'email_due' => (int) $row['emailed_at'] === 0 || (int) $row['visited_at'] > (int) $row['emailed_at'],
            ];
        }
        return $watchers;
    }

    /**
     * The member is back in a forum, or in a thread in it: e-mails about
     * their watch of it, or of a category or forum above it watched with
     * what lies below, may go out again. Most visits find no e-mail waiting
     * for one and cost a single read.
     */
    public function markNodeVisited(int $userId, int $nodeId): void
    {
        if ($userId <= 0) {
            return;
        }
        $waiting = $this->db->select(
            'SELECT node_id, include_children FROM node_watches WHERE user_id = ? AND emailed_at > 0 AND emailed_at >= visited_at',
            [$userId],
        );
        if ($waiting === []) {
            return;
        }
        $above = array_flip($this->ancestorIds($nodeId));
        $back = [];
        foreach ($waiting as $row) {
            $id = (int) $row['node_id'];
            if ($id === $nodeId || ((bool) $row['include_children'] && isset($above[$id]))) {
                $back[] = $id;
            }
        }
        if ($back !== []) {
            $this->db->execute('UPDATE node_watches SET visited_at = ? WHERE user_id = ? AND node_id IN (?)', [$this->clock->timestamp(), $userId, $back]);
        }
    }

    /** An e-mail about the watch went out: the next one waits until the member has been back. */
    public function markNodeEmailed(int $userId, int $nodeId): void
    {
        $this->db->update('node_watches', ['emailed_at' => $this->clock->timestamp()], ['user_id' => $userId, 'node_id' => $nodeId]);
    }

    /**
     * The forums and categories above a node, from the top down.
     *
     * @return list<int>
     */
    private function ancestorIds(int $nodeId): array
    {
        return array_map(static fn (Node $node): int => $node->id, $this->nodes->tree()->ancestors($nodeId));
    }

    /**
     * The forums whose new threads a member wants by e-mail: watched with
     * e-mails on their own, or through a category or forum above them that
     * is watched with what lies below; the closest watch decides.
     *
     * @return list<int>
     */
    public function emailedForumIds(int $userId): array
    {
        $watches = [];
        foreach ($this->db->select('SELECT node_id, notify_email, include_children FROM node_watches WHERE user_id = ?', [$userId]) as $row) {
            $watches[(int) $row['node_id']] = ['email' => (bool) $row['notify_email'], 'children' => (bool) $row['include_children']];
        }
        $tree = $this->nodes->tree();
        $covered = [];
        foreach ($watches as $nodeId => $watch) {
            $covered[$nodeId] = true;
            if ($watch['children']) {
                foreach ($tree->descendantIds($nodeId) as $id) {
                    $covered[$id] = true;
                }
            }
        }
        $forums = [];
        foreach (array_keys($covered) as $id) {
            if ($tree->get($id)?->type !== NodeType::Forum) {
                continue;
            }
            $closest = $watches[$id] ?? null;
            foreach ($closest === null ? array_reverse($tree->ancestors($id)) : [] as $ancestor) {
                if ($watches[$ancestor->id]['children'] ?? false) {
                    $closest = $watches[$ancestor->id];
                    break;
                }
            }
            if ($closest !== null && $closest['email']) {
                $forums[] = $id;
            }
        }
        sort($forums);
        return $forums;
    }

    /**
     * @return array<int, array{notify_on: string, email: bool, children: bool}> by node id
     */
    public function watchedNodes(int $userId): array
    {
        $nodes = [];
        foreach ($this->db->select('SELECT node_id, notify_on, notify_email, include_children FROM node_watches WHERE user_id = ?', [$userId]) as $row) {
            $nodes[(int) $row['node_id']] = ['notify_on' => (string) $row['notify_on'], 'email' => (bool) $row['notify_email'], 'children' => (bool) $row['include_children']];
        }
        return $nodes;
    }
}
