<?php

declare(strict_types=1);

namespace Inferno\Notification;

use Inferno\Conversation\ConversationService;
use Inferno\Database\Connection;
use Inferno\Forum\ForumIgnores;
use Inferno\Forum\LanguageSections;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\PopularThreads;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\LocaleNegotiator;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;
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
 * One e-mail to members who have been away for a while, about what waits for
 * them (alerts, conversations) and what the board talked about meanwhile.
 *
 * Only those who asked for it in their preferences get it, once for each time
 * they are away, and never for an absence that began long before the board
 * looked for it: switching this on writes to nobody who left years ago.
 */
final class MissedMail
{
    /** Members away for longer than this many days past the setting are left alone. */
    private const int WINDOW_DAYS = 30;
    private const int MAX_THREADS = 6;
    /** Popular threads looked at for all members, before permissions are considered. */
    private const int CANDIDATES = 200;

    /** @var array<int, PermissionSet> */
    private array $permissionSets = [];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly JobQueue $queue,
        private readonly Settings $settings,
        private readonly PermissionService $permissions,
        private readonly LocaleNegotiator $locales,
        private readonly EmailUnsubscribe $unsubscribe,
        private readonly PopularThreads $popular,
        private readonly ConversationService $conversations,
        private readonly IgnoreService $ignores,
        private readonly ForumIgnores $forumIgnores,
        private readonly NodeRepository $nodes,
        private readonly LanguageSections $languages,
        private readonly ContentTranslations $translations,
    ) {
    }

    /** Writes to the members it is time for; returns how many were written to. */
    public function run(int $limit = 500): int
    {
        $days = $this->settings->int(Setting::MissedMailDays);
        if ($days === 0) {
            return 0;
        }
        $now = $this->clock->timestamp();
        $members = $this->db->select(
            "SELECT id, username, email, locale, forum_languages, last_activity_at, alerts_unread, permission_combination_id FROM users
             WHERE missed_email = 1 AND last_activity_at <= ? AND last_activity_at > ? AND missed_sent_at <= last_activity_at
               AND state = 'valid' AND is_banned = 0 AND email_verified_at > 0 AND email_unreachable_at = 0
             ORDER BY last_activity_at, id LIMIT " . max(1, $limit),
            [$now - $days * 86_400, $now - ($days + self::WINDOW_DAYS) * 86_400],
        );
        if ($members === []) {
            return 0;
        }
        $threads = $this->threads($days);
        $sent = 0;
        foreach ($members as $member) {
            $sent += $this->write($member, $threads, $now) ? 1 : 0;
            // Also if there was nothing to tell: they are not looked at again until they have been back.
            $this->db->update('users', ['missed_sent_at' => $now], ['id' => (int) $member['id']]);
        }
        return $sent;
    }

    /**
     * What the board talked about lately, most popular first.
     *
     * @return list<array<string, scalar|null>>
     */
    private function threads(int $days): array
    {
        $ranking = array_slice($this->popular->ranking($days < 14 ? 'week' : 'month'), 0, self::CANDIDATES, true);
        if ($ranking === []) {
            return [];
        }
        $found = $this->db->keyed(
            "SELECT t.id, t.title, t.node_id, t.user_id, t.username, t.reply_count, t.last_post_at, n.title AS forum
             FROM threads t INNER JOIN nodes n ON n.id = t.node_id WHERE t.id IN (?) AND t.state = 'visible'",
            [array_keys($ranking)],
        );
        return array_values(array_filter(array_map(static fn (int $id): ?array => $found[$id] ?? null, array_keys($ranking))));
    }

    /**
     * @param array<string, scalar|null> $member
     * @param list<array<string, scalar|null>> $threads
     */
    private function write(array $member, array $threads, int $now): bool
    {
        $userId = (int) $member['id'];
        $locale = $this->locales->forMember((string) $member['locale']);
        $alerts = (int) $member['alerts_unread'];
        $conversations = $this->conversations->unreadCount($userId);
        $threads = $this->pick($member, $threads, $locale);
        if ($alerts === 0 && $conversations === 0 && $threads === []) {
            return false;
        }
        SendMail::queue(
            $this->queue,
            (string) $member['email'],
            (string) $member['username'],
            $locale,
            'emails.missed_subject',
            ['board' => $this->settings->string(Setting::BoardTitle)],
            'missed',
            [
                'recipient' => (string) $member['username'],
                'days' => intdiv($now - (int) $member['last_activity_at'], 86_400),
                'alerts' => $alerts,
                'conversations' => $conversations,
                'threads' => array_map(fn (array $row): array => [
                    'title' => (string) $row['title'],
                    'url' => absolute_route('thread', ['id' => (int) $row['id'], 'slug' => Str::slug((string) $row['title'])]),
                    'forum' => $this->translations->text(Translatable::Forum, (int) $row['node_id'], 'title', (string) $row['forum'], $locale),
                    'author' => (string) $row['username'],
                    'replies' => (int) $row['reply_count'],
                ], $threads),
                'stopUrl' => absolute_route('email.unsubscribe', ['token' => $this->unsubscribe->token($userId)], ['list' => EmailUnsubscribe::MISSED]),
            ],
            $this->unsubscribe->headers($userId, EmailUnsubscribe::MISSED),
        );
        return true;
    }

    /**
     * The threads that are news to the member: somebody wrote in them since
     * they were last here, and they may read them and want to.
     *
     * @param array<string, scalar|null> $member
     * @param list<array<string, scalar|null>> $threads
     * @return list<array<string, scalar|null>>
     */
    private function pick(array $member, array $threads, string $locale): array
    {
        $userId = (int) $member['id'];
        $combination = (int) $member['permission_combination_id'];
        $permissions = $this->permissionSets[$combination] ??= $this->permissions->load($combination);
        $ignoredMembers = array_fill_keys($this->ignores->ignoredIds($userId), true);
        $ignoredForums = $this->forumIgnores->all($userId);
        $languages = $member['forum_languages'] !== null
            ? explode(',', (string) $member['forum_languages'])
            : $this->languages->goingWith($locale, $this->nodes->tree());
        $picked = [];
        foreach ($threads as $row) {
            $forumId = (int) $row['node_id'];
            $language = $this->languages->of($forumId);
            if ((int) $row['last_post_at'] > (int) $member['last_activity_at']
                && !isset($ignoredForums[$forumId]) && !isset($ignoredMembers[(int) $row['user_id']])
                && ($language === '' || in_array($language, $languages, true))
                && DigestService::readable($permissions, $row, $userId)) {
                $picked[] = $row;
                if (count($picked) === self::MAX_THREADS) {
                    break;
                }
            }
        }
        return $picked;
    }
}
