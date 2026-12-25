<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\User\IgnoreService;
use Time\Duration;

/**
 * Highlights of a long thread: the replies readers valued most, by their
 * reaction score and helpful votes together, shown below the opening post
 * on the first page so that newcomers find the best of a discussion
 * without reading every page. An accepted solution has a box of its own
 * and is left out here, as are replies by members the reader ignores.
 *
 * Finding them reads all of a thread's replies, so the candidates are
 * kept in the cache for a while and dropped as soon as a reaction or a
 * helpful vote in the thread changes. Each reply is checked again when it
 * is shown: hidden, deleted or moved replies never appear.
 */
final readonly class ThreadHighlights
{
    /** Shorter threads are read in full anyway. */
    public const int MIN_REPLIES = 15;
    public const int MIN_SCORE = 3;
    public const int SHOWN = 3;
    /** Enough to fill the box even when the reader ignores a few of the authors. */
    private const int CANDIDATES = 12;

    public function __construct(
        private Connection $db,
        private Cache $cache,
        private PostRepository $posts,
        private IgnoreService $ignores,
    ) {
    }

    /**
     * @param int $readerId the member reading, 0 for a guest
     * @return list<Post> with their authors, the most valued first
     */
    public function forThread(Thread $thread, int $readerId = 0): array
    {
        if ($thread->replyCount < self::MIN_REPLIES || $thread->state !== ContentState::Visible) {
            return [];
        }
        $ids = $this->cache->remember(self::key($thread->id), Duration::fromMinutes(10), fn (): array => array_map(intval(...), $this->db->column(
            "SELECT id FROM posts WHERE thread_id = ? AND state = 'visible' AND position > 0 AND reaction_score + vote_count >= ?
              ORDER BY reaction_score + vote_count DESC, position, id LIMIT ?",
            [$thread->id, self::MIN_SCORE, self::CANDIDATES],
        )));
        if ($ids === []) {
            return [];
        }

        $ignored = array_fill_keys($this->ignores->ignoredIds($readerId), true);
        $shown = array_values(array_filter(
            $this->posts->findManyWithAuthor($ids),
            static fn (Post $post): bool => $post->threadId === $thread->id
                && $post->state === ContentState::Visible
                && $post->position > 0
                && !($thread->isSolved() && $post->id === $thread->solutionPostId)
                && !isset($ignored[$post->userId])
                && self::score($post) >= self::MIN_SCORE,
        ));
        usort($shown, static fn (Post $a, Post $b): int => [self::score($b), $a->position, $a->id] <=> [self::score($a), $b->position, $b->id]);
        return array_slice($shown, 0, self::SHOWN);
    }

    /** How much readers valued a reply: its reaction score and helpful votes. */
    public static function score(Post $post): int
    {
        return $post->reactionScore + $post->voteCount;
    }

    /** A reaction or helpful vote in the thread changed. */
    public function forget(int $threadId): void
    {
        $this->cache->delete(self::key($threadId));
    }

    private static function key(int $threadId): string
    {
        return 'thread-highlights.' . $threadId;
    }
}
