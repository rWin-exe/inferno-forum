<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Auth\Visitor;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionSet;
use Inferno\Poll\Poll;
use Inferno\Poll\PollResults;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;

/**
 * Content authorisation rules, shared by controllers (enforcement) and
 * templates (which actions to offer), so the two can never disagree.
 */
final readonly class ForumPolicy
{
    public function __construct(
        private Settings $settings,
        private Clock $clock,
    ) {
    }

    public function canViewNode(Visitor $visitor, Node $node): bool
    {
        return $visitor->can(Permission::ViewNode, $node->id);
    }

    /**
     * @return list<ContentState>
     */
    public function visibleStates(Visitor $visitor, int $nodeId): array
    {
        $states = [ContentState::Visible];
        if ($this->seesWaiting($visitor, $nodeId)) {
            $states[] = ContentState::Moderated;
        }
        if ($visitor->can(Permission::ModViewDeleted, $nodeId)) {
            $states[] = ContentState::Deleted;
        }
        return $states;
    }

    /** What waits for approval shows to moderators who may see it, and to those who decide on it. */
    private function seesWaiting(Visitor $visitor, int $nodeId): bool
    {
        return $visitor->can(Permission::ModViewModerated, $nodeId) || $visitor->can(Permission::ModApprove, $nodeId);
    }

    /**
     * Whether a member may read others' threads in the forum, or else this
     * is their own (guests have none).
     */
    public function readsThread(Visitor $visitor, int $nodeId, int $authorId): bool
    {
        return $visitor->can(Permission::ViewOthersThreads, $nodeId) || ($visitor->id > 0 && $visitor->id === $authorId);
    }

    public function canViewThread(Visitor $visitor, Thread $thread): bool
    {
        if (!$visitor->can(Permission::ViewNode, $thread->nodeId) || !$visitor->can(Permission::ViewThreads, $thread->nodeId)) {
            return false;
        }
        if (!$this->readsThread($visitor, $thread->nodeId, $thread->userId)) {
            return false;
        }
        return match ($thread->state) {
            ContentState::Visible => true,
            ContentState::Moderated => ($visitor->id > 0 && $visitor->id === $thread->userId) || $this->seesWaiting($visitor, $thread->nodeId),
            ContentState::Deleted => $visitor->can(Permission::ModViewDeleted, $thread->nodeId),
        };
    }

    public function canViewPost(Visitor $visitor, Post $post, Thread $thread): bool
    {
        if (!$this->canViewThread($visitor, $thread)) {
            return false;
        }
        return match ($post->state) {
            ContentState::Visible => true,
            ContentState::Moderated => ($visitor->id > 0 && $visitor->id === $post->userId) || $this->seesWaiting($visitor, $thread->nodeId),
            ContentState::Deleted => $visitor->can(Permission::ModViewDeleted, $thread->nodeId),
        };
    }

    public function canPostThread(Visitor $visitor, Node $node): bool
    {
        return !$visitor->isGuest
            && $node->type === NodeType::Forum
            && $visitor->can(Permission::PostThread, $node->id)
            && ($node->allowPosting || $visitor->can(Permission::ModLockThreads, $node->id));
    }

    /** Writing a thread now that the board publishes later, as its author. */
    public function canScheduleThread(Visitor $visitor, Node $node): bool
    {
        return $this->canPostThread($visitor, $node) && $visitor->can(Permission::ScheduleThreads, $node->id);
    }

    public function canReply(Visitor $visitor, Thread $thread, Node $node): bool
    {
        if ($visitor->isGuest || !$visitor->can(Permission::PostReply, $node->id) || $thread->state === ContentState::Deleted) {
            return false;
        }
        $isModerator = $visitor->can(Permission::ModLockThreads, $node->id);
        return ($node->allowPosting || $isModerator) && (!$thread->isLocked || $isModerator);
    }

    /**
     * Whether someone with these rights could reply here once they have an
     * account: for guests, who may write first and sign up afterwards.
     */
    public function couldReply(PermissionSet $rights, Thread $thread, Node $node): bool
    {
        return $thread->state === ContentState::Visible && !$thread->isLocked && $node->allowPosting
            && $this->couldRead($rights, $node)
            && $rights->has(Permission::ViewOthersThreads, $node->id)
            && $rights->has(Permission::PostReply, $node->id);
    }

    /** The same for starting a thread. */
    public function couldPostThread(PermissionSet $rights, Node $node): bool
    {
        return $node->type === NodeType::Forum && $node->allowPosting
            && $this->couldRead($rights, $node)
            && $rights->has(Permission::PostThread, $node->id);
    }

    /** The same for tagging a thread they start. */
    public function couldTag(PermissionSet $rights, Node $node): bool
    {
        return $this->settings->int(Setting::MaxTagsPerThread) > 0 && $rights->has(Permission::TagThreads, $node->id);
    }

    private function couldRead(PermissionSet $rights, Node $node): bool
    {
        return $rights->has(Permission::ViewNode, $node->id) && $rights->has(Permission::ViewThreads, $node->id);
    }

    public function canEditPost(Visitor $visitor, Post $post, Thread $thread): bool
    {
        if ($visitor->isGuest) {
            return false;
        }
        if ($visitor->can(Permission::ModEditAny, $thread->nodeId)) {
            return true;
        }
        return $post->userId === $visitor->id
            && $post->state !== ContentState::Deleted
            && !$thread->isLocked
            && $visitor->can(Permission::EditOwnPost, $thread->nodeId)
            && $this->withinEditWindow($post);
    }

    public function canEditTitle(Visitor $visitor, Thread $thread): bool
    {
        return $visitor->can(Permission::ModEditAny, $thread->nodeId)
            || ($thread->userId === $visitor->id && $visitor->id > 0 && !$thread->isLocked
                && $visitor->can(Permission::EditOwnThreadTitle, $thread->nodeId));
    }

    public function canDeletePost(Visitor $visitor, Post $post, Thread $thread): bool
    {
        if ($visitor->isGuest || $post->state === ContentState::Deleted) {
            return false;
        }
        if ($visitor->can(Permission::ModDeleteAny, $thread->nodeId)) {
            return true;
        }
        $isThread = $post->id === $thread->firstPostId;
        // A thread others answered belongs to them as well: its author can no longer take it away.
        if ($isThread && $thread->replyCount > 0) {
            return false;
        }
        $permission = $isThread ? Permission::DeleteOwnThread : Permission::DeleteOwnPost;
        return $post->userId === $visitor->id && !$thread->isLocked && $visitor->can($permission, $thread->nodeId) && $this->withinEditWindow($post);
    }

    public function canRestore(Visitor $visitor, int $nodeId): bool
    {
        return $visitor->can(Permission::ModDeleteAny, $nodeId) && $visitor->can(Permission::ModViewDeleted, $nodeId);
    }

    public function canHardDelete(Visitor $visitor, int $nodeId): bool
    {
        return $visitor->can(Permission::ModHardDelete, $nodeId);
    }

    public function canApprove(Visitor $visitor, int $nodeId): bool
    {
        return $visitor->can(Permission::ModApprove, $nodeId);
    }

    public function canReact(Visitor $visitor, Post $post, Thread $thread): bool
    {
        return !$visitor->isGuest
            && $post->userId !== $visitor->id
            && $post->state === ContentState::Visible
            && $thread->state === ContentState::Visible
            && $visitor->can(Permission::React, $thread->nodeId);
    }

    /** Voting a reply in a question thread helpful: not one's own, nor the question. */
    public function canVoteAnswer(Visitor $visitor, Post $post, Thread $thread): bool
    {
        return !$visitor->isGuest
            && $thread->isQuestion()
            && $post->id !== $thread->firstPostId
            && $post->userId !== $visitor->id
            && $post->state === ContentState::Visible
            && $thread->state === ContentState::Visible
            && $visitor->can(Permission::VoteAnswers, $thread->nodeId);
    }

    public function canReport(Visitor $visitor, int $contentUserId): bool
    {
        return !$visitor->isGuest && $contentUserId !== $visitor->id && $visitor->can(Permission::Report);
    }

    public function canModerate(Visitor $visitor, int $nodeId): bool
    {
        return array_any(
            [Permission::ModLockThreads, Permission::ModStickThreads, Permission::ModSinkThreads, Permission::ModMoveThreads, Permission::ModDeleteAny, Permission::ModApprove],
            static fn (Permission $p): bool => $visitor->can($p, $nodeId),
        );
    }

    /**
     * The actions a moderator can apply to several selected threads of a forum.
     *
     * @return list<string>
     */
    public function bulkThreadActions(Visitor $visitor, int $nodeId): array
    {
        return array_keys(array_filter([
            'lock' => $visitor->can(Permission::ModLockThreads, $nodeId),
            'unlock' => $visitor->can(Permission::ModLockThreads, $nodeId),
            'stick' => $visitor->can(Permission::ModStickThreads, $nodeId),
            'unstick' => $visitor->can(Permission::ModStickThreads, $nodeId),
            'sink' => $visitor->can(Permission::ModSinkThreads, $nodeId),
            'unsink' => $visitor->can(Permission::ModSinkThreads, $nodeId),
            'approve' => $this->canApprove($visitor, $nodeId),
            'move' => $this->canMoveContent($visitor, $nodeId),
            'merge' => $this->canMoveContent($visitor, $nodeId),
            'delete' => $visitor->can(Permission::ModDeleteAny, $nodeId) || $this->canHardDelete($visitor, $nodeId),
            'restore' => $this->canRestore($visitor, $nodeId),
        ]));
    }

    /**
     * The actions a moderator can apply to several selected posts of a thread.
     *
     * @return list<string>
     */
    public function bulkPostActions(Visitor $visitor, int $nodeId): array
    {
        return array_keys(array_filter([
            'approve' => $this->canApprove($visitor, $nodeId),
            'move' => $this->canMoveContent($visitor, $nodeId),
            'delete' => $visitor->can(Permission::ModDeleteAny, $nodeId) || $this->canHardDelete($visitor, $nodeId),
            'restore' => $this->canRestore($visitor, $nodeId),
        ]));
    }

    /** Adding tags to a new thread in this forum. */
    public function canTag(Visitor $visitor, Node $node): bool
    {
        return $visitor->can(Permission::TagThreads, $node->id) && $this->settings->int(Setting::MaxTagsPerThread) > 0;
    }

    /** Changing a thread's tags: its author while it is open, or a moderator. */
    public function canEditTags(Visitor $visitor, Thread $thread): bool
    {
        if ($this->settings->int(Setting::MaxTagsPerThread) === 0 || $visitor->isGuest) {
            return false;
        }
        return $visitor->can(Permission::ModTagAny, $thread->nodeId)
            || ($thread->userId === $visitor->id && !$thread->isLocked && $visitor->can(Permission::TagThreads, $thread->nodeId));
    }

    /** Moving threads, merging them, and moving posts from one thread to another. */
    public function canMoveContent(Visitor $visitor, int $nodeId): bool
    {
        return $visitor->can(Permission::ModMoveThreads, $nodeId) && $visitor->can(Permission::ViewNode, $nodeId);
    }

    public function canViewIps(Visitor $visitor, int $nodeId): bool
    {
        return $visitor->can(Permission::ModViewIps, $nodeId);
    }

    /** Earlier versions of a post: for its author and for moderators who may edit posts. */
    public function canViewHistory(Visitor $visitor, Post $post, Thread $thread): bool
    {
        return !$visitor->isGuest
            && $this->canViewPost($visitor, $post, $thread)
            && ($post->userId === $visitor->id || $visitor->can(Permission::ModEditAny, $thread->nodeId));
    }

    /** Marking or unmarking a question's solution: its author, or a moderator who may edit posts. */
    public function canMarkSolution(Visitor $visitor, Thread $thread): bool
    {
        if ($visitor->isGuest || !$thread->isQuestion() || $thread->state !== ContentState::Visible) {
            return false;
        }
        return $visitor->can(Permission::ModEditAny, $thread->nodeId) || ($thread->userId === $visitor->id && !$thread->isLocked);
    }

    /** Voting for a suggestion, or taking the vote back: not for one's own, and only while the team has not finished with it. */
    public function canVoteSuggestion(Visitor $visitor, Thread $thread): bool
    {
        return !$visitor->isGuest
            && $thread->isSuggestion()
            && $thread->suggestionStatus->isActive()
            && $thread->userId !== $visitor->id
            && $thread->state === ContentState::Visible
            && $visitor->can(Permission::VoteSuggestions, $thread->nodeId);
    }

    /** Saying what becomes of a suggestion. */
    public function canSetSuggestionStatus(Visitor $visitor, Thread $thread): bool
    {
        return $thread->isSuggestion() && $visitor->can(Permission::ModSuggestionStatus, $thread->nodeId);
    }

    /** Choosing an article's cover image and writing its teaser: whoever may change its text. */
    public function canDescribeArticle(Visitor $visitor, Thread $thread, ?Post $opening): bool
    {
        return $thread->isArticle() && $opening !== null && $this->canEditPost($visitor, $opening, $thread);
    }

    /** Turning a thread into another kind, such as a discussion into a question. */
    public function canChangeThreadType(Visitor $visitor, Thread $thread): bool
    {
        return $visitor->can(Permission::ModEditAny, $thread->nodeId);
    }

    /** Adding a poll to a new thread. */
    public function canCreatePoll(Visitor $visitor, Node $node): bool
    {
        return $this->canPostThread($visitor, $node) && $visitor->can(Permission::CreatePoll, $node->id);
    }

    /**
     * Adding a poll to an existing thread, editing, closing or deleting it:
     * moderators who may edit any post, and the thread's author while the
     * thread is open and they may still edit their own posts.
     */
    public function canManagePoll(Visitor $visitor, Thread $thread): bool
    {
        if ($visitor->isGuest) {
            return false;
        }
        if ($visitor->can(Permission::ModEditAny, $thread->nodeId)) {
            return true;
        }
        return $thread->userId === $visitor->id
            && $thread->state === ContentState::Visible
            && !$thread->isLocked
            && $visitor->can(Permission::CreatePoll, $thread->nodeId)
            && $visitor->can(Permission::EditOwnPost, $thread->nodeId);
    }

    /** Whether the visitor may vote at all (an earlier vote is checked separately). */
    public function canVoteInPoll(Visitor $visitor, Thread $thread, Poll $poll): bool
    {
        return !$visitor->isGuest
            && $thread->state === ContentState::Visible
            && !$thread->isLocked
            && !$poll->isClosed($this->clock->timestamp())
            && $visitor->can(Permission::VotePoll, $thread->nodeId);
    }

    /** The results rule applies to everyone, staff and the poll's author included. */
    public function canSeePollResults(Thread $thread, Poll $poll, bool $hasVoted): bool
    {
        $closed = $poll->isClosed($this->clock->timestamp()) || $thread->isLocked;
        return match ($poll->results) {
            PollResults::Always => true,
            PollResults::AfterVote => $hasVoted || $closed,
            PollResults::AfterClose => $closed,
        };
    }

    private function withinEditWindow(Post $post): bool
    {
        $minutes = $this->settings->int(Setting::EditTimeLimitMinutes);
        return $minutes === 0 || $this->clock->timestamp() - $post->createdAt <= $minutes * 60;
    }
}
