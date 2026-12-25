<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Attachment\AttachmentService;
use Inferno\Database\Connection;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\TagService;
use Inferno\Forum\Thread;
use Inferno\Search\SearchIndexer;

/**
 * Permanently removes posts and threads with everything that hangs off
 * them (reactions, alerts, bookmarks, revisions, attachments, polls, reads,
 * watches, tags, redirects, search entries). Callers check permissions, keep
 * member statistics right and write the log; this is the shared mechanics,
 * used by moderation and by account deletion.
 */
final readonly class ContentPurger
{
    public function __construct(
        private Connection $db,
        private NodeRepository $nodes,
        private SearchIndexer $search,
        private AttachmentService $attachments,
        private TagService $tags,
    ) {
    }

    /**
     * Removes posts. Thread positions and counters are the caller's to rebuild.
     *
     * @param list<int> $postIds
     */
    public function purgePosts(array $postIds): void
    {
        foreach (array_chunk($postIds, 500) as $chunk) {
            // Reaction scores received through these posts are withdrawn from their authors.
            foreach ($this->db->select('SELECT p.user_id, SUM(r.score) AS score FROM post_reactions pr
                INNER JOIN posts p ON p.id = pr.post_id INNER JOIN reactions r ON r.id = pr.reaction_id
                WHERE pr.post_id IN (?) GROUP BY p.user_id', [$chunk]) as $row) {
                $this->db->execute('UPDATE users SET reaction_score = reaction_score - ? WHERE id = ?', [(int) $row['score'], (int) $row['user_id']]);
            }
            $this->db->execute('DELETE FROM post_reactions WHERE post_id IN (?)', [$chunk]);
            $this->db->execute('DELETE FROM post_votes WHERE post_id IN (?)', [$chunk]);
            // Alerts saying that the post was removed stay: they are all its author has left of it.
            $this->db->execute("DELETE FROM alerts WHERE content_type = 'post' AND content_id IN (?) AND alert_type NOT IN ('deleted', 'rejected')", [$chunk]);
            $this->db->execute("DELETE FROM deletion_log WHERE content_type = 'post' AND content_id IN (?)", [$chunk]);
            $this->db->execute('DELETE FROM bookmarks WHERE post_id IN (?)', [$chunk]);
            $this->db->execute('DELETE FROM post_revisions WHERE post_id IN (?)', [$chunk]);
            $this->attachments->deleteForContent('post', $chunk);
            $this->search->removePosts($chunk);
            $this->db->execute('DELETE FROM posts WHERE id IN (?)', [$chunk]);
        }
    }

    /**
     * Removes a thread with all its posts and updates its forum's counters.
     */
    public function purgeThread(Thread $thread): void
    {
        $this->purgePosts(array_map(intval(...), $this->db->column('SELECT id FROM posts WHERE thread_id = ?', [$thread->id])));
        foreach (['thread_reads', 'thread_watches', 'poll_votes', 'poll_options', 'polls', 'thread_reply_bans', 'thread_schedules', 'thread_events', 'thread_announcements', 'featured_threads', 'thread_votes', 'articles', 'thread_field_values', 'website_pages'] as $table) {
            $this->db->delete($table, ['thread_id' => $thread->id]);
        }
        // Votes a duplicate passed on stay with its original; duplicates of this thread no longer lead anywhere.
        $this->db->update('thread_votes', ['via_thread_id' => 0], ['via_thread_id' => $thread->id]);
        $this->db->update('threads', ['duplicate_of' => 0], ['duplicate_of' => $thread->id]);
        $this->tags->detachThread($thread->id);
        $this->db->delete('threads', ['id' => $thread->id]);
        $this->db->execute('DELETE FROM thread_redirects WHERE thread_id = ? OR target_thread_id = ?', [$thread->id, $thread->id]);
        $this->db->execute("DELETE FROM alerts WHERE content_type = 'thread' AND content_id = ? AND alert_type NOT IN ('deleted', 'rejected')", [$thread->id]);
        $this->db->execute("DELETE FROM deletion_log WHERE content_type = 'thread' AND content_id = ?", [$thread->id]);
        $this->search->removeThread($thread->id);
        $this->nodes->rebuildCounters($thread->nodeId);
    }
}
