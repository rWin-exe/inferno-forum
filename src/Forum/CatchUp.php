<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\User\IgnoreService;
use Inferno\User\User;

/**
 * Catching up: the unread replies of the threads a member watches, on one
 * page, grouped by thread and readable in place.
 *
 * "Unread" means what it means in thread lists: newer than the member's
 * marker for the thread, for its forum and for everything, and within the
 * read-marking window. Only visible replies by others count, and not those
 * of members the reader ignores. Reading here marks nothing by itself: the
 * member marks a thread read, or the whole page, once they have read it.
 */
final readonly class CatchUp
{
    public const int THREADS_PER_PAGE = 10;
    /** Unread replies shown per thread; the rest is a link into the thread. */
    public const int POSTS_PER_THREAD = 10;
    public const int MAX_PAGES = 50;
    /** Counting stops here: "1,000 or more" says enough. */
    public const int MAX_COUNT = 1000;

    public function __construct(
        private Connection $db,
        private ReadTracker $reads,
        private PostRepository $posts,
        private PostPresenter $presenter,
        private IgnoreService $ignores,
        private Clock $clock,
    ) {
    }

    /**
     * @param list<int> $nodeIds forums the member may read
     * @return array{threads: list<CatchUpThread>, hasMore: bool}
     */
    public function page(Visitor $visitor, array $nodeIds, int $page): array
    {
        $user = $visitor->requireMember();
        $page = max(1, min($page, self::MAX_PAGES));
        if ($nodeIds === []) {
            return ['threads' => [], 'hasMore' => false];
        }
        $cutoff = $this->reads->cutoff($user);
        $ignored = $this->ignores->ignoredIds($user->id);
        // Each marker is compared on its own: the same as "newer than the latest of them", on every engine.
        $rows = $this->db->select(
            "SELECT t.*, tr.read_at AS catch_up_thread_read, nr.read_at AS catch_up_node_read
             FROM thread_watches w
             INNER JOIN threads t ON t.id = w.thread_id
             LEFT JOIN thread_reads tr ON tr.user_id = w.user_id AND tr.thread_id = t.id
             LEFT JOIN node_reads nr ON nr.user_id = w.user_id AND nr.node_id = t.node_id
             WHERE w.user_id = ? AND t.state = 'visible' AND t.node_id IN (?) AND t.last_post_at > ?
               AND (tr.read_at IS NULL OR t.last_post_at > tr.read_at)
               AND (nr.read_at IS NULL OR t.last_post_at > nr.read_at)
               AND EXISTS (
                 SELECT 1 FROM posts p
                 WHERE p.thread_id = t.id AND p.state = 'visible' AND p.user_id <> w.user_id AND p.created_at > ?
                   AND (tr.read_at IS NULL OR p.created_at > tr.read_at)
                   AND (nr.read_at IS NULL OR p.created_at > nr.read_at)" . ($ignored === [] ? '' : ' AND p.user_id NOT IN (?)') . '
               )
             ORDER BY t.last_post_at DESC, t.id DESC
             LIMIT ' . (self::THREADS_PER_PAGE + 1) . ' OFFSET ' . (($page - 1) * self::THREADS_PER_PAGE),
            [$user->id, $nodeIds, $cutoff, $cutoff, ...($ignored === [] ? [] : [$ignored])],
        );
        $hasMore = count($rows) > self::THREADS_PER_PAGE;

        $found = [];
        foreach (array_slice($rows, 0, self::THREADS_PER_PAGE) as $row) {
            $readTime = max($cutoff, (int) ($row['catch_up_thread_read'] ?? 0), (int) ($row['catch_up_node_read'] ?? 0));
            $found[] = [Thread::fromRow($row), ...$this->unread((int) $row['id'], $readTime, $user->id, $ignored)];
        }
        $posts = [];
        foreach ($this->presenter->forReading($visitor, $this->posts->findManyWithAuthor(array_merge(...array_map(static fn (array $f): array => $f[1], $found)))) as $post) {
            $posts[$post->id] = $post;
        }

        $threads = [];
        foreach ($found as [$thread, $shownIds, $nextId, $count, $lastShownAt, $nextAt]) {
            $shown = array_values(array_filter(array_map(static fn (int $id): ?Post => $posts[$id] ?? null, $shownIds)));
            if ($shown === []) {
                continue;
            }
            $threads[] = new CatchUpThread(
                thread: $thread,
                posts: $shown,
                unreadCount: $count,
                // Marking read covers exactly what was shown: when the next unread reply has the same
                // second as the last one shown, the mark stays just before it and the last one stays unread.
                readUpTo: $nextAt === $lastShownAt ? $lastShownAt - 1 : $lastShownAt,
                nextPostId: $nextId,
            );
        }
        return ['threads' => $threads, 'hasMore' => $hasMore];
    }

    /**
     * Marks threads read up to the given times, the last reply the member
     * saw here. Threads they cannot read are skipped, and a mark in the
     * future counts as now, so a crafted form cannot reach replies that do
     * not exist yet.
     *
     * @param array<int, int> $marks thread id => time
     * @param list<int> $nodeIds forums the member may read
     */
    public function markRead(User $user, array $marks, array $nodeIds): int
    {
        $marks = array_slice($marks, 0, self::THREADS_PER_PAGE * 5, true);
        if ($marks === [] || $nodeIds === []) {
            return 0;
        }
        $now = $this->clock->timestamp();
        $marked = 0;
        foreach ($this->db->select("SELECT * FROM threads WHERE id IN (?) AND state = 'visible' AND node_id IN (?)", [array_keys($marks), $nodeIds]) as $row) {
            $thread = Thread::fromRow($row);
            $this->reads->markThreadRead($user, $thread, min($marks[$thread->id], $now), $this->reads->threadReadTime($user, $thread));
            $marked++;
        }
        return $marked;
    }

    /**
     * The first unread replies of a thread, the one after them, and how many there are.
     *
     * @param list<int> $ignored
     * @return array{0: list<int>, 1: ?int, 2: int, 3: int, 4: ?int} shown ids, next id, count, time of the last shown, time of the next
     */
    private function unread(int $threadId, int $readTime, int $userId, array $ignored): array
    {
        $where = "thread_id = ? AND state = 'visible' AND created_at > ? AND user_id <> ?" . ($ignored === [] ? '' : ' AND user_id NOT IN (?)');
        $params = [$threadId, $readTime, $userId, ...($ignored === [] ? [] : [$ignored])];
        $rows = $this->db->select("SELECT id, created_at FROM posts WHERE {$where} ORDER BY created_at, id LIMIT " . (self::POSTS_PER_THREAD + 1), $params);
        $shown = array_slice($rows, 0, self::POSTS_PER_THREAD);
        $next = $rows[self::POSTS_PER_THREAD] ?? null;
        $count = $next === null
            ? count($shown)
            : (int) $this->db->scalar("SELECT COUNT(*) FROM (SELECT 1 FROM posts WHERE {$where} LIMIT " . self::MAX_COUNT . ') capped', $params);
        return [
            array_map(static fn (array $r): int => (int) $r['id'], $shown),
            $next === null ? null : (int) $next['id'],
            $count,
            $shown === [] ? 0 : (int) $shown[array_key_last($shown)]['created_at'],
            $next === null ? null : (int) $next['created_at'],
        ];
    }
}
