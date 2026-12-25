<?php

declare(strict_types=1);

namespace Inferno\Privacy;

use Inferno\Attachment\AttachmentService;
use Inferno\Conversation\ConversationService;
use Inferno\Database\Connection;
use Inferno\Forum\ContentState;
use Inferno\Forum\ExpertService;
use Inferno\Forum\HelpfulVoteService;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\QuestionService;
use Inferno\Forum\SuggestionService;
use Inferno\Forum\ThreadMaintenance;
use Inferno\Forum\ThreadRepository;
use Inferno\Kernel\Clock;
use Inferno\Moderation\ContentPurger;
use Inferno\Reaction\ReactionService;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\User\AvatarService;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\User\UserState;
use Inferno\View\Runtime;
use Inferno\Webhook\ContentChanges;
use Inferno\Webhook\WebhookService;

/**
 * Deletes member accounts: on the member's request once the grace period
 * has passed, or straight away by an administrator.
 *
 * The account and its personal records go: e-mail address, password,
 * sessions, API keys, login history, IP addresses, reads, watches, bookmarks, ignores,
 * alerts, drafts, poll vote records, warnings and bans; reactions the member
 * and helpful votes the member gave are withdrawn and the counts recounted. What the member wrote either
 * stays, shown as written by "Deleted member", or is removed, as the board's
 * setting says. Opening posts of threads that others replied to, and
 * private conversations, always stay (without the name), so that what
 * others wrote keeps its context.
 */
final readonly class AccountEraser
{
    public const string REMOVE_CONTENT = 'remove';

    /**
     * Tables whose rows about the member (by user_id) go with the account.
     * Every other table with a user_id is handled on its own below; a test
     * makes sure no table is forgotten.
     */
    public const array DELETED_WITH_ACCOUNT = [
        'conversation_folders',
        'sessions', 'remember_tokens', 'user_tokens', 'totp_recovery_codes', 'login_log', 'mail_log', 'user_group_members',
        'notice_dismissals', 'node_reads', 'thread_reads', 'thread_watches', 'node_watches', 'node_ignores', 'bookmarks',
        'drafts', 'alerts', 'poll_votes', 'warnings', 'bans', 'posting_holds', 'visitor_activity', 'legal_acceptances', 'node_rule_acceptances', 'passkeys', 'user_identities', 'tag_watches', 'push_subscriptions', 'user_trophies', 'user_promotions',
        // Former names go too: nobody else's mention of them should still lead anywhere.
        'known_browsers', 'username_changes', 'thread_reply_bans',
        // What staff noted about the member goes with the account.
        'member_notes', 'staff_alert_state',
        'user_field_values',
        // Threads waiting to be published as the member: their uploads go below.
        'scheduled_threads',
        // Texts written before signing in that were never posted.
        'early_posts',
        'registration_requests',
        // Requests to join groups, invitations and answers, and the groups they led.
        'group_requests', 'group_leaders',
        // By whose invitation they came to the board.
        'invited_members',
        // Keys acting as the member, whoever made them.
        'api_keys',
    ];

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Settings $settings,
        private UserRepository $users,
        private ThreadRepository $threads,
        private NodeRepository $nodes,
        private ThreadMaintenance $maintenance,
        private ContentPurger $purger,
        private QuestionService $questions,
        private ReactionService $reactions,
        private ConversationService $conversations,
        private AvatarService $avatars,
        private AttachmentService $attachments,
        private HelpfulVoteService $votes,
        private SuggestionService $suggestions,
        private ExpertService $experts,
        private ContentChanges $changes,
        private WebhookService $webhooks,
    ) {
    }

    /** Why the account cannot be deleted, or null. */
    public function refusal(User $user): ?string
    {
        // Staff first lose their rights, so a board can never lose its last administrator this way.
        return $user->isStaff ? Runtime::translator()->get('privacy.refused_staff') : null;
    }

    /** When a requested deletion happens (0: not requested). */
    public function dueAt(User $user): int
    {
        return $user->deletionRequestedAt === 0 ? 0 : $user->deletionRequestedAt + $this->settings->int(Setting::AccountDeletionDays) * 86_400;
    }

    /**
     * Records the member's request and returns when the account will be
     * deleted, or 0 if it was deleted right away (no grace period).
     */
    public function request(User $user): int
    {
        if ($this->refusal($user) !== null) {
            throw new \LogicException('Staff accounts cannot be deleted.');
        }
        $days = $this->settings->int(Setting::AccountDeletionDays);
        if ($days === 0) {
            $this->erase($user);
            return 0;
        }
        $requestedAt = $user->deletionRequestedAt;
        if ($requestedAt === 0) {
            $requestedAt = $this->clock->timestamp();
            $this->users->update($user->id, ['deletion_requested_at' => $requestedAt]);
        }
        return $requestedAt + $days * 86_400;
    }

    public function cancel(User $user): void
    {
        $this->users->update($user->id, ['deletion_requested_at' => 0]);
    }

    /** Deletes the accounts whose grace period has passed (run by cron). */
    public function eraseDue(): int
    {
        $cutoff = $this->clock->timestamp() - $this->settings->int(Setting::AccountDeletionDays) * 86_400;
        $count = 0;
        foreach (array_map(intval(...), $this->db->column('SELECT id FROM users WHERE deletion_requested_at > 0 AND deletion_requested_at <= ?', [$cutoff])) as $id) {
            $user = $this->users->find($id);
            // An account that became staff meanwhile is kept; the request stays visible to it.
            if ($user !== null && $this->refusal($user) === null) {
                $this->erase($user);
                $count++;
            }
        }
        return $count;
    }

    /**
     * Accounts that never confirmed their e-mail address within the days the
     * board gives them, and never posted (0 days: kept).
     */
    public function eraseUnconfirmed(): int
    {
        $days = $this->settings->int(Setting::UnconfirmedAccountDays);
        if ($days === 0) {
            return 0;
        }
        $count = 0;
        $ids = $this->db->ints(
            'SELECT id FROM users WHERE state = ? AND created_at <= ? AND message_count = 0 AND is_staff = ?',
            [UserState::EmailPending->value, $this->clock->timestamp() - $days * 86_400, false],
        );
        foreach ($ids as $id) {
            $user = $this->users->find($id);
            if ($user !== null && $user->state === UserState::EmailPending && $this->refusal($user) === null) {
                $this->erase($user);
                $count++;
            }
        }
        return $count;
    }

    /**
     * @param bool|null $removeContent whether their posts go too; null for what the board's setting says
     */
    public function erase(User $user, ?bool $removeContent = null): void
    {
        $name = $this->placeholderName();
        $remove = $removeContent ?? $this->settings->string(Setting::DeletedMemberContent) === self::REMOVE_CONTENT;
        $id = $user->id;

        $this->db->transaction(function (Connection $db) use ($user, $id, $name, $remove): void {
            if ($user->state === UserState::EmailPending) {
                // The address was never confirmed, a typing mistake perhaps: the invitation they used is good for someone again.
                $db->execute('UPDATE invitations SET uses = uses - 1 WHERE uses > 0 AND id IN (SELECT invitation_id FROM invited_members WHERE user_id = ?)', [$id]);
            }
            if ($remove) {
                $this->removeContent($id);
            }
            $this->leaveConversations($id);
            $this->withdrawReactions($id);
            // Votes the member gave are withdrawn like reactions; their standing as an expert goes.
            $this->votes->withdrawAll($id);
            $this->suggestions->withdrawAll($id);
            $this->experts->forget($id);
            $this->removeProfilePosts($id, $name, $remove);
            $this->anonymize($id, $name);

            foreach (self::DELETED_WITH_ACCOUNT as $table) {
                $db->delete($table, ['user_id' => $id]);
            }
            $db->execute('DELETE FROM user_ignores WHERE user_id = ? OR ignored_user_id = ?', [$id, $id]);
            $db->execute('DELETE FROM member_follows WHERE user_id = ? OR followed_user_id = ?', [$id, $id]);
            // Uploads that never became part of a message.
            foreach ($db->column('SELECT id FROM attachments WHERE user_id = ? AND content_id = 0', [$id]) as $attachmentId) {
                $attachment = $this->attachments->find((int) $attachmentId);
                if ($attachment !== null) {
                    $this->attachments->delete($attachment);
                }
            }
            $db->execute('UPDATE attachments SET user_id = 0 WHERE user_id = ?', [$id]);
            $db->delete('users', ['id' => $id]);
        });
        $this->avatars->delete($user);
        $this->nodes->forget();
        if ($user->state === UserState::Valid) {
            $this->webhooks->memberDeleted($id);
        }
    }

    /**
     * Removes the member's posts. Threads they started go too, unless others
     * posted in them: then the opening post stays, without the name.
     */
    private function removeContent(int $userId): void
    {
        $touchedThreads = [];
        foreach (array_map(intval(...), $this->db->column('SELECT id FROM threads WHERE user_id = ?', [$userId])) as $threadId) {
            $others = (int) $this->db->scalar('SELECT COUNT(*) FROM posts WHERE thread_id = ? AND user_id <> ?', [$threadId, $userId]);
            $thread = $this->threads->find($threadId);
            if ($others === 0 && $thread !== null) {
                $this->changes->thread($thread);
                $this->purger->purgeThread($thread);
            }
        }
        $posts = $this->db->select(
            'SELECT p.id, p.thread_id, p.state FROM posts p INNER JOIN threads t ON t.id = p.thread_id WHERE p.user_id = ? AND t.first_post_id <> p.id',
            [$userId],
        );
        foreach ($posts as $row) {
            $thread = $this->threads->find((int) $row['thread_id']);
            if ($thread !== null) {
                $this->questions->beforePostRemoved($thread, (int) $row['id']);
                $this->changes->postsRemoved($thread, $row['state'] === ContentState::Visible->value ? [(int) $row['id']] : []);
            }
            $touchedThreads[(int) $row['thread_id']] = true;
        }
        $this->purger->purgePosts(array_map(static fn (array $row): int => (int) $row['id'], $posts));

        $nodeIds = [];
        foreach (array_keys($touchedThreads) as $threadId) {
            $thread = $this->threads->find($threadId);
            if ($thread === null) {
                continue;
            }
            // The opening post is never removed here, so every thread keeps a visible start.
            $this->maintenance->rebuildPositions($threadId);
            $this->maintenance->rebuildCounters($threadId);
            $nodeIds[$thread->nodeId] = true;
        }
        foreach (array_keys($nodeIds) as $nodeId) {
            $this->nodes->rebuildCounters($nodeId);
        }
    }

    /** The member leaves every conversation; one nobody is left in is deleted. */
    private function leaveConversations(int $userId): void
    {
        foreach (array_map(intval(...), $this->db->column('SELECT conversation_id FROM conversation_participants WHERE user_id = ?', [$userId])) as $conversationId) {
            $conversation = $this->conversations->find($conversationId, $userId);
            if ($conversation !== null) {
                $this->conversations->leave($conversation, $userId, true);
            }
        }
        $this->db->delete('conversation_participants', ['user_id' => $userId]);
    }

    /** Reactions the member gave are withdrawn; each post's counts and its author's score follow. */
    private function withdrawReactions(int $userId): void
    {
        $postIds = array_map(intval(...), $this->db->column('SELECT post_id FROM post_reactions WHERE user_id = ?', [$userId]));
        $this->db->delete('post_reactions', ['user_id' => $userId]);
        foreach ($postIds as $postId) {
            $this->reactions->refreshPost($postId);
        }
    }

    /**
     * The member's profile goes with the account, together with what others
     * wrote on it. What they wrote on other profiles stays, without the
     * name, unless the board removes a deleted member's content.
     */
    private function removeProfilePosts(int $userId, string $name, bool $remove): void
    {
        $onProfile = array_map(intval(...), $this->db->column('SELECT id FROM profile_posts WHERE profile_user_id = ?', [$userId]));
        $written = $remove
            ? array_map(intval(...), $this->db->column('SELECT id FROM profile_posts WHERE user_id = ? AND profile_user_id <> ?', [$userId, $userId]))
            : [];
        foreach (array_chunk($onProfile, 500) as $chunk) {
            // Reports about these posts are titled with the profile's name.
            $this->db->execute("UPDATE reports SET content_title = ? WHERE content_type = 'profile_post' AND content_id IN (?)", [$name, $chunk]);
        }
        foreach (array_chunk([...$onProfile, ...$written], 500) as $chunk) {
            $this->db->execute("DELETE FROM alerts WHERE content_type = 'profile_post' AND content_id IN (?)", [$chunk]);
            $this->db->execute('DELETE FROM profile_posts WHERE id IN (?)', [$chunk]);
        }
    }

    /** What stays is shown as written by "Deleted member", without links or addresses. */
    private function anonymize(int $userId, string $name): void
    {
        foreach ([
            'UPDATE posts SET user_id = 0, username = ?, ip = ? WHERE user_id = ?' => [$name, '', $userId],
            'UPDATE posts SET last_edit_user_id = 0 WHERE last_edit_user_id = ?' => [$userId],
            'UPDATE threads SET user_id = 0, username = ? WHERE user_id = ?' => [$name, $userId],
            'UPDATE threads SET last_post_user_id = 0, last_post_username = ? WHERE last_post_user_id = ?' => [$name, $userId],
            'UPDATE nodes SET last_post_user_id = 0, last_post_username = ? WHERE last_post_user_id = ?' => [$name, $userId],
            'UPDATE conversation_messages SET user_id = 0, username = ?, ip = ? WHERE user_id = ?' => [$name, '', $userId],
            'UPDATE profile_posts SET user_id = 0, username = ?, ip = ? WHERE user_id = ?' => [$name, '', $userId],
            'UPDATE profile_posts SET deleted_by_user_id = 0 WHERE deleted_by_user_id = ?' => [$userId],
            'UPDATE conversations SET starter_user_id = 0, starter_username = ? WHERE starter_user_id = ?' => [$name, $userId],
            'UPDATE conversations SET last_message_user_id = 0, last_message_username = ? WHERE last_message_user_id = ?' => [$name, $userId],
            'UPDATE post_revisions SET user_id = 0, username = ? WHERE user_id = ?' => [$name, $userId],
            'UPDATE thread_tags SET user_id = 0 WHERE user_id = ?' => [$userId],
            'UPDATE page_revisions SET user_id = 0 WHERE user_id = ?' => [$userId],
            'UPDATE page_translations SET updated_by_user_id = 0 WHERE updated_by_user_id = ?' => [$userId],
            'UPDATE phrase_overrides SET updated_by_user_id = 0 WHERE updated_by_user_id = ?' => [$userId],
            'UPDATE post_reactions SET post_user_id = 0 WHERE post_user_id = ?' => [$userId],
            'UPDATE search_index SET user_id = 0 WHERE user_id = ?' => [$userId],
            'UPDATE alerts SET actor_id = 0, actor_name = ? WHERE actor_id = ?' => [$name, $userId],
            // Reports about the member themselves carry their name, and what their profile said then.
            "UPDATE reports SET content_title = ? WHERE content_type = 'user' AND content_id = ?" => [$name, $userId],
            "UPDATE report_comments SET snapshot = NULL WHERE report_id IN (SELECT id FROM reports WHERE content_type = 'user' AND content_id = ?)" => [$userId],
            // The copies reports kept of what the member wrote.
            'UPDATE report_comments SET snapshot = NULL WHERE report_id IN (SELECT id FROM reports WHERE content_user_id = ?)' => [$userId],
            'UPDATE reports SET content_user_id = 0, content_username = ? WHERE content_user_id = ?' => [$name, $userId],
            'UPDATE reports SET assigned_user_id = 0 WHERE assigned_user_id = ?' => [$userId],
            'UPDATE reports SET resolved_by_user_id = 0 WHERE resolved_by_user_id = ?' => [$userId],
            'UPDATE report_comments SET user_id = 0, username = ? WHERE user_id = ?' => [$name, $userId],
            'UPDATE report_comments SET assigned_user_id = 0, assigned_username = ? WHERE assigned_user_id = ?' => [$name, $userId],
            'UPDATE member_notes SET author_user_id = 0, author_username = ? WHERE author_user_id = ?' => [$name, $userId],
            // What the member wrote to the team goes; what they did as part of the team stays without the name.
            'DELETE FROM contact_entries WHERE message_id IN (SELECT id FROM contact_messages WHERE user_id = ?)' => [$userId],
            'DELETE FROM contact_messages WHERE user_id = ?' => [$userId],
            'UPDATE contact_messages SET assigned_user_id = 0 WHERE assigned_user_id = ?' => [$userId],
            'UPDATE contact_messages SET closed_by_user_id = 0 WHERE closed_by_user_id = ?' => [$userId],
            'UPDATE contact_entries SET user_id = 0, username = ? WHERE user_id = ?' => [$name, $userId],
            'UPDATE contact_entries SET assigned_user_id = 0, assigned_username = ? WHERE assigned_user_id = ?' => [$name, $userId],
            // Entries about the account itself carry its name, and reasons that may name it too (bans, warnings, spam clean-ups).
            "UPDATE moderation_log SET content_title = ?, details = NULL WHERE content_type = 'user' AND content_id = ?" => [$name, $userId],
            // Reply bans name the member they kept out.
            "UPDATE moderation_log SET details = NULL WHERE content_user_id = ? AND action IN ('thread_reply_ban', 'thread_reply_unban', 'member_warn', 'warning_withdraw')" => [$userId],
            'UPDATE moderation_log SET content_user_id = 0 WHERE content_user_id = ?' => [$userId],
            'UPDATE moderation_log SET user_id = 0, username = ?, ip = ? WHERE user_id = ?' => [$name, '', $userId],
            'UPDATE admin_log SET user_id = 0, ip = ? WHERE user_id = ?' => ['', $userId],
            // A batch change they started stays on record without them; one still running stops (nobody's rights to run it with).
            'UPDATE batch_jobs SET user_id = 0, username = ?, ip = ? WHERE user_id = ?' => [$name, '', $userId],
            // Somebody else has to start the threads for the website; it asks for one.
            'UPDATE websites SET user_id = 0 WHERE user_id = ?' => [$userId],
            // A block on registering stays in force; it just no longer says whose address it was, or who set it.
            'UPDATE registration_blocks SET user_id = 0 WHERE user_id = ?' => [$userId],
            'UPDATE registration_blocks SET created_by_user_id = 0 WHERE created_by_user_id = ?' => [$userId],
            'UPDATE group_requests SET actor_user_id = 0 WHERE actor_user_id = ?' => [$userId],
            // Nobody is left to vouch for their invitations; links they made for the board keep working.
            'DELETE FROM invitations WHERE created_by_user_id = ? AND for_board = ?' => [$userId, false],
            'UPDATE invitations SET created_by_user_id = 0 WHERE created_by_user_id = ?' => [$userId],
            'UPDATE invited_members SET inviter_user_id = 0 WHERE inviter_user_id = ?' => [$userId],
            // What administrators changed on this account: its old names, addresses and groups go with it.
            'UPDATE admin_log SET target_label = ?, details = NULL, changes = NULL WHERE target_type = ? AND target_id = ?' => [$name, 'user', $userId],
            'UPDATE deletion_log SET user_id = 0, username = ? WHERE user_id = ?' => [$name, $userId],
            // Notes under posts the member was warned for go with their warnings.
            'UPDATE posts SET warning_note = ? WHERE id IN (SELECT post_id FROM warnings WHERE user_id = ? AND post_id > 0)' => ['', $userId],
            'UPDATE warnings SET warned_by_user_id = 0, warned_by_username = ? WHERE warned_by_user_id = ?' => [$name, $userId],
            'UPDATE warnings SET withdrawn_by_user_id = 0, withdrawn_by_username = ? WHERE withdrawn_by_user_id = ?' => [$name, $userId],
            'UPDATE posting_holds SET created_by_user_id = 0 WHERE created_by_user_id = ?' => [$userId],
            'UPDATE bans SET banned_by_user_id = 0 WHERE banned_by_user_id = ?' => [$userId],
            'UPDATE username_changes SET changed_by_user_id = 0 WHERE changed_by_user_id = ?' => [$userId],
            'UPDATE thread_reply_bans SET banned_by_user_id = 0 WHERE banned_by_user_id = ?' => [$userId],
            'UPDATE thread_events SET user_id = 0 WHERE user_id = ?' => [$userId],
            'UPDATE featured_threads SET featured_by_user_id = 0 WHERE featured_by_user_id = ?' => [$userId],
            // Their own saved replies go; those shared with the team stay, without them.
            'DELETE FROM saved_replies WHERE user_id = ? AND is_shared = ?' => [$userId, false],
            'UPDATE saved_replies SET user_id = 0 WHERE user_id = ?' => [$userId],
            // Planned changes would be carried out with this account's rights, which end now.
            'DELETE FROM thread_schedules WHERE created_by_user_id = ?' => [$userId],
        ] as $sql => $params) {
            $this->db->execute($sql, $params);
        }
    }

    /** "Deleted member" in the board's language, stored with the content that stays. */
    private function placeholderName(): string
    {
        $translator = Runtime::translator();
        $previous = $translator->locale();
        $translator->setLocale($this->settings->string(Setting::DefaultLocale));
        try {
            return $translator->get('privacy.deleted_member');
        } finally {
            $translator->setLocale($previous);
        }
    }
}
