<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Formatter\PlainText;
use Inferno\Forum\ApprovalAnnouncer;
use Inferno\Forum\ContentState;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\Post;
use Inferno\Forum\PostRepository;
use Inferno\Forum\PrefixRepository;
use Inferno\Forum\PublicContent;
use Inferno\Forum\QuestionService;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadEvents;
use Inferno\Forum\ThreadMaintenance;
use Inferno\Forum\ThreadRepository;
use Inferno\Forum\ThreadTypes;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionHolders;
use Inferno\Search\SearchIndexer;
use Inferno\Security\ContentFilter;
use Inferno\Support\Str;
use Inferno\View\Runtime;
use Inferno\Webhook\ContentChanges;

/**
 * Thread and post moderation. Every state transition keeps positions,
 * thread/forum counters and member post counts consistent, updates the
 * search index and writes the moderation log.
 */
final readonly class ModerationService
{
    public function __construct(
        private Connection $db,
        private Clock $clock,
        private ForumPolicy $policy,
        private ThreadRepository $threads,
        private PostRepository $posts,
        private NodeRepository $nodes,
        private ThreadMaintenance $maintenance,
        private SearchIndexer $search,
        private AlertService $alerts,
        private ModerationLog $log,
        private PrefixRepository $prefixes,
        private QuestionService $questions,
        private ThreadTypes $types,
        private ContentPurger $purger,
        private ThreadEvents $events,
        private PublicContent $public,
        private PermissionHolders $holders,
        private ApprovalAnnouncer $announcer,
        private AuthorNotices $notices,
        private ContentTranslations $translations,
        private ContentFilter $filter,
        private ContentChanges $changes,
    ) {
    }

    /**
     * @param bool $scheduled whether a change planned earlier is being made
     */
    public function setLocked(Visitor $visitor, Thread $thread, bool $locked, bool $scheduled = false): void
    {
        $this->require($visitor, Permission::ModLockThreads, $thread->nodeId);
        $this->changes->thread($thread);
        $this->db->transaction(function (Connection $db) use ($visitor, $thread, $locked, $scheduled): void {
            // Only a real change becomes a thread event; the log keeps every request.
            if ($db->execute('UPDATE threads SET is_locked = ? WHERE id = ? AND is_locked = ?', [$locked, $thread->id, !$locked]) > 0) {
                $this->events->record($thread->id, $locked ? 'lock' : 'unlock', $visitor->id, scheduled: $scheduled);
            }
            $this->log->record($visitor, $locked ? 'thread_lock' : 'thread_unlock', 'thread', $thread->id, $thread->title, $thread->userId, $scheduled ? ['scheduled' => true] : []);
        });
    }

    public function setSticky(Visitor $visitor, Thread $thread, bool $sticky, bool $scheduled = false): void
    {
        $this->require($visitor, Permission::ModStickThreads, $thread->nodeId);
        $this->changes->thread($thread);
        $this->db->transaction(function (Connection $db) use ($visitor, $thread, $sticky, $scheduled): void {
            if ($db->execute('UPDATE threads SET is_sticky = ? WHERE id = ? AND is_sticky = ?', [$sticky, $thread->id, !$sticky]) > 0) {
                $this->events->record($thread->id, $sticky ? 'stick' : 'unstick', $visitor->id, scheduled: $scheduled);
            }
            $this->log->record($visitor, $sticky ? 'thread_stick' : 'thread_unstick', 'thread', $thread->id, $thread->title, $thread->userId, $scheduled ? ['scheduled' => true] : []);
        });
    }

    /**
     * Sinks a thread: lists place it by when it was started, so it goes down
     * at once and new replies no longer bring it back to the top. Raised
     * again, it goes where its last post belongs.
     */
    public function setSunk(Visitor $visitor, Thread $thread, bool $sunk, bool $scheduled = false): void
    {
        $this->require($visitor, Permission::ModSinkThreads, $thread->nodeId);
        $this->changes->thread($thread);
        $this->db->transaction(function (Connection $db) use ($visitor, $thread, $sunk, $scheduled): void {
            $place = $sunk ? 'created_at' : 'last_post_at';
            if ($db->execute("UPDATE threads SET is_sunk = ?, bumped_at = {$place} WHERE id = ? AND is_sunk = ?", [$sunk, $thread->id, !$sunk]) > 0) {
                // The forum's last post is that of the thread its list shows first.
                $this->nodes->rebuildCounters($thread->nodeId);
                $this->events->record($thread->id, $sunk ? 'sink' : 'unsink', $visitor->id, scheduled: $scheduled);
            }
            $this->log->record($visitor, $sunk ? 'thread_sink' : 'thread_unsink', 'thread', $thread->id, $thread->title, $thread->userId, $scheduled ? ['scheduled' => true] : []);
        });
    }

    /**
     * Changes a thread's title and, when given, its prefix (null keeps it).
     */
    public function rename(Visitor $visitor, Thread $thread, string $title, ?int $prefixId = null): void
    {
        if (!$this->policy->canEditTitle($visitor, $thread)) {
            throw new ForbiddenException();
        }
        $title = Str::squish(Str::clean($title, multiline: false));
        $titleChanged = Str::length($title) >= 3 && Str::length($title) <= 150 && $title !== $thread->title;
        $prefixChanged = $prefixId !== null && $prefixId !== $thread->prefixId;
        if ($prefixChanged) {
            $node = $this->nodes->find($thread->nodeId);
            // The current prefix may be kept even where the forum no longer offers it.
            if ($node === null || ($prefixId !== 0 && !$this->prefixes->isAvailable($prefixId, $node->id))
                || ($prefixId === 0 && $node->requirePrefix && $this->prefixes->forNode($node->id) !== [])) {
                throw new ForbiddenException();
            }
        }
        if (!$titleChanged && !$prefixChanged) {
            return;
        }
        if ($titleChanged && !$visitor->can(Permission::BypassModeration, $thread->nodeId) && ($word = $this->filter->match($title)) !== null) {
            throw new ValidationException(['title' => Runtime::translator()->get('posting.filtered', ['word' => $word])]);
        }
        $this->changes->thread($thread);
        $this->db->transaction(function (Connection $db) use ($visitor, $thread, $title, $titleChanged, $prefixId, $prefixChanged): void {
            if ($titleChanged) {
                $db->update('threads', ['title' => $title], ['id' => $thread->id]);
                $db->execute('UPDATE nodes SET last_thread_title = ? WHERE last_thread_id = ?', [$title, $thread->id]);
                $this->search->updateThread($this->threads->find($thread->id) ?? $thread);
                $this->log->record($visitor, 'thread_rename', 'thread', $thread->id, $title, $thread->userId, ['old' => $thread->title]);
                // A starter polishing their own title is no event for the readers.
                if ($visitor->id !== $thread->userId) {
                    $this->events->record($thread->id, 'rename', $visitor->id, ['old' => $thread->title, 'new' => $title]);
                }
            }
            if ($prefixChanged) {
                $db->update('threads', ['prefix_id' => $prefixId], ['id' => $thread->id]);
                $this->log->record($visitor, 'thread_prefix', 'thread', $thread->id, $titleChanged ? $title : $thread->title, $thread->userId, ['from' => $thread->prefixId, 'to' => $prefixId]);
            }
        });
    }

    public function move(Visitor $visitor, Thread $thread, Node $target, bool $scheduled = false): void
    {
        $this->require($visitor, Permission::ModMoveThreads, $thread->nodeId);
        // Moving into a forum takes the right to move threads there, not only to see it.
        if ($target->type !== NodeType::Forum || $target->id === $thread->nodeId || !$this->policy->canMoveContent($visitor, $target->id)) {
            throw new ForbiddenException();
        }
        $source = $thread->nodeId;
        $public = $this->wasPublic($thread);
        $this->changes->thread($thread);
        $forum = $this->translations->stored(Translatable::Forum, $target->id, 'title', $target->title);
        $this->db->transaction(function (Connection $db) use ($visitor, $thread, $target, $forum, $source, $scheduled, $public): void {
            // A prefix the new forum does not offer is dropped.
            $prefixId = $thread->prefixId !== 0 && $this->prefixes->isAvailable($thread->prefixId, $target->id) ? $thread->prefixId : 0;
            $db->update('threads', ['node_id' => $target->id, 'prefix_id' => $prefixId], ['id' => $thread->id]);
            $this->types->follow($thread->id, $target);
            $this->nodes->rebuildCounters($source);
            $this->nodes->rebuildCounters($target->id);
            $moved = $this->threads->find($thread->id) ?? $thread;
            $this->search->updateThread($moved);
            $this->log->record($visitor, 'thread_move', 'thread', $thread->id, $thread->title, $thread->userId, ['from' => $source, 'to' => $target->id, 'forum' => $forum, ...($scheduled ? ['scheduled' => true] : []), ...$public]);
            $this->events->record($thread->id, 'move', $visitor->id, ['from' => $source, 'to' => $target->id], $scheduled);
        });
        // The alert names the new forum: only for an author who may read threads there.
        if ($this->holders->holds($thread->userId, [Permission::ViewNode, Permission::ViewThreads], $target->id)) {
            $this->alerts->send($thread->userId, $visitor->user?->summary(), AlertType::ThreadMoved, 'thread', $thread->id, ['title' => $thread->title, 'forum' => $forum, 'forum_id' => $target->id]);
        }
    }

    public function deleteThread(Visitor $visitor, Thread $thread, bool $hard, string $reason = ''): void
    {
        $first = $this->posts->find($thread->firstPostId);
        if ($hard ? !$this->policy->canHardDelete($visitor, $thread->nodeId) : ($first === null || !$this->policy->canDeletePost($visitor, $first, $thread))) {
            throw new ForbiddenException();
        }
        $this->removeThread($visitor, $thread, $hard, $reason, $hard ? 'thread_delete_hard' : 'thread_delete');
    }

    /** @param string $action what the moderation log says was done */
    private function removeThread(Visitor $visitor, Thread $thread, bool $hard, string $reason, string $action): void
    {
        $public = $this->wasPublic($thread);
        $this->changes->thread($thread);
        $this->db->transaction(function () use ($visitor, $thread, $hard, $reason, $action, $public): void {
            if ($hard) {
                if ($thread->state === ContentState::Visible) {
                    $this->adjustMemberCounts($thread, -1);
                }
                $this->purger->purgeThread($thread);
            } else {
                $this->changeState($thread, ContentState::Deleted);
                if ($thread->state === ContentState::Visible) {
                    $this->adjustMemberCounts($thread, -1);
                }
                $this->recordDeletion($visitor, 'thread', $thread->id, $reason);
                $this->search->removeThread($thread->id);
                $this->nodes->rebuildCounters($thread->nodeId);
            }
            $this->log->record($visitor, $action, 'thread', $thread->id, $thread->title, $thread->userId, ['reason' => $reason, ...$public]);
        });
        $this->endHold($thread->firstPostId);
    }

    public function restoreThread(Visitor $visitor, Thread $thread): void
    {
        if ($thread->state !== ContentState::Deleted || !$this->policy->canRestore($visitor, $thread->nodeId)) {
            throw new ForbiddenException();
        }
        $this->changes->thread($thread);
        $this->makeThreadVisible($visitor, $thread, 'thread_restore');
        $this->notices->restored($thread);
    }

    public function approveThread(Visitor $visitor, Thread $thread): void
    {
        if ($thread->state !== ContentState::Moderated || !$this->policy->canApprove($visitor, $thread->nodeId)) {
            throw new ForbiddenException();
        }
        $this->makeThreadVisible($visitor, $thread, 'thread_approve');
        // Held after reports, it was announced long ago and its author never heard of the hold.
        if ($this->endHold($thread->firstPostId)) {
            return;
        }
        $this->alerts->send($thread->userId, $visitor->user?->summary(), AlertType::ContentApproved, 'thread', $thread->id, ['title' => $thread->title]);
        // Now it is announced as if it had been visible from the start.
        $approved = $this->threads->find($thread->id);
        $first = $approved !== null ? $this->posts->find($approved->firstPostId) : null;
        if ($approved !== null && $first !== null && $visitor->user !== null) {
            $this->announcer->approved($approved, $first, $visitor->user);
        }
    }

    public function deletePost(Visitor $visitor, Post $post, Thread $thread, bool $hard, string $reason = ''): void
    {
        if ($post->id === $thread->firstPostId) {
            $this->deleteThread($visitor, $thread, $hard, $reason);
            return;
        }
        if ($hard ? !$this->policy->canHardDelete($visitor, $thread->nodeId) : !$this->policy->canDeletePost($visitor, $post, $thread)) {
            throw new ForbiddenException();
        }
        $this->removePost($visitor, $post, $thread, $hard, $reason, $hard ? 'post_delete_hard' : 'post_delete');
    }

    /** @param string $action what the moderation log says was done */
    private function removePost(Visitor $visitor, Post $post, Thread $thread, bool $hard, string $reason, string $action): void
    {
        $this->changes->thread($thread);
        $this->changes->post($post, $thread);
        $this->db->transaction(function () use ($visitor, $post, $thread, $hard, $reason, $action): void {
            $wasCounted = $post->state === ContentState::Visible && $thread->state === ContentState::Visible;
            if ($hard) {
                $this->questions->beforePostRemoved($thread, $post->id);
                $this->purger->purgePosts([$post->id]);
            } else {
                $this->changeState($post, ContentState::Deleted);
                $this->questions->beforePostRemoved($thread, $post->id);
                $this->recordDeletion($visitor, 'post', $post->id, $reason);
                $this->search->removePosts([$post->id]);
            }
            $this->afterPostStateChange($thread, $post, $wasCounted ? -1 : 0);
            $this->log->record($visitor, $action, 'post', $post->id, $thread->title, $post->userId, ['reason' => $reason]);
        });
        $this->endHold($post->id);
    }

    public function restorePost(Visitor $visitor, Post $post, Thread $thread): void
    {
        if ($post->state !== ContentState::Deleted || !$this->policy->canRestore($visitor, $thread->nodeId)) {
            throw new ForbiddenException();
        }
        $this->changes->post($post, $thread);
        $this->makePostVisible($visitor, $post, $thread, 'post_restore');
        $this->notices->restored($thread, $post);
    }

    public function approvePost(Visitor $visitor, Post $post, Thread $thread): void
    {
        if ($post->state !== ContentState::Moderated || !$this->policy->canApprove($visitor, $thread->nodeId)) {
            throw new ForbiddenException();
        }
        $this->makePostVisible($visitor, $post, $thread, 'post_approve');
        if ($this->endHold($post->id)) {
            return;
        }
        $this->alerts->send($post->userId, $visitor->user?->summary(), AlertType::ContentApproved, 'post', $post->id, ['title' => $thread->title]);
        $approved = $this->posts->find($post->id);
        $current = $this->threads->find($thread->id);
        if ($approved !== null && $current !== null && $visitor->user !== null) {
            $this->announcer->approved($current, $approved, $visitor->user);
        }
    }

    /**
     * Does not approve a thread (given by its first post) or a reply that
     * waits: it is deleted, so that those who may restore deleted content can
     * still bring it back. Whoever may approve may do this as well.
     */
    public function reject(Visitor $visitor, Post $post, Thread $thread, string $reason = ''): void
    {
        $isThread = $post->isFirstPost($thread);
        if (($isThread ? $thread->state : $post->state) !== ContentState::Moderated || !$this->policy->canApprove($visitor, $thread->nodeId)) {
            throw new ForbiddenException();
        }
        if ($isThread) {
            $this->removeThread($visitor, $thread, false, $reason, 'thread_reject');
        } else {
            $this->removePost($visitor, $post, $thread, false, $reason, 'post_reject');
        }
    }

    /**
     * Puts a visible post, or the thread it opens, into the approval queue
     * because enough established members reported it. Its author is not
     * told; the log names the board. A post marked as the solution stops
     * being one, as when it is deleted.
     */
    public function holdForReports(Post $post, Thread $thread, int $reporters): bool
    {
        $first = $post->id === $thread->firstPostId;
        if ($thread->state !== ContentState::Visible || (!$first && $post->state !== ContentState::Visible)) {
            return false;
        }
        $this->changes->thread($thread);
        if (!$first) {
            $this->changes->post($post, $thread);
        }
        $this->db->transaction(function () use ($post, $thread, $first, $reporters): void {
            if ($first) {
                $this->changeState($thread, ContentState::Moderated);
                $this->adjustMemberCounts($thread, -1);
                $this->search->removeThread($thread->id);
                $this->nodes->rebuildCounters($thread->nodeId);
            } else {
                $this->changeState($post, ContentState::Moderated);
                $this->questions->beforePostRemoved($thread, $post->id);
                $this->search->removePosts([$post->id]);
                $this->afterPostStateChange($thread, $post, -1);
            }
            $this->log->recordByBoard($first ? 'thread_hold' : 'post_hold', $first ? 'thread' : 'post', $first ? $thread->id : $post->id, $thread->title, $post->userId, ['reporters' => $reporters]);
        });
        return true;
    }

    /**
     * Shows a post the board held after reports again, when a moderator
     * found the reports unfounded. Nobody is told: it was announced before.
     */
    public function releaseHold(Visitor $visitor, Post $post, Thread $thread): void
    {
        if ($post->id === $thread->firstPostId) {
            if ($thread->state === ContentState::Moderated) {
                $this->changes->thread($thread);
                $this->makeThreadVisible($visitor, $thread, 'thread_release');
            }
        } elseif ($post->state === ContentState::Moderated && $thread->state === ContentState::Visible) {
            $this->changes->post($post, $thread);
            $this->makePostVisible($visitor, $post, $thread, 'post_release');
        }
        $this->endHold($post->id);
    }

    /** Whether the post was held after reports; the hold ends either way, so that new reports can hold it again. */
    private function endHold(int $postId): bool
    {
        return $this->db->execute("UPDATE reports SET held_at = 0 WHERE content_type = 'post' AND content_id = ? AND held_at > 0", [$postId]) > 0;
    }

    /**
     * Noted in the log of a move or deletion when guests could read the
     * thread until then: IndexNow tells search engines about such a thread
     * once it is out of sight, and about no other (see IndexNow). A thread
     * the board holds after reports counts: guests read it before, and the
     * hold by itself, which may end again, is not reported.
     *
     * @return array{public?: true}
     */
    private function wasPublic(Thread $thread): array
    {
        $read = $thread->state === ContentState::Visible || ($thread->state === ContentState::Moderated
            && $this->db->scalar("SELECT 1 FROM reports WHERE content_type = 'post' AND content_id = ? AND held_at > 0", [$thread->firstPostId]) !== null);
        return $read && $this->public->isPublicForum($thread->nodeId) ? ['public' => true] : [];
    }

    /**
     * Changes the state of a thread or post, unless someone else has changed
     * it since it was read: two moderators deciding at the same moment must
     * not count, announce or log it twice. Why it waited for approval is over
     * with it.
     */
    private function changeState(Thread|Post $content, ContentState $to): void
    {
        $changed = match (true) {
            $content->state === $to => 0,
            $content instanceof Thread => $this->db->execute('UPDATE threads SET state = ? WHERE id = ? AND state = ?', [$to->value, $content->id, $content->state->value]),
            default => $this->db->execute("UPDATE posts SET state = ?, hold_reason = '' WHERE id = ? AND state = ?", [$to->value, $content->id, $content->state->value]),
        };
        if ($changed === 0) {
            throw new ForbiddenException(Runtime::translator()->get('moderation.already_decided'));
        }
        if ($content instanceof Thread && $content->state === ContentState::Moderated) {
            // A thread's reason is kept with its first post.
            $this->db->update('posts', ['hold_reason' => ''], ['id' => $content->firstPostId]);
        }
    }

    private function makeThreadVisible(Visitor $visitor, Thread $thread, string $action): void
    {
        $this->db->transaction(function (Connection $db) use ($visitor, $thread, $action): void {
            $this->changeState($thread, ContentState::Visible);
            $db->execute("DELETE FROM deletion_log WHERE content_type = 'thread' AND content_id = ?", [$thread->id]);
            $visible = $this->threads->find($thread->id) ?? $thread;
            $this->adjustMemberCounts($visible, +1);
            foreach ($this->db->select("SELECT * FROM posts WHERE thread_id = ? AND state = 'visible'", [$thread->id]) as $row) {
                $this->search->indexPost(Post::fromRow($row), $visible, PlainText::forSearch((string) $row['message_html']));
            }
            $this->nodes->rebuildCounters($thread->nodeId);
            $this->log->record($visitor, $action, 'thread', $thread->id, $thread->title, $thread->userId);
        });
    }

    private function makePostVisible(Visitor $visitor, Post $post, Thread $thread, string $action): void
    {
        $this->db->transaction(function (Connection $db) use ($visitor, $post, $thread, $action): void {
            $this->changeState($post, ContentState::Visible);
            $db->execute("DELETE FROM deletion_log WHERE content_type = 'post' AND content_id = ?", [$post->id]);
            $this->afterPostStateChange($thread, $post, $thread->state === ContentState::Visible ? +1 : 0);
            if ($thread->state === ContentState::Visible) {
                $fresh = $this->posts->find($post->id) ?? $post;
                $this->search->indexPost($fresh, $this->threads->find($thread->id) ?? $thread, PlainText::forSearch($fresh->messageHtml));
            }
            $this->log->record($visitor, $action, 'post', $post->id, $thread->title, $post->userId);
        });
    }

    private function afterPostStateChange(Thread $thread, Post $post, int $memberDelta): void
    {
        $this->maintenance->rebuildPositions($thread->id);
        $this->maintenance->rebuildCounters($thread->id);
        $this->nodes->rebuildCounters($thread->nodeId);
        if ($memberDelta !== 0 && $post->userId > 0 && ($this->nodes->find($thread->nodeId)->countMessages ?? true)) {
            $this->db->execute('UPDATE users SET message_count = CASE WHEN message_count + ? < 0 THEN 0 ELSE message_count + ? END WHERE id = ?', [$memberDelta, $memberDelta, $post->userId]);
        }
    }

    /**
     * Adds/removes a visible thread's contribution to member counters.
     */
    private function adjustMemberCounts(Thread $thread, int $sign): void
    {
        $countsMessages = $this->nodes->find($thread->nodeId)->countMessages ?? true;
        if ($countsMessages) {
            foreach ($this->db->pairs("SELECT user_id, COUNT(*) FROM posts WHERE thread_id = ? AND state = 'visible' AND user_id > 0 GROUP BY user_id", [$thread->id]) as $userId => $count) {
                $delta = $sign * (int) $count;
                $this->db->execute('UPDATE users SET message_count = CASE WHEN message_count + ? < 0 THEN 0 ELSE message_count + ? END WHERE id = ?', [$delta, $delta, (int) $userId]);
            }
        }
        if ($thread->userId > 0) {
            $this->db->execute('UPDATE users SET thread_count = CASE WHEN thread_count + ? < 0 THEN 0 ELSE thread_count + ? END WHERE id = ?', [$sign, $sign, $thread->userId]);
        }
        $this->questions->threadVisibilityChanged($thread, $sign);
    }

    private function recordDeletion(Visitor $visitor, string $type, int $id, string $reason): void
    {
        $this->db->upsert('deletion_log', [
            'content_type' => $type,
            'content_id' => $id,
            'user_id' => $visitor->id,
            'username' => $visitor->username,
            'reason' => mb_substr(Str::clean($reason, multiline: false), 0, 255),
            'deleted_at' => $this->clock->timestamp(),
        ], ['content_type', 'content_id']);
    }

    private function require(Visitor $visitor, Permission $permission, int $nodeId): void
    {
        if (!$visitor->can($permission, $nodeId)) {
            throw new ForbiddenException();
        }
    }
}
