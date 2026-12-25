<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;

final class PostRepository
{
    private const string AUTHOR_COLUMNS = 'p.*, ' . PostAuthor::COLUMNS;

    private const string AUTHOR_JOINS = ' FROM posts p
        LEFT JOIN users u ON u.id = p.user_id
        LEFT JOIN user_groups g ON g.id = u.primary_group_id';

    private const string WITH_AUTHOR = 'SELECT ' . self::AUTHOR_COLUMNS . self::AUTHOR_JOINS;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly Settings $settings,
    ) {
    }

    public function find(int $id): ?Post
    {
        $row = $this->db->first('SELECT * FROM posts WHERE id = ?', [$id]);
        return $row === null ? null : Post::fromRow($row);
    }

    /**
     * Posts by id, without their authors; ids that no longer exist are left out.
     *
     * @param list<int> $ids
     * @return array<int, Post> by id
     */
    public function findMany(array $ids): array
    {
        $posts = [];
        if ($ids !== []) {
            foreach ($this->db->select('SELECT * FROM posts WHERE id IN (?)', [$ids]) as $row) {
                $posts[(int) $row['id']] = Post::fromRow($row);
            }
        }
        return $posts;
    }

    public function findWithAuthor(int $id): ?Post
    {
        $row = $this->db->first(self::WITH_AUTHOR . ' WHERE p.id = ?', [$id]);
        return $row === null ? null : Post::fromRow($row, PostAuthor::fromRow($row, $this->onlineSince()));
    }

    /**
     * Posts by id with their authors, in no particular order; ids that no
     * longer exist are left out.
     *
     * @param list<int> $ids
     * @return list<Post>
     */
    public function findManyWithAuthor(array $ids): array
    {
        return $ids === [] ? [] : $this->withAuthors($this->db->select('SELECT p.* FROM posts p WHERE p.id IN (?)', [$ids]));
    }

    /**
     * Posts on one page of a thread. Visible posts own unique positions;
     * moderated/deleted posts share the position of the following visible
     * post, so they appear in context for those allowed to see them. Behind
     * the last visible post they belong to the last page, however full it is.
     *
     * @param list<ContentState> $states
     * @param int $readerId whose own posts awaiting approval are included
     * @return list<Post>
     */
    public function forThreadPage(Thread $thread, int $page, int $perPage, array $states, int $readerId): array
    {
        $pages = $thread->pageCount($perPage);
        if ($page > $pages) {
            return [];
        }
        $from = ($page - 1) * $perPage;
        [$shown, $values] = self::shownTo($states, $readerId);
        [$range, $positions] = $page < $pages ? ['p.position >= ? AND p.position < ?', [$from, $from + $perPage]] : ['p.position >= ?', [$from]];
        return $this->withAuthors($this->db->select(
            "SELECT p.* FROM posts p WHERE p.thread_id = ? AND {$range} AND {$shown} ORDER BY p.position, p.created_at, p.id",
            [$thread->id, ...$positions, ...$values],
        ));
    }

    /**
     * A question thread's posts with the most helpful replies first; the
     * question stays on top.
     *
     * @param list<ContentState> $states
     * @param int $readerId whose own posts awaiting approval are included
     * @return array{0: list<Post>, 1: int} the page's posts, and the number of pages
     */
    public function forThreadPageByVotes(Thread $thread, int $page, int $perPage, array $states, int $readerId): array
    {
        [$shown, $values] = self::shownTo($states, $readerId);
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM posts p WHERE p.thread_id = ? AND {$shown}", [$thread->id, ...$values]);
        $posts = $this->withAuthors($this->db->select(
            "SELECT p.* FROM posts p WHERE p.thread_id = ? AND {$shown}
              ORDER BY CASE WHEN p.position = 0 THEN 0 ELSE 1 END, p.vote_count DESC, p.position, p.id LIMIT ? OFFSET ?",
            [$thread->id, ...$values, $perPage, ($page - 1) * $perPage],
        ));
        return [$posts, max(1, intdiv($total + $perPage - 1, $perPage))];
    }

    /**
     * Visible posts created after $postId (live thread updates).
     *
     * @param int $readerId whose own posts awaiting approval are included
     * @return list<Post>
     */
    public function newerThan(int $threadId, int $postId, int $limit = 20, int $readerId = 0): array
    {
        [$shown, $values] = self::shownTo([ContentState::Visible], $readerId);
        return $this->withAuthors($this->db->select(
            "SELECT p.* FROM posts p WHERE p.thread_id = ? AND p.id > ? AND {$shown} ORDER BY p.position, p.id LIMIT ?",
            [$threadId, $postId, ...$values, $limit],
        ));
    }

    /**
     * The latest replies everybody may read, the oldest of them first.
     *
     * @return list<Post>
     */
    public function latestReplies(int $threadId, int $limit): array
    {
        return array_reverse($this->withAuthors($this->db->select(
            "SELECT p.* FROM posts p WHERE p.thread_id = ? AND p.position > 0 AND p.state = 'visible' ORDER BY p.position DESC, p.id DESC LIMIT ?",
            [$threadId, $limit],
        )));
    }

    /**
     * The condition for the posts a reader is shown: those in the given
     * states, and their own that wait for approval.
     *
     * @param list<ContentState> $states
     * @return array{string, list<list<string>|int>} the condition and its values
     */
    private static function shownTo(array $states, int $readerId): array
    {
        $values = array_map(static fn (ContentState $s): string => $s->value, $states);
        return $readerId === 0 || in_array(ContentState::Moderated, $states, true)
            ? ['p.state IN (?)', [$values]]
            : ["(p.state IN (?) OR (p.state = 'moderated' AND p.user_id = ?))", [$values, $readerId]];
    }

    /** Oldest visible post created after $readAt, for "jump to first unread". */
    public function firstUnread(int $threadId, int $readAt): ?Post
    {
        $row = $this->db->first(
            "SELECT * FROM posts WHERE thread_id = ? AND created_at > ? AND state = 'visible' ORDER BY position, id LIMIT 1",
            [$threadId, $readAt],
        );
        return $row === null ? null : Post::fromRow($row);
    }

    /** The page of its thread a post is on; what waits behind the last visible post is on the last page. */
    public function pageOf(Post $post, Thread $thread, int $perPage): int
    {
        return min($thread->pageCount($perPage), intdiv(max(0, $post->position), max(1, $perPage)) + 1);
    }

    /**
     * Recent posts across the given nodes, with thread titles. The board's
     * latest leave out sunk threads; one member's posts do not.
     *
     * @param list<int> $nodeIds
     * @return list<array{post: Post, thread_title: string, node_id: int}>
     */
    public function latestInNodes(array $nodeIds, int $limit, int $offset = 0, int $userId = 0): array
    {
        if ($nodeIds === []) {
            return [];
        }
        $select = 'SELECT p.*, t.title AS thread_title, t.node_id AS thread_node_id FROM posts p INNER JOIN threads t ON t.id = p.thread_id';
        if ($userId > 0) {
            // Served by the (user_id, created_at) index.
            $rows = $this->db->select(
                $select . " WHERE p.user_id = ? AND t.node_id IN (?) AND t.state = 'visible' AND p.state = 'visible'
                 ORDER BY p.created_at DESC, p.id DESC LIMIT ? OFFSET ?",
                [$userId, $nodeIds, $limit, $offset],
            );
        } else {
            // The newest K posts can only be in the K most recently active threads (a
            // thread's last_post_at is at least as new as each of its visible posts), and
            // none of them is older than the K-th thread's last post (each of those K
            // threads has a post at least that new). Both bounds come from indexes, so
            // the cost does not grow with the number of posts.
            $threads = $this->db->select(
                "SELECT id, last_post_at FROM threads WHERE node_id IN (?) AND state = 'visible' AND is_sunk = 0 ORDER BY last_post_at DESC, id DESC LIMIT ?",
                [$nodeIds, $limit + $offset],
            );
            $rows = $threads === [] ? [] : $this->db->select(
                $select . " WHERE p.thread_id IN (?) AND p.created_at >= ? AND p.state = 'visible'
                 ORDER BY p.created_at DESC, p.id DESC LIMIT ? OFFSET ?",
                [array_map(static fn (array $t): int => (int) $t['id'], $threads), (int) array_last($threads)['last_post_at'], $limit, $offset],
            );
        }
        $posts = $this->withAuthors($rows);
        return array_map(static fn (array $row, Post $post): array => [
            'post' => $post,
            'thread_title' => (string) $row['thread_title'],
            'node_id' => (int) $row['thread_node_id'],
        ], $rows, $posts);
    }

    /**
     * Visible posts by the given members in visible threads of the given
     * nodes since $since, newest first, optionally only those before
     * ($beforeTime, $beforeId), or with $sameTimeToo all of $beforeTime.
     * Served by the (user_id, created_at) index.
     *
     * @param list<int> $userIds
     * @param list<int> $nodeIds
     * @return list<array{post: Post, thread_title: string, node_id: int, is_thread: bool}>
     */
    public function byMembersInNodes(array $userIds, array $nodeIds, int $since, int $limit, int $beforeTime = 0, int $beforeId = 0, bool $sameTimeToo = false): array
    {
        if ($userIds === [] || $nodeIds === []) {
            return [];
        }
        [$cursorSql, $cursorParams] = match (true) {
            $beforeTime === 0 => ['', []],
            $sameTimeToo => [' AND p.created_at <= ?', [$beforeTime]],
            default => [' AND (p.created_at < ? OR (p.created_at = ? AND p.id < ?))', [$beforeTime, $beforeTime, $beforeId]],
        };
        $rows = $this->db->select(
            "SELECT p.*, t.title AS thread_title, t.node_id AS thread_node_id, t.first_post_id AS thread_first_post_id
             FROM posts p INNER JOIN threads t ON t.id = p.thread_id
             WHERE p.user_id IN (?) AND p.created_at >= ?{$cursorSql} AND p.state = 'visible' AND t.state = 'visible' AND t.node_id IN (?)
             ORDER BY p.created_at DESC, p.id DESC LIMIT ?",
            [$userIds, $since, ...$cursorParams, $nodeIds, $limit],
        );
        $posts = $this->withAuthors($rows);
        return array_map(static fn (array $row, Post $post): array => [
            'post' => $post,
            'thread_title' => (string) $row['thread_title'],
            'node_id' => (int) $row['thread_node_id'],
            'is_thread' => (int) $row['thread_first_post_id'] === $post->id,
        ], $rows, $posts);
    }

    public function updateRendered(int $postId, string $html, int $version): void
    {
        $this->db->update('posts', ['message_html' => $html, 'render_version' => $version], ['id' => $postId]);
    }

    /**
     * Hydrates post rows with their authors, loaded by primary key in one
     * extra query. A join would let the planner misjudge how many posts a
     * range matches (thread positions are heavily skewed) and hash-join the
     * whole users table instead of looking up a handful of authors.
     *
     * @param list<array<string, scalar|null>> $rows
     * @return list<Post>
     */
    private function withAuthors(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) $r['user_id'], $rows))));
        $authors = $ids === [] ? [] : $this->db->keyed(
            'SELECT ' . PostAuthor::COLUMNS . ' FROM users u LEFT JOIN user_groups g ON g.id = u.primary_group_id WHERE u.id IN (?)',
            [$ids],
        );
        $since = $this->onlineSince();
        return array_map(static function (array $row) use ($authors, $since): Post {
            $author = $authors[(int) $row['user_id']] ?? ['author_id' => null];
            return Post::fromRow($row, PostAuthor::fromRow($row + $author, $since));
        }, $rows);
    }

    private function onlineSince(): int
    {
        return $this->clock->timestamp() - 60 * $this->settings->int(Setting::OnlineWindowMinutes);
    }
}
