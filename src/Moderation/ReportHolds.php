<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\PostRepository;
use Inferno\Forum\ThreadRepository;
use Inferno\Kernel\Clock;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\User\UserRepository;
use Inferno\User\UserState;

/**
 * Holding a post for approval once enough established members reported it
 * (see the report_hold_* settings), so that it is out of sight before a
 * moderator gets to it. Only members with enough messages and days of
 * membership count, each once since the report was last closed, and
 * accounts that signed in or posted from the same address count as one.
 * Posts of the team are never held. A moderator who rejects the report
 * shows the post again.
 */
final readonly class ReportHolds
{
    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Settings $settings,
        private PostRepository $posts,
        private ThreadRepository $threads,
        private UserRepository $users,
        private ModerationService $moderation,
    ) {
    }

    /** After a member reported something: holds it when that report tipped the balance. */
    public function afterReport(int $reportId): bool
    {
        $threshold = $this->settings->int(Setting::ReportHoldThreshold);
        $report = $threshold > 0 ? $this->db->first('SELECT content_type, content_id, state, resolved_at, held_at FROM reports WHERE id = ?', [$reportId]) : null;
        if ($report === null || $report['content_type'] !== 'post' || $report['state'] !== 'open' || (int) $report['held_at'] > 0) {
            return false;
        }
        $post = $this->posts->find((int) $report['content_id']);
        $thread = $post !== null ? $this->threads->find($post->threadId) : null;
        if ($post === null || $thread === null) {
            return false;
        }
        $author = $post->userId > 0 ? $this->users->find($post->userId) : null;
        if ($author !== null && $author->isStaff) {
            return false;
        }
        $reporters = $this->db->ints(
            'SELECT DISTINCT user_id FROM report_comments WHERE report_id = ? AND is_report = ? AND created_at >= ?',
            [$reportId, true, (int) $report['resolved_at']],
        );
        $established = $reporters === [] ? [] : $this->db->ints(
            'SELECT id FROM users WHERE id IN (?) AND id <> ? AND message_count >= ? AND created_at <= ? AND is_banned = ? AND state = ?',
            [
                $reporters,
                $post->userId,
                $this->settings->int(Setting::ReportHoldMinMessages),
                $this->clock->timestamp() - $this->settings->int(Setting::ReportHoldMinDays) * 86_400,
                false,
                UserState::Valid->value,
            ],
        );
        $people = $this->people($established);
        if ($people < $threshold || !$this->moderation->holdForReports($post, $thread, $people)) {
            return false;
        }
        $this->db->update('reports', ['held_at' => $this->clock->timestamp()], ['id' => $reportId]);
        return true;
    }

    /**
     * After a moderator decided on a report: rejected, a post the board held
     * is shown again; resolved, it stays in the approval queue for them.
     */
    public function afterDecision(Visitor $moderator, int $reportId, string $state): void
    {
        if ($state !== 'rejected') {
            return;
        }
        $report = $this->db->first('SELECT content_type, content_id, held_at FROM reports WHERE id = ?', [$reportId]);
        if ($report === null || $report['content_type'] !== 'post' || (int) $report['held_at'] === 0) {
            return;
        }
        $post = $this->posts->find((int) $report['content_id']);
        $thread = $post !== null ? $this->threads->find($post->threadId) : null;
        if ($post !== null && $thread !== null) {
            $this->moderation->releaseHold($moderator, $post, $thread);
        }
    }

    /**
     * How many people these accounts are: accounts that signed in or posted
     * from a shared address count as one.
     *
     * @param list<int> $userIds
     */
    private function people(array $userIds): int
    {
        if (count($userIds) < 2) {
            return count($userIds);
        }
        $owners = [];
        foreach ([
            ["SELECT DISTINCT user_id, ip FROM login_log WHERE user_id IN (?) AND success = ? AND ip <> ''", [$userIds, true]],
            ["SELECT DISTINCT user_id, ip FROM posts WHERE user_id IN (?) AND ip <> ''", [$userIds]],
        ] as [$sql, $params]) {
            foreach ($this->db->select($sql, $params) as $row) {
                $owners[(string) $row['ip']][(int) $row['user_id']] = true;
            }
        }
        // Accounts joined through any address they share.
        $group = array_combine($userIds, $userIds);
        $find = static function (int $id) use (&$group): int {
            while ($group[$id] !== $id) {
                $id = $group[$id] = $group[$group[$id]];
            }
            return $id;
        };
        foreach ($owners as $accounts) {
            $ids = array_keys($accounts);
            foreach (array_slice($ids, 1) as $other) {
                $group[$find($other)] = $find($ids[0]);
            }
        }
        return count(array_unique(array_map($find, $userIds)));
    }
}
