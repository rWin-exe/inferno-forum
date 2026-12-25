<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Moderation\ModerationLog;
use Inferno\Webhook\ContentChanges;

/**
 * Question threads: marking the reply that solves a question, and the
 * solution counts on member profiles.
 *
 * A member's solution count includes solutions in visible threads only,
 * and never answers to their own questions. Every change to a solution,
 * and to the visibility of a solved thread, keeps the count in step; the
 * member counter rebuild tool recomputes it from scratch.
 */
final readonly class QuestionService
{
    public function __construct(
        private Connection $db,
        private ForumPolicy $policy,
        private AlertService $alerts,
        private ModerationLog $log,
        private ExpertService $experts,
        private ContentChanges $changes,
    ) {
    }

    public function markSolution(Visitor $visitor, Thread $thread, Post $post): void
    {
        if (!$this->policy->canMarkSolution($visitor, $thread)
            || $post->threadId !== $thread->id
            || $post->id === $thread->firstPostId
            || $post->state !== ContentState::Visible) {
            throw new ForbiddenException();
        }
        if ($post->id === $thread->solutionPostId) {
            return;
        }
        $this->db->transaction(function (Connection $db) use ($visitor, $thread, $post): void {
            $this->setSolution($db, $thread, $post->id);
            if ($visitor->id !== $thread->userId) {
                $this->log->record($visitor, 'solution_mark', 'post', $post->id, $thread->title, $post->userId);
            }
        });
        $this->alerts->send($post->userId, $visitor->user?->summary(), AlertType::Solution, 'post', $post->id, ['title' => $thread->title]);
        $this->refreshExperts($thread, $thread->solutionPostId, $post->id);
    }

    public function unmarkSolution(Visitor $visitor, Thread $thread): void
    {
        if (!$this->policy->canMarkSolution($visitor, $thread)) {
            throw new ForbiddenException();
        }
        if ($thread->solutionPostId === 0) {
            return;
        }
        $this->db->transaction(function (Connection $db) use ($visitor, $thread): void {
            $previous = $thread->solutionPostId;
            $this->setSolution($db, $thread, 0);
            if ($visitor->id !== $thread->userId) {
                $this->log->record($visitor, 'solution_unmark', 'post', $previous, $thread->title);
            }
        });
        $this->refreshExperts($thread, $thread->solutionPostId);
    }

    /** The thread became a question, or stopped being one: so its solution counts for its author, or no longer does. */
    public function typeChanged(Thread $thread): void
    {
        $this->refreshExperts($thread, $thread->solutionPostId);
    }

    /**
     * A post is about to be deleted or purged: if it is the solution, the
     * question is unsolved again. Call it before the post row disappears.
     */
    public function beforePostRemoved(Thread $thread, int $postId): void
    {
        if ($thread->solutionPostId !== 0 && $thread->solutionPostId === $postId) {
            $this->setSolution($this->db, $thread, 0);
        }
    }

    /**
     * A solved thread became visible (+1) or stopped being visible (-1).
     */
    public function threadVisibilityChanged(Thread $thread, int $sign): void
    {
        $author = $this->countedAuthor($thread, $thread->solutionPostId);
        if ($author !== 0) {
            $this->adjust($author, $sign);
        }
    }

    /** The authors of the solutions before and after a change may have become, or stopped being, experts. */
    private function refreshExperts(Thread $thread, int ...$postIds): void
    {
        $authors = array_map(intval(...), $this->db->column('SELECT DISTINCT user_id FROM posts WHERE id IN (?)', [array_values(array_filter($postIds))]));
        foreach ($authors as $userId) {
            if ($userId > 0 && $userId !== $thread->userId) {
                $this->experts->refresh($thread->nodeId, $userId);
            }
        }
    }

    private function setSolution(Connection $db, Thread $thread, int $postId): void
    {
        if ($postId === $thread->solutionPostId) {
            return;
        }
        $counts = $thread->state === ContentState::Visible;
        $previous = $counts ? $this->countedAuthor($thread, $thread->solutionPostId) : 0;
        $this->changes->thread($thread);
        $db->update('threads', ['solution_post_id' => $postId], ['id' => $thread->id]);
        $next = $counts ? $this->countedAuthor($thread, $postId) : 0;
        if ($previous !== 0) {
            $this->adjust($previous, -1);
        }
        if ($next !== 0) {
            $this->adjust($next, +1);
        }
    }

    /** The member whose count a solution affects; answers to one's own question do not count. */
    private function countedAuthor(Thread $thread, int $postId): int
    {
        if ($postId === 0 || $thread->type !== ThreadType::Question) {
            return 0;
        }
        $userId = (int) $this->db->scalar('SELECT user_id FROM posts WHERE id = ?', [$postId]);
        return $userId > 0 && $userId !== $thread->userId ? $userId : 0;
    }

    private function adjust(int $userId, int $delta): void
    {
        $this->db->execute(
            'UPDATE users SET solution_count = CASE WHEN solution_count + ? < 0 THEN 0 ELSE solution_count + ? END WHERE id = ?',
            [$delta, $delta, $userId],
        );
    }
}
