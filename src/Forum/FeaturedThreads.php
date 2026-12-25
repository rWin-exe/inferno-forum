<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Formatter\PlainText;
use Inferno\Kernel\Clock;
use Inferno\Moderation\ModerationLog;
use Inferno\Support\Str;

/**
 * Threads the team features: newest first, on the forum index, on a page of
 * their own and in a feed, each with a short excerpt (the team's own words
 * or the start of the first post). Readers see only those they may read.
 */
final readonly class FeaturedThreads
{
    /** The longest excerpt the team may write, and how much of a first post stands in for one. */
    public const int EXCERPT_LENGTH = 300;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private ThreadRepository $threads,
        private NodeRepository $nodes,
        private ThreadEvents $events,
        private AlertService $alerts,
        private ModerationLog $log,
        private LanguageSections $languages,
    ) {
    }

    /**
     * Features the thread, or changes its excerpt when it is featured already
     * (it keeps its place then).
     */
    public function feature(Visitor $visitor, Thread $thread, string $excerpt): void
    {
        $excerpt = Str::limit(trim(preg_replace('/\s+/u', ' ', $excerpt) ?? ''), self::EXCERPT_LENGTH);
        $already = $this->of($thread->id) !== null;
        if ($already) {
            $this->db->update('featured_threads', ['excerpt' => $excerpt !== '' ? $excerpt : null], ['thread_id' => $thread->id]);
            return;
        }
        $this->db->insert('featured_threads', [
            'thread_id' => $thread->id,
            'featured_by_user_id' => $visitor->id,
            'featured_at' => $this->clock->timestamp(),
            'excerpt' => $excerpt !== '' ? $excerpt : null,
        ], idColumn: null);
        $this->events->record($thread->id, 'feature', $visitor->id);
        $this->log->record($visitor, 'thread_feature', 'thread', $thread->id, $thread->title, $thread->userId);
        if ($thread->userId > 0 && $thread->userId !== $visitor->id) {
            $this->alerts->send($thread->userId, $visitor->user?->summary(), AlertType::ThreadFeatured, 'thread', $thread->id, ['title' => $thread->title]);
        }
    }

    public function unfeature(Visitor $visitor, Thread $thread): bool
    {
        if ($this->db->execute('DELETE FROM featured_threads WHERE thread_id = ?', [$thread->id]) === 0) {
            return false;
        }
        $this->events->record($thread->id, 'unfeature', $visitor->id);
        $this->log->record($visitor, 'thread_unfeature', 'thread', $thread->id, $thread->title, $thread->userId);
        return true;
    }

    /**
     * Since when the thread is featured and with which excerpt ('' for the
     * start of its first post), or null when it is not.
     *
     * @return array{featured_at: int, excerpt: string}|null
     */
    public function of(int $threadId): ?array
    {
        $row = $this->db->first('SELECT featured_at, excerpt FROM featured_threads WHERE thread_id = ?', [$threadId]);
        return $row === null ? null : ['featured_at' => (int) $row['featured_at'], 'excerpt' => (string) ($row['excerpt'] ?? '')];
    }

    /**
     * Featured threads the visitor may read, newest first.
     *
     * Here and below, threads are joined from the left and compared through
     * COALESCE, so that every database starts with the few that are featured.
     * SQLite, which assumes much of an empty table, looked at all threads of
     * the forums instead.
     *
     * @return list<array{thread: Thread, excerpt: string, featured_at: int}>
     */
    public function forVisitor(Visitor $visitor, int $readCutoff, int $limit, int $offset = 0): array
    {
        $forums = $this->readableForums($visitor);
        if ($forums === [] || $limit <= 0) {
            return [];
        }
        $rows = $this->db->select(
            "SELECT f.thread_id, f.featured_at, f.excerpt, a.teaser, p.message_html FROM featured_threads f
             LEFT JOIN threads t ON t.id = f.thread_id LEFT JOIN posts p ON p.id = t.first_post_id
             LEFT JOIN articles a ON a.thread_id = t.id AND t.thread_type = 'article'
             WHERE COALESCE(t.node_id, 0) IN (?) AND COALESCE(t.state, '') = 'visible'
             ORDER BY f.featured_at DESC, f.thread_id DESC LIMIT " . $limit . ' OFFSET ' . max(0, $offset),
            [$forums],
        );
        $threads = [];
        foreach ($this->threads->listed(array_map(static fn (array $row): int => (int) $row['thread_id'], $rows), $visitor->id, $readCutoff) as $thread) {
            $threads[$thread->id] = $thread;
        }
        $featured = [];
        foreach ($rows as $row) {
            $thread = $threads[(int) $row['thread_id']] ?? null;
            if ($thread !== null) {
                $featured[] = ['thread' => $thread, 'excerpt' => self::excerpt($row), 'featured_at' => (int) $row['featured_at']];
            }
        }
        return $featured;
    }

    /** How many featured threads the visitor may read. */
    public function countFor(Visitor $visitor): int
    {
        $forums = $this->readableForums($visitor);
        return $forums === [] ? 0 : (int) $this->db->scalar(
            "SELECT COUNT(*) FROM featured_threads f LEFT JOIN threads t ON t.id = f.thread_id WHERE COALESCE(t.node_id, 0) IN (?) AND COALESCE(t.state, '') = 'visible'",
            [$forums],
        );
    }

    /**
     * The newest featured threads in these forums, for a feed: the columns
     * a feed entry needs, with the excerpt to use as its summary.
     *
     * @param list<int> $forumIds
     * @return list<array<string, scalar|null>>
     */
    public function forFeed(array $forumIds, string $columns, int $limit): array
    {
        if ($forumIds === []) {
            return [];
        }
        return array_map(
            static fn (array $row): array => ['summary' => self::excerpt($row)] + $row,
            $this->db->select(
                $columns . ", f.excerpt, f.featured_at, a.teaser FROM featured_threads f LEFT JOIN threads t ON t.id = f.thread_id LEFT JOIN posts p ON p.id = t.first_post_id
                 LEFT JOIN articles a ON a.thread_id = t.id AND t.thread_type = 'article'
                 WHERE COALESCE(t.node_id, 0) IN (?) AND COALESCE(t.state, '') = 'visible' ORDER BY f.featured_at DESC, f.thread_id DESC LIMIT " . $limit,
                [$forumIds],
            ),
        );
    }

    /** When threads are merged: the one that goes on is featured if the merged one was. */
    public function carry(int $fromThreadId, int $toThreadId): void
    {
        if ($this->of($toThreadId) === null) {
            $this->db->execute('UPDATE featured_threads SET thread_id = ? WHERE thread_id = ?', [$toThreadId, $fromThreadId]);
        }
        $this->db->execute('DELETE FROM featured_threads WHERE thread_id = ?', [$fromThreadId]);
    }

    /**
     * Forums whose threads the visitor may read, all of them (forums where
     * members read only their own threads stay out).
     *
     * @return list<int>
     */
    private function readableForums(Visitor $visitor): array
    {
        return $this->languages->listed($this->nodes->tree())->readableForumIds($visitor->permissions);
    }

    /**
     * The team's words, else those of an article's author, else the start of the first post.
     *
     * @param array<string, scalar|null> $row
     */
    private static function excerpt(array $row): string
    {
        $own = trim((string) ($row['excerpt'] ?? '')) ?: (string) ($row['teaser'] ?? '');
        return $own !== '' ? $own : Str::limit(PlainText::forExcerpt((string) ($row['message_html'] ?? '')), self::EXCERPT_LENGTH);
    }
}
