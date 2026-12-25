<?php

declare(strict_types=1);

namespace Inferno\Notification;

use Inferno\Database\Connection;
use Inferno\Forum\ForumIgnores;
use Inferno\Forum\WatchService;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\LocaleNegotiator;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionSet;
use Inferno\Queue\Handlers\SendMail;
use Inferno\Queue\JobQueue;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\User\IgnoreService;

use function Inferno\View\absolute_route;

/**
 * Daily and weekly summaries for members who prefer them to one e-mail per
 * event: new replies in the threads they watch by e-mail, and new threads in
 * the forums they watch by e-mail, with a tag they follow or by a member they
 * follow. Limited to what they may still read, and without what members they
 * ignore wrote. Members with nothing new get no e-mail.
 */
final class DigestService
{
    private const array PERIODS = ['daily' => 86_400, 'weekly' => 7 * 86_400];
    /** Cron may run a little early; a summary is not skipped for that. */
    private const int TOLERANCE = 900;
    private const int MAX_ITEMS = 15;

    /** @var array<int, PermissionSet> */
    private array $permissionSets = [];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly JobQueue $queue,
        private readonly PermissionService $permissions,
        private readonly LocaleNegotiator $locales,
        private readonly EmailUnsubscribe $unsubscribe,
        private readonly Settings $settings,
        private readonly WatchService $watches,
        private readonly ForumIgnores $forumIgnores,
        private readonly IgnoreService $ignores,
        private readonly ContentTranslations $translations,
    ) {
    }

    /** Sends the summaries that are due; returns how many members were handled. */
    public function run(int $limit = 500): int
    {
        $now = $this->clock->timestamp();
        $handled = 0;
        foreach (self::PERIODS as $frequency => $period) {
            $members = $this->db->select(
                "SELECT id, username, email, locale, digest_sent_at, permission_combination_id FROM users
                 WHERE email_frequency = ? AND digest_sent_at <= ? AND state = 'valid' AND is_banned = 0 AND email_verified_at > 0 AND email_unreachable_at = 0
                 ORDER BY digest_sent_at, id LIMIT " . max(1, $limit - $handled),
                [$frequency, $now - $period + self::TOLERANCE],
            );
            foreach ($members as $member) {
                // Everything since the last summary, however late cron runs, but no further
                // back than two periods (after a long pause there would be too much).
                $last = (int) $member['digest_sent_at'];
                $this->summarize($member, $frequency, $last > 0 ? max($last, $now - 2 * $period) : $now - $period, $now);
                $handled++;
            }
        }
        return $handled;
    }

    /**
     * Whether a member with these permissions may read the thread.
     *
     * @param array<string, scalar|null> $row a thread's node_id and user_id
     */
    public static function readable(PermissionSet $permissions, array $row, int $userId): bool
    {
        $nodeId = (int) $row['node_id'];
        return $permissions->has(Permission::ViewNode, $nodeId) && $permissions->has(Permission::ViewThreads, $nodeId)
            && ($permissions->has(Permission::ViewOthersThreads, $nodeId) || (int) $row['user_id'] === $userId);
    }

    /**
     * @param array<string, scalar|null> $member
     */
    private function summarize(array $member, string $frequency, int $since, int $now): void
    {
        $userId = (int) $member['id'];
        $permissions = $this->permissionSets[(int) $member['permission_combination_id']] ??= $this->permissions->load((int) $member['permission_combination_id']);

        // Nobody hears about messages of members they ignore, nor counts their own as news.
        $silent = [$userId, ...$this->ignores->ignoredIds($userId)];

        // Written since the last summary, and not read on the board meanwhile.
        $new = "p.thread_id = t.id AND p.state = 'visible' AND p.created_at > ? AND p.created_at > COALESCE(r.read_at, 0) AND p.user_id NOT IN (?)";
        $replies = array_values(array_filter($this->db->select(
            "SELECT t.id, t.title, t.node_id, t.user_id,
                    (SELECT COUNT(*) FROM posts p WHERE {$new}) AS new_posts,
                    (SELECT p.username FROM posts p WHERE {$new} ORDER BY p.created_at DESC, p.id DESC LIMIT 1) AS last_username
             FROM thread_watches w
             INNER JOIN threads t ON t.id = w.thread_id
             LEFT JOIN thread_reads r ON r.user_id = w.user_id AND r.thread_id = t.id
             WHERE w.user_id = ? AND w.notify_email = 1 AND t.state = 'visible' AND t.last_post_at > ?
               AND t.last_post_user_id <> ? AND COALESCE(r.read_at, 0) < t.last_post_at
               AND EXISTS (SELECT 1 FROM posts p WHERE {$new})
             ORDER BY t.last_post_at DESC LIMIT " . self::MAX_ITEMS,
            [$since, $silent, $since, $silent, $userId, $since, $userId, $since, $silent],
        ), static fn (array $row): bool => self::readable($permissions, $row, $userId)));

        $threads = $this->newThreads($userId, $silent, $since, $permissions);

        if ($replies !== [] || $threads !== []) {
            $board = $this->settings->string(Setting::BoardTitle);
            $locale = $this->locales->forMember((string) $member['locale']);
            SendMail::queue(
                $this->queue,
                (string) $member['email'],
                (string) $member['username'],
                $locale,
                'emails.digest_subject_' . $frequency,
                ['board' => $board],
                'digest',
                [
                    'recipient' => (string) $member['username'],
                    'frequency' => $frequency,
                    'replies' => array_map(static fn (array $row): array => [
                        'title' => (string) $row['title'],
                        'url' => absolute_route('thread.unread', ['id' => (int) $row['id']]),
                        'count' => (int) $row['new_posts'],
                        'last' => (string) $row['last_username'],
                    ], $replies),
                    'threads' => array_map(fn (array $row): array => [
                        'title' => (string) $row['title'],
                        'url' => absolute_route('thread', ['id' => (int) $row['id'], 'slug' => Str::slug((string) $row['title'])]),
                        'forum' => $this->translations->text(Translatable::Forum, (int) $row['node_id'], 'title', (string) $row['forum'], $locale),
                        'author' => (string) $row['username'],
                    ], $threads),
                    'settingsUrl' => absolute_route('account.preferences'),
                ],
                $this->unsubscribe->headers($userId),
            );
        }
        $this->db->update('users', ['digest_sent_at' => $now], ['id' => $userId]);
    }

    /**
     * New threads in the forums the member watches by e-mail (also through a
     * watched category, or a forum watched with its subforums), with a tag
     * they follow, or by a member they follow.
     *
     * @param list<int> $silent members whose threads are no news
     * @return list<array<string, scalar|null>> newest first
     */
    private function newThreads(int $userId, array $silent, int $since, PermissionSet $permissions): array
    {
        $ignored = array_keys($this->forumIgnores->all($userId));
        $sources = [
            't.node_id IN (?)' => array_values(array_diff($this->watches->emailedForumIds($userId), $ignored)),
            'EXISTS (SELECT 1 FROM thread_tags tt WHERE tt.thread_id = t.id AND tt.tag_id IN (?))' => $this->db->ints('SELECT tag_id FROM tag_watches WHERE user_id = ?', [$userId]),
            't.user_id IN (?)' => $this->db->ints('SELECT followed_user_id FROM member_follows WHERE user_id = ?', [$userId]),
        ];
        $threads = [];
        foreach ($sources as $condition => $ids) {
            if ($ids === []) {
                continue;
            }
            $rows = $this->db->select(
                "SELECT t.id, t.title, t.node_id, t.user_id, t.username, t.created_at, n.title AS forum
                 FROM threads t
                 INNER JOIN nodes n ON n.id = t.node_id
                 WHERE {$condition} AND t.state = 'visible' AND t.created_at > ? AND t.user_id NOT IN (?)" . ($ignored === [] ? '' : ' AND t.node_id NOT IN (?)') . '
                 ORDER BY t.created_at DESC LIMIT ' . self::MAX_ITEMS,
                $ignored === [] ? [$ids, $since, $silent] : [$ids, $since, $silent, $ignored],
            );
            foreach ($rows as $row) {
                if (self::readable($permissions, $row, $userId)) {
                    $threads[(int) $row['id']] = $row;
                }
            }
        }
        usort($threads, static fn (array $a, array $b): int => [(int) $b['created_at'], (int) $b['id']] <=> [(int) $a['created_at'], (int) $a['id']]);
        return array_slice($threads, 0, self::MAX_ITEMS);
    }
}
