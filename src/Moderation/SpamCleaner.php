<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Auth\Visitor;
use Inferno\Conversation\ConversationService;
use Inferno\Database\Connection;
use Inferno\Forum\ContentState;
use Inferno\Forum\HelpfulVoteService;
use Inferno\Forum\PostRepository;
use Inferno\Forum\SuggestionService;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Permission\Permission;
use Inferno\Profile\ProfilePost;
use Inferno\Profile\ProfilePostService;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\User\AvatarService;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\View\Runtime;

/**
 * One action against a spam account: ban it, remove its threads, posts and
 * profile posts (soft-deleted, so a mistake can be undone), empty its
 * profile, and optionally delete the private conversations it started that
 * nobody answered, keep its IP addresses from registering for a while, and
 * block its e-mail domain for new registrations.
 *
 * Only members with few messages can be cleaned, so an established member
 * cannot be wiped out by a slip of the mouse.
 */
final readonly class SpamCleaner
{
    public const string REASON = 'Spam';

    public function __construct(
        private Connection $db,
        private Settings $settings,
        private ModerationService $moderation,
        private ThreadRepository $threads,
        private PostRepository $posts,
        private BanService $bans,
        private AvatarService $avatars,
        private ModerationLog $log,
        private ProfilePostService $profilePosts,
        private ConversationService $conversations,
        private RegistrationBlocks $blocks,
        private UserRepository $users,
        private HelpfulVoteService $votes,
        private SuggestionService $suggestions,
    ) {
    }

    /** Why the member cannot be cleaned by this visitor, or null if they can. */
    public function refusal(Visitor $visitor, User $member): ?string
    {
        $limit = $this->settings->int(Setting::SpamCleanerMaxMessages);
        return match (true) {
            !$visitor->can(Permission::ModBanMembers) => Runtime::translator()->get('errors.no_permission'),
            $member->id === $visitor->id || $member->isStaff => Runtime::translator()->get('spam.refused_staff'),
            $limit > 0 && $member->messageCount > $limit => Runtime::translator()->get('spam.refused_established', ['max' => $limit]),
            default => null,
        };
    }

    /**
     * Replies the member wrote that are not deleted yet. Those in their own
     * threads go with the thread, and come back with it if it is restored.
     */
    private const string REPLIES = "FROM posts p INNER JOIN threads t ON t.id = p.thread_id
         WHERE p.user_id = ? AND p.state <> 'deleted' AND t.first_post_id <> p.id AND NOT (t.user_id = p.user_id AND t.state = 'deleted')";

    /**
     * What a clean-up would remove, and the addresses it would block: those
     * the account used lately, without those established members use too.
     *
     * @return array{threads: int, posts: int, profile_posts: int, conversations: int, domain: string, domainBlocked: bool, addresses: array{block: list<string>, shared: list<string>}}
     */
    public function preview(User $member): array
    {
        $domain = strtolower((string) substr(strrchr($member->email, '@') ?: '', 1));
        return [
            'threads' => (int) $this->db->scalar("SELECT COUNT(*) FROM threads WHERE user_id = ? AND state <> 'deleted'", [$member->id]),
            'posts' => (int) $this->db->scalar('SELECT COUNT(*) ' . self::REPLIES . ' AND t.user_id <> p.user_id', [$member->id]),
            'profile_posts' => (int) $this->db->scalar('SELECT COUNT(*) FROM profile_posts WHERE user_id = ? AND state = ?', [$member->id, ProfilePost::VISIBLE]),
            'conversations' => (int) $this->db->scalar(
                'SELECT COUNT(*) FROM conversations c WHERE c.starter_user_id = ?
                   AND NOT EXISTS (SELECT 1 FROM conversation_messages m WHERE m.conversation_id = c.id AND m.user_id <> ?)',
                [$member->id, $member->id],
            ),
            'domain' => $domain,
            'domainBlocked' => in_array($domain, array_map(strtolower(...), $this->settings->lines(Setting::BlockedEmailDomains)), true),
            'addresses' => $this->blocks->candidates($member->id),
        ];
    }

    /**
     * @param int $blockDays for how many days the account's addresses may not register; 0 for not at all
     * @return array{threads: int, posts: int, profile_posts: int, votes: int, conversations: int, addresses: int, skipped: int}
     */
    public function clean(
        Visitor $visitor,
        User $member,
        bool $ban,
        bool $removeContent,
        bool $clearProfile,
        bool $blockDomain,
        bool $removeConversations = false,
        int $blockDays = 0,
    ): array {
        $refusal = $this->refusal($visitor, $member);
        if ($refusal !== null) {
            throw new ForbiddenException($refusal);
        }
        $result = ['threads' => 0, 'posts' => 0, 'profile_posts' => 0, 'votes' => 0, 'conversations' => 0, 'addresses' => 0, 'skipped' => 0];
        // Taken before anything changes, so that the addresses of what is removed count too.
        $addresses = $blockDays > 0 ? $this->blocks->candidates($member->id)['block'] : [];

        if ($ban) {
            $this->bans->ban($visitor, $member, 0, self::REASON);
        }
        if ($removeContent) {
            foreach (array_map(intval(...), $this->db->column("SELECT id FROM threads WHERE user_id = ? AND state <> 'deleted'", [$member->id])) as $threadId) {
                $thread = $this->threads->find($threadId);
                if ($thread === null) {
                    continue;
                }
                try {
                    $this->moderation->deleteThread($visitor, $thread, false, self::REASON);
                    $result['threads']++;
                } catch (ForbiddenException) {
                    $result['skipped']++;
                }
            }
            foreach (array_map(intval(...), $this->db->column('SELECT p.id ' . self::REPLIES, [$member->id])) as $postId) {
                $post = $this->posts->find($postId);
                $thread = $post !== null ? $this->threads->find($post->threadId) : null;
                if ($post === null || $thread === null || $post->state === ContentState::Deleted) {
                    continue;
                }
                try {
                    $this->moderation->deletePost($visitor, $post, $thread, false, self::REASON);
                    $result['posts']++;
                } catch (ForbiddenException) {
                    $result['skipped']++;
                }
            }
            foreach (array_map(intval(...), $this->db->column('SELECT id FROM profile_posts WHERE user_id = ? AND state = ?', [$member->id, ProfilePost::VISIBLE])) as $profilePostId) {
                $profilePost = $this->profilePosts->find($profilePostId);
                $owner = $profilePost !== null ? $this->users->find($profilePost->profileUserId) : null;
                if ($profilePost === null || $owner === null) {
                    continue;
                }
                if (!$this->profilePosts->canDelete($visitor, $profilePost)) {
                    $result['skipped']++;
                    continue;
                }
                $this->profilePosts->delete($visitor, $profilePost, $owner);
                $result['profile_posts']++;
            }
            $result['votes'] = $this->votes->withdrawAll($member->id) + $this->suggestions->withdrawAll($member->id);
        }
        if ($removeConversations) {
            $result['conversations'] = $this->conversations->removeUnansweredBy($member->id);
        }
        if ($addresses !== []) {
            $result['addresses'] = $this->blocks->block($visitor, $addresses, $blockDays, self::REASON, $member->id);
        }
        if ($clearProfile) {
            $this->avatars->delete($member);
            $this->db->update('users', [
                'about' => '', 'signature' => '', 'signature_html' => '', 'location' => '', 'website' => '', 'custom_title' => '',
            ], ['id' => $member->id]);
        }
        if ($blockDomain) {
            $this->blockDomain($member);
        }

        $this->log->record($visitor, 'member_spam_clean', 'user', $member->id, $member->username, $member->id, $result + ['ban' => $ban, 'domain' => $blockDomain] + ($blockDays > 0 ? ['days' => $blockDays] : []));
        return $result;
    }

    private function blockDomain(User $member): void
    {
        $domain = strtolower((string) substr(strrchr($member->email, '@') ?: '', 1));
        $lines = $this->settings->lines(Setting::BlockedEmailDomains);
        if ($domain !== '' && !in_array($domain, array_map(strtolower(...), $lines), true)) {
            $this->settings->save([Setting::BlockedEmailDomains->value => implode("\n", [...$lines, $domain])]);
        }
    }
}
