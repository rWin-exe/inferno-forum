<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Database\Connection;
use Inferno\Database\Query;
use Inferno\Forum\Fields\FieldCondition;
use Inferno\Forum\Fields\ThreadFieldFilter;
use Inferno\User\UserRepository;
use Inferno\User\UserSummary;
use SortDirection;

final class ThreadRepository
{
    public function __construct(
        private readonly Connection $db,
        private readonly UserRepository $users,
    ) {
    }

    public function find(int $id): ?Thread
    {
        $row = $this->db->first('SELECT * FROM threads WHERE id = ?', [$id]);
        return $row === null ? null : Thread::fromRow($row);
    }

    /**
     * @param list<int> $ids
     * @return list<Thread> in the order of $ids, missing ones left out
     */
    public function findMany(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $byId = [];
        foreach ($this->db->select('SELECT * FROM threads WHERE id IN (?)', [$ids]) as $row) {
            $byId[(int) $row['id']] = Thread::fromRow($row);
        }
        return array_values(array_filter(array_map(static fn (int $id): ?Thread => $byId[$id] ?? null, $ids)));
    }

    /** The thread that a merged (and therefore removed) thread's posts went to. */
    public function redirectTarget(int $id): ?int
    {
        $target = $this->db->scalar('SELECT target_thread_id FROM thread_redirects WHERE thread_id = ?', [$id]);
        return $target === null ? null : (int) $target;
    }

    /**
     * One page of a forum's threads (stickies are listed separately on page 1),
     * optionally only those with one prefix, or only unsolved questions, or
     * only suggestions of some statuses, or only those that say something to
     * the forum's fields, or only those one member started (where they may
     * not read others').
     *
     * @param list<ContentState> $states
     * @return array{stickies: list<Thread>, threads: list<Thread>, total: int, pinned: int} total without the pinned ones, for the pages
     */
    public function forNode(
        Node $node,
        array $states,
        ThreadSort $sort,
        SortDirection $direction,
        int $page,
        int $perPage,
        int $viewerId,
        int $readCutoff,
        int $prefixId = 0,
        bool $unsolvedOnly = false,
        int $authorId = 0,
        ?SuggestionFilter $suggestions = null,
        ?ThreadFieldFilter $fields = null,
    ): array {
        $nodeId = $node->id;
        $stateValues = array_map(static fn (ContentState $s): string => $s->value, $states);

        // Visitors who only see visible threads (nearly everyone) are paginated from the
        // maintained counter; counting thousands of rows per page view does not scale.
        // Staff who also see moderated/deleted threads get an exact count, and so do the
        // filters, which the (node, prefix, …) and (node, type, solution, …) indexes keep cheap.
        $suggestions = $suggestions === SuggestionFilter::All ? null : $suggestions;
        $conditions = array_map(static fn (FieldCondition $condition): array => $condition->sql(), $fields->conditions ?? []);
        if ($prefixId === 0 && !$unsolvedOnly && $authorId === 0 && $suggestions === null && $conditions === [] && $stateValues === [ContentState::Visible->value]) {
            $pinned = (int) $this->db->scalar("SELECT COUNT(*) FROM threads WHERE node_id = ? AND is_sticky = 1 AND state = 'visible'", [$nodeId]);
            $total = max(0, $node->threadCount - $pinned);
        } else {
            [$total, $pinned] = $this->filteredCount($nodeId, $stateValues, $prefixId, $unsolvedOnly, $authorId, $suggestions, $viewerId, $conditions);
        }

        $query = function (bool $sticky) use ($nodeId, $stateValues, $prefixId, $unsolvedOnly, $authorId, $suggestions, $viewerId, $conditions, $sort, $direction): Query {
            $query = $this->db->table('threads', 't')
                ->select('t.*')
                ->where('t.node_id', $nodeId)
                ->where('t.is_sticky', $sticky ? 1 : 0)
                ->whereIn('t.state', $stateValues)
                ->when($prefixId > 0, static fn ($q) => $q->where('t.prefix_id', $prefixId))
                ->when($unsolvedOnly, static fn ($q) => $q->where('t.thread_type', 'question')->where('t.solution_post_id', 0))
                ->when($authorId > 0, static fn ($q) => $q->where('t.user_id', $authorId))
                ->when($suggestions?->statuses(), static fn ($q) => $q->whereIn('t.suggestion_status', $suggestions?->statuses() ?? []))
                ->when($suggestions === SuggestionFilter::Mine, static fn ($q) => $q->whereRaw('t.id IN (SELECT thread_id FROM thread_votes WHERE user_id = ?)', [$viewerId]))
                ->orderBy($sort->column(), $direction)
                ->orderBy('t.id', $direction);
            foreach ($conditions as [$sql, $params]) {
                $query->whereRaw("t.id IN ({$sql})", $params);
            }
            return $query;
        };

        $stickyRows = $page === 1 ? $query(true)->get() : [];
        $rows = $query(false)->page($page, $perPage, $total, 't.id');

        return [
            'stickies' => $this->hydrate($stickyRows, $viewerId, $readCutoff),
            'threads' => $this->hydrate($rows, $viewerId, $readCutoff),
            'total' => $total,
            'pinned' => $pinned,
        ];
    }

    /**
     * Most recently active threads across the given nodes ("What's new"),
     * sunk ones by when they were started.
     *
     * @param list<int> $nodeIds
     * @return list<Thread>
     */
    public function latest(array $nodeIds, int $limit, int $viewerId, int $readCutoff, int $offset = 0): array
    {
        if ($nodeIds === []) {
            return [];
        }
        $rows = $this->db->select(
            "SELECT * FROM threads WHERE node_id IN (?) AND state = 'visible' ORDER BY bumped_at DESC, id DESC LIMIT ? OFFSET ?",
            [$nodeIds, $limit, $offset],
        );
        return $this->hydrate($rows, $viewerId, $readCutoff);
    }

    /**
     * Threads with posts the member has not read, newest activity first:
     * newer than the read window or "mark all read", than the forum's
     * marker and than the thread's own. New replies to a sunk thread do not
     * bring it here; only a thread that is new to the member does.
     *
     * @param list<int> $nodeIds
     * @return list<Thread>
     */
    public function unreadFor(int $userId, array $nodeIds, int $readCutoff, int $limit, int $offset = 0): array
    {
        if ($nodeIds === [] || $userId === 0) {
            return [];
        }
        $rows = $this->db->select(
            "SELECT t.* FROM threads t
             LEFT JOIN thread_reads r ON r.thread_id = t.id AND r.user_id = ?
             LEFT JOIN node_reads n ON n.node_id = t.node_id AND n.user_id = ?
             WHERE t.node_id IN (?) AND t.state = 'visible' AND t.bumped_at > ?
               AND (r.read_at IS NULL OR r.read_at < t.bumped_at)
               AND (n.read_at IS NULL OR n.read_at < t.bumped_at)
             ORDER BY t.bumped_at DESC, t.id DESC LIMIT ? OFFSET ?",
            [$userId, $userId, $nodeIds, $readCutoff, $limit, $offset],
        );
        return $this->hydrate($rows, $userId, $readCutoff);
    }

    /**
     * Open threads nobody has replied to yet, newest first ("What's new").
     * Locked threads are left out: nobody could answer them.
     *
     * @param list<int> $nodeIds
     * @return list<Thread>
     */
    public function unanswered(array $nodeIds, int $limit, int $viewerId, int $readCutoff, int $offset = 0): array
    {
        if ($nodeIds === []) {
            return [];
        }
        $rows = $this->db->select(
            "SELECT * FROM threads WHERE reply_count = 0 AND node_id IN (?) AND state = 'visible' AND is_locked = 0
             ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?",
            [$nodeIds, $limit, $offset],
        );
        return $this->hydrate($rows, $viewerId, $readCutoff);
    }

    /**
     * The threads among $ids that a ranking may name: visible, not sunk and
     * in one of $nodeIds; in the order of $ids.
     *
     * @param list<int> $ids
     * @param list<int> $nodeIds
     * @return list<int>
     */
    public function rankedAmong(array $ids, array $nodeIds): array
    {
        if ($ids === [] || $nodeIds === []) {
            return [];
        }
        $found = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->db->column("SELECT id FROM threads WHERE id IN (?) AND node_id IN (?) AND state = 'visible' AND is_sunk = 0", [$chunk, $nodeIds]) as $id) {
                $found[(int) $id] = true;
            }
        }
        return array_values(array_filter($ids, static fn (int $id): bool => isset($found[$id])));
    }

    /**
     * These threads for a list, in the order of $ids.
     *
     * @param list<int> $ids
     * @return list<Thread>
     */
    public function listed(array $ids, int $viewerId, int $readCutoff): array
    {
        if ($ids === []) {
            return [];
        }
        $order = array_flip($ids);
        $rows = $this->db->select('SELECT * FROM threads WHERE id IN (?)', [$ids]);
        usort($rows, static fn (array $a, array $b): int => $order[(int) $a['id']] <=> $order[(int) $b['id']]);
        return $this->hydrate($rows, $viewerId, $readCutoff);
    }

    /**
     * @param list<int> $nodeIds
     * @return list<Thread>
     */
    public function byUser(int $userId, array $nodeIds, int $limit, int $viewerId, int $readCutoff): array
    {
        if ($nodeIds === []) {
            return [];
        }
        $rows = $this->db->select(
            "SELECT * FROM threads WHERE user_id = ? AND node_id IN (?) AND state = 'visible' ORDER BY created_at DESC LIMIT ?",
            [$userId, $nodeIds, $limit],
        );
        return $this->hydrate($rows, $viewerId, $readCutoff);
    }

    /**
     * The threads a member started in a forum that wait for approval, for the
     * member themselves: until someone decides, no list has them.
     *
     * @return list<Thread> the newest first
     */
    public function waitingBy(int $userId, int $nodeId, int $readCutoff): array
    {
        return $this->hydrate($this->db->select(
            "SELECT * FROM threads WHERE user_id = ? AND node_id = ? AND state = 'moderated' ORDER BY created_at DESC, id DESC LIMIT 10",
            [$userId, $nodeId],
        ), $userId, $readCutoff);
    }

    public function incrementViews(int $threadId, int $by = 1): void
    {
        $this->db->execute('UPDATE threads SET view_count = view_count + ? WHERE id = ?', [$by, $threadId]);
    }

    /**
     * Attaches starter/last-poster summaries and unread state in two queries.
     *
     * @param list<array<string, scalar|null>> $rows
     * @return list<Thread>
     */
    public function hydrate(array $rows, int $viewerId, int $readCutoff): array
    {
        if ($rows === []) {
            return [];
        }
        $threads = array_map(Thread::fromRow(...), $rows);
        $summaries = $this->users->summaries([
            ...array_map(static fn (Thread $t): int => $t->userId, $threads),
            ...array_map(static fn (Thread $t): int => $t->lastPostUserId, $threads),
        ]);

        $reads = [];
        $watched = [];
        $voted = [];
        if ($viewerId > 0) {
            $ids = array_map(static fn (Thread $t): int => $t->id, $threads);
            $reads = $this->db->pairs('SELECT thread_id, read_at FROM thread_reads WHERE user_id = ? AND thread_id IN (?)', [$viewerId, $ids]);
            $watched = array_flip($this->db->ints('SELECT thread_id FROM thread_watches WHERE user_id = ? AND thread_id IN (?)', [$viewerId, $ids]));
            $suggestions = array_values(array_map(static fn (Thread $t): int => $t->id, array_filter($threads, static fn (Thread $t): bool => $t->isSuggestion())));
            $voted = $suggestions !== [] ? array_flip($this->db->ints('SELECT thread_id FROM thread_votes WHERE user_id = ? AND thread_id IN (?)', [$viewerId, $suggestions])) : [];
        }

        return array_map(
            static fn (Thread $t): Thread => $t->withContext(
                starter: $summaries[$t->userId] ?? UserSummary::guest($t->username),
                lastPoster: $summaries[$t->lastPostUserId] ?? UserSummary::guest($t->lastPostUsername),
                isUnread: $viewerId > 0 && $t->lastPostAt > max($readCutoff, (int) ($reads[$t->id] ?? 0)),
                isWatched: isset($watched[$t->id]),
                hasVoted: isset($voted[$t->id]),
            ),
            $threads,
        );
    }

    /**
     * How many threads match, without and with a pin.
     *
     * @param list<string> $states
     * @param list<array{string, list<int|float>}> $conditions queries for the ids of the threads to count
     * @return array{0: int, 1: int}
     */
    private function filteredCount(int $nodeId, array $states, int $prefixId, bool $unsolvedOnly, int $authorId, ?SuggestionFilter $suggestions, int $viewerId, array $conditions): array
    {
        $sql = 'SELECT is_sticky, COUNT(*) AS n FROM threads WHERE node_id = ? AND state IN (?)';
        $params = [$nodeId, $states];
        if ($authorId > 0) {
            $sql .= ' AND user_id = ?';
            $params[] = $authorId;
        }
        if ($prefixId > 0) {
            $sql .= ' AND prefix_id = ?';
            $params[] = $prefixId;
        }
        if ($unsolvedOnly) {
            $sql .= " AND thread_type = 'question' AND solution_post_id = 0";
        }
        if ($suggestions?->statuses() !== null) {
            $sql .= ' AND suggestion_status IN (?)';
            $params[] = $suggestions->statuses();
        }
        if ($suggestions === SuggestionFilter::Mine) {
            $sql .= ' AND id IN (SELECT thread_id FROM thread_votes WHERE user_id = ?)';
            $params[] = $viewerId;
        }
        foreach ($conditions as [$threads, $values]) {
            $sql .= " AND id IN ({$threads})";
            $params = [...$params, ...$values];
        }
        $counts = [0, 0];
        foreach ($this->db->select($sql . ' GROUP BY is_sticky', $params) as $row) {
            $counts[(bool) $row['is_sticky'] ? 1 : 0] = (int) $row['n'];
        }
        return $counts;
    }
}
