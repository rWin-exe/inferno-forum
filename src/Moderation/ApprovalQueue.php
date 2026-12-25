<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Permission\Permission;

/**
 * New threads and replies that wait for approval, for the moderators who
 * decide on them: what the board held back when it was written (see
 * HoldReason), and what it took out of sight because members reported it
 * (see ReportHolds). What has waited longest comes first.
 *
 * Every entry is known by its post: a thread by the post it starts with.
 * Replies in a thread that waits itself, or that was deleted, join once the
 * thread is visible.
 */
final readonly class ApprovalQueue
{
    public const string ALL = 'all';
    public const string THREADS = 'threads';
    public const string REPLIES = 'replies';
    public const string REPORTED = 'reported';
    public const array FILTERS = [self::ALL, self::THREADS, self::REPLIES, self::REPORTED];

    public const int PER_PAGE = 20;

    public function __construct(private Connection $db)
    {
    }

    /**
     * The forums whose waiting content the visitor decides on: those where
     * they may approve, and read what others write.
     *
     * @return list<int>
     */
    public function forums(Visitor $visitor): array
    {
        $rights = $visitor->permissions;
        return array_values(array_intersect(
            $rights->nodesWith(Permission::ModApprove),
            $rights->nodesWith(Permission::ViewNode),
            $rights->nodesWith(Permission::ViewThreads),
            $rights->nodesWith(Permission::ViewOthersThreads),
        ));
    }

    public function counts(Visitor $visitor): ApprovalCounts
    {
        $forums = $this->forums($visitor);
        if ($forums === []) {
            return new ApprovalCounts([]);
        }
        return new ApprovalCounts(array_map(
            static fn (array $row): array => [
                'node' => (int) $row['node_id'],
                'thread' => (int) $row['is_thread'] === 1,
                'reported' => (int) $row['reported'] === 1,
                'count' => (int) $row['entries'],
                'oldest' => (int) $row['oldest'],
            ],
            $this->db->select(
                'SELECT node_id, is_thread, reported, COUNT(*) AS entries, MIN(since) AS oldest FROM (' . self::ENTRIES . ') q GROUP BY node_id, is_thread, reported',
                [$forums, $forums],
            ),
        ));
    }

    /**
     * One page of the queue, what has waited longest first: the post, since
     * when it waits, and the report that took it out of sight (0: none did).
     *
     * @param int $nodeId one forum, or 0 for all the visitor decides on
     * @return list<array{post: int, since: int, report: int}>
     */
    public function page(Visitor $visitor, string $filter = self::ALL, int $nodeId = 0, int $page = 1, int $perPage = self::PER_PAGE): array
    {
        $forums = $this->forums($visitor);
        if ($nodeId !== 0) {
            $forums = array_values(array_intersect($forums, [$nodeId]));
        }
        if ($forums === []) {
            return [];
        }
        $where = match ($filter) {
            self::THREADS => ' WHERE is_thread = 1',
            self::REPLIES => ' WHERE is_thread = 0',
            self::REPORTED => ' WHERE reported = 1',
            default => '',
        };
        return array_map(
            static fn (array $row): array => ['post' => (int) $row['post_id'], 'since' => (int) $row['since'], 'report' => (int) ($row['report_id'] ?? 0)],
            $this->db->select(
                'SELECT post_id, since, report_id FROM (' . self::ENTRIES . ") q{$where} ORDER BY since, post_id LIMIT ? OFFSET ?",
                [$forums, $forums, $perPage, (max(1, $page) - 1) * $perPage],
            ),
        );
    }

    /** Every waiting entry in the forums given twice; the two states are written out, for the indexes over what waits. */
    private const string ENTRIES = "SELECT w.post_id, w.node_id, w.is_thread, r.id AS report_id, CASE WHEN r.id IS NULL THEN 0 ELSE 1 END AS reported,
            CASE WHEN r.id IS NULL THEN w.created_at ELSE r.held_at END AS since
         FROM (
            SELECT t.first_post_id AS post_id, t.node_id, 1 AS is_thread, t.created_at FROM threads t WHERE t.state = 'moderated' AND t.node_id IN (?)
            UNION ALL
            SELECT p.id AS post_id, t.node_id, 0 AS is_thread, p.created_at FROM posts p INNER JOIN threads t ON t.id = p.thread_id
             WHERE p.state = 'moderated' AND t.state = 'visible' AND t.node_id IN (?)
         ) w
         LEFT JOIN reports r ON r.content_type = 'post' AND r.content_id = w.post_id AND r.held_at > 0";
}
