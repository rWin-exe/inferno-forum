<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Attachment\AttachmentService;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Link\LinkCards;
use Inferno\Moderation\ReplyBans;
use Inferno\Profile\ProfileFieldService;
use Inferno\Reaction\ReactionRepository;
use Inferno\User\IgnoreService;

/**
 * Prepares everything a set of posts needs for rendering, in a fixed number
 * of queries regardless of how many posts are shown (no N+1).
 */
final readonly class PostPresenter
{
    /** How recent a post must be for a guest's visit to fetch the pages it links to. */
    private const int GUESTS_FETCH_SECONDS = 7 * 86_400;

    public function __construct(
        private ForumPolicy $policy,
        private ReactionRepository $reactions,
        private AttachmentService $attachments,
        private PostRepository $posts,
        private MessageRenderer $renderer,
        private Connection $db,
        private BookmarkService $bookmarks,
        private IgnoreService $ignores,
        private ProfileFieldService $fields,
        private HelpfulVoteService $votes,
        private ExpertService $experts,
        private ReplyBans $replyBans,
        private LinkCards $cards,
        private Clock $clock,
    ) {
    }

    /**
     * Whether the visitor may answer in the thread: posts sent on their own
     * (a new reply, an edit, live updates) need it for their quote actions.
     */
    public function canReply(Visitor $visitor, Thread $thread, Node $node): bool
    {
        return $this->policy->canReply($visitor, $thread, $node) && $this->replyBans->against($visitor, $thread) === null;
    }

    /**
     * @param list<Post> $posts
     * @return array<string, mixed>
     */
    public function context(Visitor $visitor, Thread $thread, Node $node, array $posts): array
    {
        $ids = array_map(static fn (Post $p): int => $p->id, $posts);
        $deleted = array_values(array_map(
            static fn (Post $p): int => $p->id,
            array_filter($posts, static fn (Post $p): bool => $p->state === ContentState::Deleted),
        ));
        $ignored = $this->ignores->ignoredIds($visitor->id);

        return [
            'thread' => $thread,
            'node' => $node,
            'posts' => $posts,
            'policy' => $this->policy,
            'reactions' => $this->reactions->active(),
            'allReactions' => $this->reactions->all(),
            'myReactions' => $this->reactions->forPosts($visitor->id, $ids),
            'reactedBy' => $this->reactions->latestNames($posts, [$visitor->id, ...$ignored]),
            'attachments' => array_any($posts, static fn (Post $p): bool => $p->attachCount > 0) ? $this->attachments->forContent('post', $ids) : [],
            'deletions' => $deleted === [] ? [] : $this->db->keyed(
                "SELECT content_id, username, reason, deleted_at FROM deletion_log WHERE content_type = 'post' AND content_id IN (?)",
                [$deleted],
            ),
            'showIps' => $this->policy->canViewIps($visitor, $thread->nodeId),
            'bookmarked' => $this->bookmarks->bookmarkedIn($visitor->id, $ids),
            'ignored' => array_fill_keys($ignored, true),
            // Profile fields shown beside posts, by author.
            'authorFields' => $this->fields->besidePosts($visitor, array_map(static fn (Post $p): int => $p->userId, $posts)),
            // Members can hide the signatures under posts.
            'showSignatures' => $visitor->user === null || $visitor->user->showSignatures,
            // The replies the visitor found helpful, and the authors who are experts in this forum.
            'myVotes' => $thread->isQuestion() ? $this->votes->votedOn($visitor->id, $ids) : [],
            'experts' => $this->experts->among($thread->nodeId, array_map(static fn (Post $p): int => $p->userId, $posts)),
            'isNew' => false,
        ];
    }

    /**
     * Posts as the visitor reads them: rendered with the current formatter,
     * and with cards for links that stand on a line of their own.
     *
     * @param list<Post> $posts
     * @param bool $isPublic whether their thread is visible, not waiting for approval or deleted
     * @return list<Post>
     */
    public function forReading(Visitor $visitor, array $posts, bool $isPublic = true): array
    {
        $posts = $this->freshen($posts);
        $messages = [];
        $mayRead = [];
        foreach ($posts as $post) {
            $messages[$post->id] = $post->html()->html;
            // Search engines read as guests: they do not make the board fetch what an archive of old posts links to.
            $mayRead[$post->id] = $isPublic && $post->state === ContentState::Visible
                && (!$visitor->isGuest || $post->createdAt > $this->clock->timestamp() - self::GUESTS_FETCH_SECONDS);
        }
        $filled = $this->cards->fill($visitor, $messages, $mayRead);
        return array_map(static fn (Post $p): Post => $p->shownAs($filled[$p->id] ?? $messages[$p->id]), $posts);
    }

    /**
     * Re-renders posts whose cached HTML predates the current formatter
     * version (after upgrades), persisting the result.
     *
     * @param list<Post> $posts
     * @return list<Post>
     */
    public function freshen(array $posts): array
    {
        $version = $this->renderer->version();
        $stale = array_filter($posts, static fn (Post $p): bool => $p->renderVersion !== $version);
        if ($stale === []) {
            return $posts;
        }
        $attachments = $this->attachments->forContent('post', array_values(array_map(static fn (Post $p): int => $p->id, $stale)));
        return array_map(function (Post $post) use ($attachments, $version): Post {
            if ($post->renderVersion === $version) {
                return $post;
            }
            $html = $this->renderer->render($post->message, $attachments[$post->id] ?? [], groupMentions: true)->html;
            $this->posts->updateRendered($post->id, $html, $version);
            return $post->withHtml($html, $version);
        }, $posts);
    }
}
