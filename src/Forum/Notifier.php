<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Database\Connection;
use Inferno\Formatter\PlainText;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\LocaleNegotiator;
use Inferno\I18n\Translatable;
use Inferno\Notification\EmailUnsubscribe;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionSet;
use Inferno\Profile\FollowService;
use Inferno\Queue\Handlers\SendMail;
use Inferno\Queue\JobQueue;
use Inferno\Routing\Router;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\User\GroupMentions;
use Inferno\User\IgnoreService;
use Inferno\User\UserSummary;
use Inferno\View\Runtime;

/**
 * Fans out notifications for new posts: quotes, mentions, mentioned
 * groups, thread watchers, followers of the author, followers of the
 * thread's tags, then forum watchers. Every recipient gets at most one alert per post,
 * only if they can actually view the thread, and never about a member
 * they ignore. Runs after the response is sent.
 */
final class Notifier
{
    /** How many members one part of a large audience has. */
    private const int PART = 200;
    /** How much of a message its e-mails quote. */
    private const int EXCERPT = 400;

    /** @var array<int, PermissionSet> */
    private array $permissionCache = [];

    /** @var array{int, string}|null the post last quoted, and how it begins */
    private ?array $excerpt = null;

    public function __construct(
        private readonly AlertService $alerts,
        private readonly WatchService $watches,
        private readonly PermissionService $permissions,
        private readonly JobQueue $queue,
        private readonly EmailUnsubscribe $unsubscribe,
        private readonly TagService $tags,
        private readonly Connection $db,
        private readonly Router $router,
        private readonly LocaleNegotiator $locales,
        private readonly IgnoreService $ignores,
        private readonly NodeRepository $nodes,
        private readonly FollowService $follows,
        private readonly ForumIgnores $forumIgnores,
        private readonly GroupMentions $groupMentions,
        private readonly Settings $settings,
        private readonly ContentTranslations $translations,
    ) {
    }

    /**
     * Members and groups an edit newly mentions hear of it, like those
     * mentioned when the post was written; nobody hears twice of one post.
     *
     * @param list<int> $mentionedUserIds
     * @param list<int> $mentionedGroupIds groups the author may alert
     */
    public function mentionsAdded(Thread $thread, Post $post, UserSummary $author, array $mentionedUserIds, array $mentionedGroupIds): void
    {
        $data = ['title' => $thread->title, 'post_id' => $post->id, 'thread_id' => $thread->id];
        $groupMembers = $this->groupMentions->members($mentionedGroupIds);
        $recipients = $this->recipients([...$mentionedUserIds, ...array_keys($groupMembers)]);
        $told = array_fill_keys(array_map(intval(...), $this->db->column(
            "SELECT DISTINCT user_id FROM alerts WHERE content_type = 'post' AND content_id = ? AND alert_type IN (?)",
            [$post->id, [AlertType::Mention->value, AlertType::GroupMention->value, AlertType::Quote->value]],
        )), true);
        $handled = [$author->id => true] + $told + $this->ignores->whoIgnore($author->id, array_keys($recipients));
        foreach ($mentionedUserIds as $userId) {
            if (!isset($handled[$userId]) && $this->canView($recipients[$userId] ?? null, $thread)) {
                $this->alerts->send($userId, $author, AlertType::Mention, 'post', $post->id, $data);
                $handled[$userId] = true;
            }
        }
        $groups = [];
        foreach ($groupMembers as $userId => $groupId) {
            if (!isset($handled[$userId]) && $this->canView($recipients[$userId] ?? null, $thread)) {
                $groups[$groupId] ??= $this->groupMentions->find($groupId)->title ?? '';
                $this->alerts->send($userId, $author, AlertType::GroupMention, 'post', $post->id, $data + ['group' => $groups[$groupId], 'group_id' => $groupId]);
                $handled[$userId] = true;
            }
        }
    }

    /**
     * @param list<int> $mentionedUserIds
     * @param list<int> $quotedPostIds
     * @param list<int> $mentionedGroupIds the mentioned groups the author may alert
     */
    public function postCreated(Thread $thread, Post $post, UserSummary $author, array $mentionedUserIds, array $quotedPostIds, array $mentionedGroupIds = []): void
    {
        $data = ['title' => $thread->title, 'post_id' => $post->id, 'thread_id' => $thread->id];
        $isNewThread = $post->id === $thread->firstPostId;

        $quotedAuthors = $quotedPostIds === [] ? [] : array_map(intval(...), $this->db->column(
            'SELECT DISTINCT user_id FROM posts WHERE id IN (?) AND user_id > 0',
            [array_slice($quotedPostIds, 0, 25)],
        ));
        $watchers = $this->watches->watchers($thread->id);
        $forumWatchers = array_filter(
            $this->watches->nodeWatchers($thread->nodeId),
            static fn (array $watch): bool => $isNewThread || $watch['notify_on'] === 'message',
        );
        $tagFollowers = $isNewThread ? $this->tags->followersOfThread($thread->id) : [];
        $memberFollowers = $isNewThread ? array_fill_keys($this->follows->followersToNotify($author->id), true) : [];
        // Members who ignore the forum hear of what happens in it only through threads they watch
        // themselves: not through a category or forum above it, nor through members or tags they follow.
        $ignoringForum = $this->forumIgnores->whoIgnore($thread->nodeId, array_keys($memberFollowers + $tagFollowers + $forumWatchers));
        $forumWatchers = array_diff_key($forumWatchers, $ignoringForum);
        $memberFollowers = array_diff_key($memberFollowers, $ignoringForum);
        $tagFollowers = array_diff_key($tagFollowers, $ignoringForum);
        $groupMembers = $this->groupMentions->members($mentionedGroupIds);
        $recipients = $this->recipients([...$quotedAuthors, ...$mentionedUserIds, ...array_keys($groupMembers), ...array_keys($watchers), ...array_keys($forumWatchers), ...array_keys($tagFollowers), ...array_keys($memberFollowers)]);
        // Members who ignore the author hear nothing about this post.
        $handled = [$author->id => true] + $this->ignores->whoIgnore($author->id, array_keys($recipients));

        foreach ($quotedAuthors as $userId) {
            if (!isset($handled[$userId]) && $this->canView($recipients[$userId] ?? null, $thread)) {
                $this->alerts->send($userId, $author, AlertType::Quote, 'post', $post->id, $data);
                $handled[$userId] = true;
            }
        }
        foreach ($mentionedUserIds as $userId) {
            if (!isset($handled[$userId]) && $this->canView($recipients[$userId] ?? null, $thread)) {
                $this->alerts->send($userId, $author, AlertType::Mention, 'post', $post->id, $data);
                $handled[$userId] = true;
            }
        }
        // A member mentioned by name, and through a group as well, hears of it once.
        $groups = [];
        foreach ($groupMembers as $userId => $groupId) {
            if (!isset($handled[$userId]) && $this->canView($recipients[$userId] ?? null, $thread)) {
                $groups[$groupId] ??= $this->groupMentions->find($groupId)->title ?? '';
                $this->alerts->send($userId, $author, AlertType::GroupMention, 'post', $post->id, $data + ['group' => $groups[$groupId], 'group_id' => $groupId]);
                $handled[$userId] = true;
            }
        }
        foreach ($watchers as $userId => $wantsEmail) {
            if (isset($handled[$userId]) || !$this->canView($recipients[$userId] ?? null, $thread)) {
                continue;
            }
            $handled[$userId] = true;
            // One "new replies" alert per thread until the member looks at it, naming the latest
            // replier and counting the others; one e-mail until the member has read the thread.
            $this->alerts->sendGrouped($userId, $author, AlertType::Reply, 'thread', $thread->id, $data, keep: ['post_id']);
            if ($wantsEmail && $this->emailDue($userId, $thread) && $this->email($recipients[$userId], $thread, $post, $author)) {
                $this->db->update('thread_watches', ['emailed_at' => $post->createdAt], ['user_id' => $userId, 'thread_id' => $thread->id]);
            }
        }
        // Kept for others, who read it in their languages.
        $node = $forumWatchers === [] && $memberFollowers === [] ? null : $this->nodes->find($thread->nodeId);
        $forum = $node === null ? [] : ['forum' => $this->title($node), 'forum_id' => $node->id];
        // Followers of the author, then of the thread's tags, hear about a new thread once; forum watchers get the forum's alert.
        foreach (array_keys(array_diff_key($memberFollowers, $handled, $forumWatchers)) as $userId) {
            if ($this->canView($recipients[$userId] ?? null, $thread)) {
                $this->alerts->send($userId, $author, AlertType::FollowedThread, 'thread', $thread->id, $data + $forum);
                $handled[$userId] = true;
            }
        }
        foreach (array_diff_key($tagFollowers, $handled, $forumWatchers) as $userId => $tag) {
            if ($this->canView($recipients[$userId] ?? null, $thread)) {
                $this->alerts->send($userId, $author, AlertType::TagThread, 'thread', $thread->id, $data + ['tag' => $tag]);
                $handled[$userId] = true;
            }
        }
        foreach ($forumWatchers as $userId => $watch) {
            if (isset($handled[$userId]) || !$this->canView($recipients[$userId] ?? null, $thread)) {
                continue;
            }
            $handled[$userId] = true;
            if ($isNewThread) {
                $this->alerts->send($userId, $author, AlertType::ForumThread, 'thread', $thread->id, $data + $forum);
                $sendMail = true;
            } else {
                // Replies join the thread's unread "new replies" alert; only a new alert may come with an e-mail.
                $sendMail = !$this->alerts->sendGrouped($userId, $author, AlertType::Reply, 'thread', $thread->id, $data, keep: ['post_id']);
            }
            // One e-mail per watched forum or category until the member has been back there.
            $watched = $this->nodes->find($watch['node_id']);
            if ($sendMail && $watch['email'] && $watch['email_due'] && $watched !== null
                && $this->email($recipients[$userId], $thread, $post, $author, $watched)) {
                $this->watches->markNodeEmailed($userId, $watched->id);
            }
        }
    }

    /**
     * The team gave a suggestion a new status: its author and everyone who
     * supports or watches it hear of it, unless it has changed again since.
     * Works through them in parts, by member id.
     *
     * @param int $afterId the last member of the part before
     * @return int|null the last member of this part, or null when nobody is left
     */
    public function suggestionAnswered(int $threadId, SuggestionStatus $status, int $actorId, int $afterId): ?int
    {
        $row = $this->db->first('SELECT * FROM threads WHERE id = ?', [$threadId]);
        $thread = $row === null ? null : Thread::fromRow($row);
        if ($thread === null || !$thread->isSuggestion() || $thread->suggestionStatus !== $status) {
            return null;
        }
        $audience = $this->db->ints(
            'SELECT user_id FROM (
                 SELECT user_id FROM thread_votes WHERE thread_id = ?
                 UNION SELECT user_id FROM thread_watches WHERE thread_id = ?
                 UNION SELECT user_id FROM threads WHERE id = ?
             ) audience WHERE user_id > ? ORDER BY user_id LIMIT ' . self::PART,
            [$threadId, $threadId, $threadId, max(0, $afterId)],
        );
        $data = ['title' => $thread->title, 'status' => $status->value];
        foreach ($this->recipients($audience) as $userId => $user) {
            if ($userId === $actorId || !$this->canView($user, $thread)) {
                continue;
            }
            // A status they have not heard of yet is out of date: this one takes its place.
            $unseen = $this->alerts->unviewed($userId, AlertType::SuggestionStatus, 'thread', $threadId);
            if ($unseen !== null) {
                $this->alerts->rewrite($unseen, 0, '', $data, touch: true);
            } else {
                $this->alerts->send($userId, null, AlertType::SuggestionStatus, 'thread', $threadId, $data);
            }
        }
        return count($audience) === self::PART ? $audience[self::PART - 1] : null;
    }

    /**
     * @param list<int> $userIds
     * @return array<int, array<string, scalar|null>>
     */
    private function recipients(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)));
        if ($userIds === []) {
            return [];
        }
        $recipients = [];
        foreach ($this->db->select(
            'SELECT id, username, email, email_verified_at, email_unreachable_at, state, is_banned, permission_combination_id, email_on_watch, locale, email_frequency FROM users WHERE id IN (?)',
            [$userIds],
        ) as $row) {
            $recipients[(int) $row['id']] = $row;
        }
        return $recipients;
    }

    /**
     * @param array<string, scalar|null>|null $user
     */
    private function canView(?array $user, Thread $thread): bool
    {
        if ($user === null || $user['state'] !== 'valid' || (bool) $user['is_banned'] || !$thread->isVisible()) {
            return false;
        }
        $combination = (int) $user['permission_combination_id'];
        $set = $this->permissionCache[$combination] ??= $this->permissions->load($combination);
        return $set->has(Permission::ViewNode, $thread->nodeId) && $set->has(Permission::ViewThreads, $thread->nodeId)
            && ($set->has(Permission::ViewOthersThreads, $thread->nodeId) || (int) $user['id'] === $thread->userId);
    }

    /**
     * Whether a watched thread may e-mail the member again: not yet, or not
     * since they last read it (after a month, in any case).
     */
    private function emailDue(int $userId, Thread $thread): bool
    {
        $row = $this->db->first(
            'SELECT w.emailed_at, r.read_at FROM thread_watches w
             LEFT JOIN thread_reads r ON r.user_id = w.user_id AND r.thread_id = w.thread_id
             WHERE w.user_id = ? AND w.thread_id = ?',
            [$userId, $thread->id],
        );
        $emailedAt = (int) ($row['emailed_at'] ?? 0);
        return $emailedAt === 0 || (int) ($row['read_at'] ?? 0) >= $emailedAt || $emailedAt < $thread->lastPostAt - 30 * 86_400;
    }

    /**
     * A reply notification for someone watching the thread, or with
     * $watched for someone watching its forum, or a category or forum above
     * it: of a new thread, or of a reply when they watch for every message.
     *
     * @param array<string, scalar|null> $user
     * @return bool whether an e-mail was queued
     */
    private function email(array $user, Thread $thread, Post $post, UserSummary $author, ?Node $watched = null): bool
    {
        // Members who chose summaries (or no e-mail) get them from the digest instead.
        if (($user['email_frequency'] ?? 'instant') !== 'instant') {
            return false;
        }
        // A changed address that is not confirmed yet gets nothing: it may not be the member's.
        // Nor does one that e-mails come back from.
        if ((int) ($user['email_verified_at'] ?? 0) === 0 || (int) ($user['email_unreachable_at'] ?? 0) > 0) {
            return false;
        }
        $newThread = $watched !== null && $post->id === $thread->firstPostId;
        // Sent from the queue, written in the recipient's language rather than the poster's.
        $locale = $this->locales->forMember((string) $user['locale']);
        $node = $watched === null ? null : $this->nodes->find($thread->nodeId);
        $forum = $node === null ? '' : $this->title($node, $locale);
        SendMail::queue(
            $this->queue,
            (string) $user['email'],
            (string) $user['username'],
            $locale,
            $newThread ? 'emails.forum_thread_subject' : 'emails.thread_reply_subject',
            $newThread ? ['title' => $thread->title, 'forum' => $forum] : ['title' => $thread->title],
            $newThread ? 'forum_thread' : 'thread_reply',
            [
                'recipient' => (string) $user['username'],
                'author' => $author->username,
                'title' => $thread->title,
                'forum' => $forum,
                'excerpt' => $this->excerpt($post),
                'watched' => $watched === null ? null : $this->title($watched, $locale),
                'url' => Runtime::address()->origin . $this->router->url('post', ['id' => $post->id]),
                'unwatchUrl' => Runtime::address()->origin . ($watched === null
                    ? $this->router->url('thread', ['id' => $thread->id, 'slug' => $thread->slug()])
                    : $this->router->url('forum', ['id' => $watched->id, 'slug' => $watched->slug])),
                'settingsUrl' => Runtime::address()->origin . $this->router->url('account.preferences'),
            ],
            $this->unsubscribe->headers((int) $user['id']),
        );
        return true;
    }

    /** A forum's title in a language, or as the administrators wrote it. */
    private function title(Node $node, ?string $locale = null): string
    {
        $original = $this->translations->stored(Translatable::Forum, $node->id, 'title', $node->title);
        return $locale === null ? $original : $this->translations->text(Translatable::Forum, $node->id, 'title', $original, $locale);
    }

    /** How a post begins, for the e-mails about it: its own words, without quotes and spoilers. */
    private function excerpt(Post $post): string
    {
        if (!$this->settings->bool(Setting::MailExcerpts)) {
            return '';
        }
        // One post may be worth many e-mails.
        if ($this->excerpt === null || $this->excerpt[0] !== $post->id) {
            $this->excerpt = [$post->id, Str::limit(Str::squish(PlainText::forExcerpt($post->messageHtml)), self::EXCERPT, '…')];
        }
        return $this->excerpt[1];
    }
}
