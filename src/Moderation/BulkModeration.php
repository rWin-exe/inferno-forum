<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Alert\AlertType;
use Inferno\Auth\Visitor;
use Inferno\Forum\ContentState;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Node;
use Inferno\Forum\Post;
use Inferno\Forum\PostRepository;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Exception\ForbiddenException;

/**
 * One moderation action applied to many threads or posts. Each item goes
 * through the same service method, with the same permission checks, as the
 * single-item action; items the moderator may not change, or that the
 * action would not change, are skipped and counted.
 */
final readonly class BulkModeration
{
    public const int MAX_ITEMS = 200;

    /** Thread actions that need no further input. */
    public const array SIMPLE_THREAD_ACTIONS = ['lock', 'unlock', 'stick', 'unstick', 'sink', 'unsink', 'approve', 'restore'];

    /** Post actions that need no further input. */
    public const array SIMPLE_POST_ACTIONS = ['approve', 'restore'];

    public function __construct(
        private ModerationService $moderation,
        private ThreadRepository $threads,
        private PostRepository $posts,
        private ForumPolicy $policy,
        private AuthorNotices $notices,
    ) {
    }

    /**
     * @param list<int> $ids
     * @param bool $tellAuthors whether members hear that their threads were deleted, with the reason
     * @return array{done: int, skipped: int}
     */
    public function threads(
        Visitor $visitor,
        array $ids,
        string $action,
        bool $hard = false,
        string $reason = '',
        ?Node $target = null,
        bool $tellAuthors = false,
    ): array {
        $result = ['done' => 0, 'skipped' => 0];
        $deleted = [];
        foreach (array_slice($ids, 0, self::MAX_ITEMS) as $id) {
            $thread = $this->threads->find($id);
            if ($thread === null || !$this->policy->canViewThread($visitor, $thread) || !$this->changesThread($thread, $action, $hard, $target)) {
                $result['skipped']++;
                continue;
            }
            // Read first: after a deletion for good there is nothing left to tell about.
            $first = $tellAuthors && $action === 'delete' && $thread->state !== ContentState::Deleted ? $this->posts->find($thread->firstPostId) : null;
            try {
                match ($action) {
                    'lock', 'unlock' => $this->moderation->setLocked($visitor, $thread, $action === 'lock'),
                    'stick', 'unstick' => $this->moderation->setSticky($visitor, $thread, $action === 'stick'),
                    'sink', 'unsink' => $this->moderation->setSunk($visitor, $thread, $action === 'sink'),
                    'approve' => $this->moderation->approveThread($visitor, $thread),
                    'restore' => $this->moderation->restoreThread($visitor, $thread),
                    'delete' => $this->moderation->deleteThread($visitor, $thread, $hard, $reason),
                    'move' => $this->moderation->move($visitor, $thread, $target ?? throw new ForbiddenException()),
                    default => throw new ForbiddenException(),
                };
                $result['done']++;
                if ($first !== null) {
                    $deleted[] = [$thread, $first];
                }
            } catch (ForbiddenException) {
                $result['skipped']++;
            }
        }
        $this->notices->removed($visitor, AlertType::ContentDeleted, $deleted, $reason);
        return $result;
    }

    /**
     * @param list<int> $ids posts of $thread
     * @param bool $tellAuthors whether members hear that their posts were deleted, with the reason
     * @return array{done: int, skipped: int}
     */
    public function posts(Visitor $visitor, Thread $thread, array $ids, string $action, bool $hard = false, string $reason = '', bool $tellAuthors = false): array
    {
        $result = ['done' => 0, 'skipped' => 0];
        $deleted = [];
        foreach (array_slice($ids, 0, self::MAX_ITEMS) as $id) {
            $post = $this->posts->find($id);
            // Positions, the first post and the solution change as posts go; work on the current thread.
            $current = $this->threads->find($thread->id);
            if ($post === null || $current === null || $post->threadId !== $current->id
                || !$this->policy->canViewPost($visitor, $post, $current) || !$this->changesPost($post, $current, $action, $hard)) {
                $result['skipped']++;
                continue;
            }
            try {
                match ($action) {
                    'approve' => $this->moderation->approvePost($visitor, $post, $current),
                    'restore' => $this->moderation->restorePost($visitor, $post, $current),
                    'delete' => $this->moderation->deletePost($visitor, $post, $current, $hard, $reason),
                    default => throw new ForbiddenException(),
                };
                $result['done']++;
                if ($tellAuthors && $action === 'delete' && $post->state !== ContentState::Deleted) {
                    $deleted[] = [$current, $post];
                }
            } catch (ForbiddenException) {
                $result['skipped']++;
            }
        }
        $this->notices->removed($visitor, AlertType::ContentDeleted, $deleted, $reason);
        return $result;
    }

    /**
     * Decides on entries of the approval queue, each given by its post (a
     * thread by its first). What someone else has decided on meanwhile is
     * skipped.
     *
     * @param list<int> $postIds
     * @param bool $tellAuthors whether members hear that their posts were not approved, with the reason
     * @return array{done: int, skipped: int}
     */
    public function decide(Visitor $visitor, array $postIds, bool $approve, string $reason = '', bool $tellAuthors = false): array
    {
        $result = ['done' => 0, 'skipped' => 0];
        $rejected = [];
        foreach (array_slice($postIds, 0, self::MAX_ITEMS) as $id) {
            $post = $this->posts->find($id);
            $thread = $post !== null ? $this->threads->find($post->threadId) : null;
            if ($post === null || $thread === null || !$this->policy->canViewPost($visitor, $post, $thread)) {
                $result['skipped']++;
                continue;
            }
            try {
                if (!$approve) {
                    $this->moderation->reject($visitor, $post, $thread, $reason);
                    $rejected[] = [$thread, $post];
                } elseif ($post->isFirstPost($thread)) {
                    $this->moderation->approveThread($visitor, $thread);
                } else {
                    $this->moderation->approvePost($visitor, $post, $thread);
                }
                $result['done']++;
            } catch (ForbiddenException) {
                $result['skipped']++;
            }
        }
        if ($tellAuthors) {
            $this->notices->removed($visitor, AlertType::ContentRejected, $rejected, $reason);
        }
        return $result;
    }

    private function changesThread(Thread $thread, string $action, bool $hard, ?Node $target): bool
    {
        return match ($action) {
            'lock' => !$thread->isLocked,
            'unlock' => $thread->isLocked,
            'stick' => !$thread->isSticky,
            'unstick' => $thread->isSticky,
            'sink' => !$thread->isSunk,
            'unsink' => $thread->isSunk,
            'approve' => $thread->state === ContentState::Moderated,
            'restore' => $thread->state === ContentState::Deleted,
            'delete' => $hard || $thread->state !== ContentState::Deleted,
            'move' => $target !== null && $target->id !== $thread->nodeId,
            default => false,
        };
    }

    private function changesPost(Post $post, Thread $thread, string $action, bool $hard): bool
    {
        return match ($action) {
            'approve' => $post->state === ContentState::Moderated,
            'restore' => $post->state === ContentState::Deleted,
            // The first post stands for the whole thread, which has its own delete action.
            'delete' => $post->id !== $thread->firstPostId && ($hard || $post->state !== ContentState::Deleted),
            default => false,
        };
    }
}
