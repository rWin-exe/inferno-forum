<?php

declare(strict_types=1);

namespace Inferno\Search;

use Inferno\Database\Connection;
use Inferno\Formatter\PlainText;
use Inferno\Forum\ContentState;
use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Forum\Post;
use Inferno\Forum\Thread;

/**
 * Maintains the search_index table; the engine-specific full-text
 * structures (FTS5 triggers, FULLTEXT, tsvector) follow automatically.
 */
final readonly class SearchIndexer
{
    public function __construct(private Connection $db, private ThreadFieldValues $fields)
    {
    }

    public function indexPost(Post $post, Thread $thread, string $plainText): void
    {
        $isFirst = $post->id === $thread->firstPostId || $thread->firstPostId === 0;
        if ($isFirst) {
            // What the thread says to the fields of its forum is found like the words of its first post.
            $plainText = implode("\n", [$plainText, ...$this->fields->texts($thread)]);
        }
        $this->db->upsert('search_index', [
            'content_type' => 'post',
            'content_id' => $post->id,
            'thread_id' => $thread->id,
            'node_id' => $thread->nodeId,
            'user_id' => $post->userId,
            // The thread title is indexed once, on the first post, to avoid
            // every reply matching title words.
            'title' => $isFirst ? mb_substr($thread->title, 0, 150) : '',
            'body' => mb_substr($plainText, 0, 200_000),
            'created_at' => $post->createdAt,
        ], ['content_type', 'content_id']);
    }

    /**
     * @param list<int> $postIds
     */
    public function removePosts(array $postIds): void
    {
        if ($postIds !== []) {
            $this->db->execute("DELETE FROM search_index WHERE content_type = 'post' AND content_id IN (?)", [$postIds]);
        }
    }

    public function removeThread(int $threadId): void
    {
        $this->db->execute("DELETE FROM search_index WHERE content_type = 'post' AND thread_id = ?", [$threadId]);
    }

    /**
     * After posts moved into or out of a thread: every entry names its
     * current thread and forum, only the first post carries the title, and
     * only visible posts of a visible thread are indexed.
     */
    public function syncThread(Thread $thread): void
    {
        // Explicit id lists rather than IN (SELECT …): not every engine optimises
        // subqueries in UPDATE and DELETE, and the index can be large.
        $postIds = array_map(intval(...), $this->db->column('SELECT id FROM posts WHERE thread_id = ?', [$thread->id]));
        foreach (array_chunk($postIds, 500) as $chunk) {
            $this->db->execute(
                "UPDATE search_index SET thread_id = ?, node_id = ?, title = ''
                 WHERE content_type = 'post' AND content_id IN (?) AND (thread_id <> ? OR node_id <> ? OR title <> '')",
                [$thread->id, $thread->nodeId, $chunk, $thread->id, $thread->nodeId],
            );
        }
        if ($thread->state !== ContentState::Visible) {
            $this->removeThread($thread->id);
            return;
        }
        $hidden = array_map(intval(...), $this->db->column("SELECT id FROM posts WHERE thread_id = ? AND state <> 'visible'", [$thread->id]));
        foreach (array_chunk($hidden, 500) as $chunk) {
            $this->removePosts($chunk);
        }
        $missing = $this->db->select(
            "SELECT p.* FROM posts p LEFT JOIN search_index s ON s.content_type = 'post' AND s.content_id = p.id
             WHERE p.thread_id = ? AND p.state = 'visible' AND s.id IS NULL",
            [$thread->id],
        );
        foreach ($missing as $row) {
            $this->indexPost(Post::fromRow($row), $thread, PlainText::forSearch((string) $row['message_html']));
        }
        $this->db->execute(
            "UPDATE search_index SET title = ? WHERE content_type = 'post' AND content_id = ?",
            [mb_substr($thread->title, 0, 150), $thread->firstPostId],
        );
    }

    /** After a move or retitle. */
    public function updateThread(Thread $thread): void
    {
        $this->db->execute("UPDATE search_index SET node_id = ? WHERE content_type = 'post' AND thread_id = ?", [$thread->nodeId, $thread->id]);
        $this->db->execute(
            "UPDATE search_index SET title = ? WHERE content_type = 'post' AND content_id = ?",
            [mb_substr($thread->title, 0, 150), $thread->firstPostId],
        );
        // The new forum may ask for other fields.
        if ($this->fields->haveTexts($thread->id)) {
            $this->updateOpening($thread);
        }
    }

    /** After a change to what a thread says to the fields of its forum. */
    public function updateOpening(Thread $thread): void
    {
        $this->updatePost($thread->firstPostId, $thread);
    }

    /** Indexes a post of the thread again; one that is not found yet stays so. */
    public function updatePost(int $postId, Thread $thread): void
    {
        $row = $this->db->first(
            "SELECT p.* FROM posts p INNER JOIN search_index s ON s.content_type = 'post' AND s.content_id = p.id WHERE p.id = ?",
            [$postId],
        );
        if ($row !== null) {
            $this->indexPost(Post::fromRow($row), $thread, PlainText::forSearch((string) $row['message_html']));
        }
    }
}
