<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Database\Connection;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;

final class NodeRepository
{
    private ?NodeTree $tree = null;
    /** Which texts the tree was built with. */
    private string $texts = '';

    public function __construct(
        private readonly Connection $db,
        private readonly ContentTranslations $translations,
    ) {
    }

    /** Every forum, with its texts in the reader's language. */
    public function tree(): NodeTree
    {
        $texts = $this->translations->state();
        if ($this->tree === null || $this->texts !== $texts) {
            $nodes = [];
            foreach ($this->db->select('SELECT * FROM nodes ORDER BY display_order, id') as $row) {
                $node = Node::fromRow($this->translations->row(Translatable::Forum, $row));
                $nodes[$node->id] = $node;
            }
            $this->tree = new NodeTree($nodes);
            $this->texts = $texts;
        }
        return $this->tree;
    }

    public function find(int $id): ?Node
    {
        return $this->tree()->get($id);
    }

    /** Drops the per-request memo after writes. */
    public function forget(): void
    {
        $this->tree = null;
    }

    /**
     * Recomputes a forum's counters and last-post data from its threads. The
     * last post is that of the thread its list shows first, so a sunk thread
     * makes way for others.
     */
    public function rebuildCounters(int $nodeId): void
    {
        $counts = $this->db->first(
            "SELECT COUNT(*) AS threads, COALESCE(SUM(reply_count + 1), 0) AS posts FROM threads WHERE node_id = ? AND state = 'visible'",
            [$nodeId],
        ) ?? ['threads' => 0, 'posts' => 0];
        $last = $this->db->first(
            "SELECT id, title, last_post_id, last_post_at, last_post_user_id, last_post_username FROM threads
             WHERE node_id = ? AND state = 'visible' ORDER BY bumped_at DESC, id DESC LIMIT 1",
            [$nodeId],
        );

        $this->db->update('nodes', [
            'thread_count' => (int) $counts['threads'],
            'post_count' => (int) $counts['posts'],
            'last_post_id' => (int) ($last['last_post_id'] ?? 0),
            'last_post_at' => (int) ($last['last_post_at'] ?? 0),
            'last_post_user_id' => (int) ($last['last_post_user_id'] ?? 0),
            'last_post_username' => (string) ($last['last_post_username'] ?? ''),
            'last_thread_id' => (int) ($last['id'] ?? 0),
            'last_thread_title' => (string) ($last['title'] ?? ''),
        ], ['id' => $nodeId]);
        $this->forget();
    }
}
