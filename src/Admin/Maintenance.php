<?php

declare(strict_types=1);

namespace Inferno\Admin;

use Inferno\Database\Connection;
use Inferno\Formatter\PlainText;
use Inferno\Forum\MessageRenderer;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\TagService;
use Inferno\Forum\Post;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadMaintenance;
use Inferno\Search\SearchIndexer;

/**
 * Rebuild tools: recompute every denormalised counter from source data
 * (after imports, crashes or manual database edits).
 */
final readonly class Maintenance
{
    public function __construct(
        private Connection $db,
        private NodeRepository $nodes,
        private ThreadMaintenance $threads,
        private SearchIndexer $search,
        private MessageRenderer $renderer,
        private TagService $tags,
    ) {
    }

    /**
     * Has the database look at the size of its tables, by which it plans.
     *
     * @return bool whether it had to be asked for it
     */
    public function lookAtTables(): bool
    {
        $asked = $this->db->refreshStatistics();
        // How many threads forums have decides whether the newest are found walking back in time, or by sorting those
        // of all forums. SQLite's usual sample stops counting at a thousand.
        return $this->db->refreshStatistics(['threads']) || $asked;
    }

    /** @return int threads processed (their tags' counts are rebuilt too) */
    public function rebuildThreads(): int
    {
        $count = 0;
        $last = 0;
        while (($ids = $this->db->column('SELECT id FROM threads WHERE id > ? ORDER BY id LIMIT 500', [$last])) !== []) {
            $first = (int) $ids[0];
            $last = (int) $ids[count($ids) - 1];
            $this->db->transaction(function (Connection $db) use ($first, $last): void {
                $this->threads->rebuildRange($first, $last);
                $db->execute(
                    'UPDATE threads SET vote_count = (SELECT COUNT(*) FROM thread_votes v WHERE v.thread_id = threads.id)
                      WHERE id BETWEEN ? AND ? AND (vote_count <> 0 OR suggestion_status <> ?)',
                    [$first, $last, ''],
                );
            });
            $count += count($ids);
        }
        $this->tags->recountAll();
        return $count;
    }

    /** @return int forums processed */
    public function rebuildForums(): int
    {
        $ids = array_map(intval(...), $this->db->column("SELECT id FROM nodes WHERE node_type = 'forum'"));
        foreach ($ids as $id) {
            $this->nodes->rebuildCounters($id);
        }
        return count($ids);
    }

    /** @return int members processed */
    public function rebuildMembers(): int
    {
        $count = 0;
        $last = 0;
        while (($ids = $this->db->ints('SELECT id FROM users WHERE id > ? ORDER BY id LIMIT 500', [$last])) !== []) {
            $last = $ids[count($ids) - 1];
            $this->recountMembers($ids[0], $last);
            $count += count($ids);
        }
        return $count;
    }

    private function recountMembers(int $first, int $last): void
    {
        $this->db->execute(
            "UPDATE users SET
                message_count = (SELECT COUNT(*) FROM posts p INNER JOIN threads t ON t.id = p.thread_id INNER JOIN nodes n ON n.id = t.node_id
                                 WHERE p.user_id = users.id AND p.state = 'visible' AND t.state = 'visible' AND n.count_messages = 1),
                thread_count = (SELECT COUNT(*) FROM threads t WHERE t.user_id = users.id AND t.state = 'visible'),
                solution_count = (SELECT COUNT(*) FROM posts p INNER JOIN threads t ON t.id = p.thread_id
                                  WHERE p.user_id = users.id AND t.solution_post_id = p.id AND t.user_id <> users.id AND t.thread_type = 'question' AND t.state = 'visible'),
                reaction_score = COALESCE((SELECT SUM(r.score) FROM post_reactions pr INNER JOIN reactions r ON r.id = pr.reaction_id
                                 WHERE pr.post_user_id = users.id), 0),
                trophy_points = COALESCE((SELECT SUM(t.points) FROM user_trophies ut INNER JOIN trophies t ON t.id = ut.trophy_id
                                 WHERE ut.user_id = users.id), 0)
             WHERE id BETWEEN ? AND ?",
            [$first, $last],
        );
    }

    /**
     * Re-renders signatures stored by an older formatter version (posts are
     * re-rendered lazily when displayed; signatures are shown in bulk, so
     * they are refreshed here instead).
     *
     * @return int signatures re-rendered
     */
    public function rerenderSignatures(): int
    {
        $count = 0;
        do {
            $rows = $this->db->select(
                "SELECT id, signature FROM users WHERE signature_render_version <> ? AND signature IS NOT NULL AND signature <> '' ORDER BY id LIMIT 200",
                [$this->renderer->version()],
            );
            foreach ($rows as $row) {
                $this->db->update('users', [
                    'signature_html' => $this->renderer->render((string) $row['signature'], inline: true, allowImages: false)->html,
                    'signature_render_version' => $this->renderer->version(),
                ], ['id' => (int) $row['id']]);
                $count++;
            }
        } while ($rows !== []);
        return $count;
    }

    /** @return int posts indexed */
    public function rebuildSearch(): int
    {
        if ($this->db->driver() === 'sqlite') {
            return $this->rebuildSqliteSearch();
        }
        $this->db->execute('DELETE FROM search_index');
        return $this->indexPosts(batchTransactions: true);
    }

    /**
     * SQLite builds its full-text index in one pass once the entries are in
     * (FTS5's "rebuild") instead of entry by entry through the triggers,
     * which slows down sharply as the index outgrows the page cache: 100,000
     * posts take seconds instead of minutes. All in one transaction, so
     * searches use the old index until the new one is complete; posting
     * waits meanwhile.
     */
    private function rebuildSqliteSearch(): int
    {
        return $this->db->transaction(function (Connection $db): int {
            $triggers = $db->column("SELECT sql FROM sqlite_master WHERE type = 'trigger' AND name IN ('search_index_ai', 'search_index_ad')");
            $db->execute('DROP TRIGGER IF EXISTS search_index_ai');
            $db->execute('DROP TRIGGER IF EXISTS search_index_ad');
            $db->execute('DELETE FROM search_index');
            $count = $this->indexPosts(batchTransactions: false);
            $db->execute("INSERT INTO search_fts(search_fts) VALUES ('rebuild')");
            foreach ($triggers as $sql) {
                $db->execute((string) $sql);
            }
            return $count;
        });
    }

    /** Indexes every visible post of a visible thread, in id order. */
    private function indexPosts(bool $batchTransactions): int
    {
        $count = 0;
        $lastId = 0;
        do {
            $rows = $this->db->select(
                "SELECT p.*, t.title AS t_title, t.node_id AS t_node_id, t.first_post_id AS t_first_post_id FROM posts p
                 INNER JOIN threads t ON t.id = p.thread_id
                 WHERE p.id > ? AND p.state = 'visible' AND t.state = 'visible' ORDER BY p.id LIMIT 500",
                [$lastId],
            );
            $batch = function () use ($rows, &$lastId, &$count): void {
                foreach ($rows as $row) {
                    $post = Post::fromRow($row);
                    $thread = new Thread(
                        (int) $row['thread_id'], (int) $row['t_node_id'], 0, '', (string) $row['t_title'], 0, 0, 0,
                        (int) $row['t_first_post_id'], 0, 0, 0, '', false, false, \Inferno\Forum\ContentState::Visible,
                    );
                    $this->search->indexPost($post, $thread, PlainText::forSearch((string) $row['message_html']));
                    $lastId = $post->id;
                    $count++;
                }
            };
            // One transaction per batch: committing every entry on its own costs more than indexing it.
            $batchTransactions ? $this->db->transaction($batch) : $batch();
        } while ($rows !== []);
        return $count;
    }
}
