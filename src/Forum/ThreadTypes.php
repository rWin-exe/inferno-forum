<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Moderation\ModerationLog;
use Inferno\Webhook\ContentChanges;

/**
 * Turns threads into another kind: when a moderator says so, or when they
 * move to a forum that holds one kind only.
 *
 * Nothing is lost on the way. The solution of a question and the votes for a
 * suggestion are kept, count only while the thread is of that kind, and are
 * back when it becomes one again.
 */
final readonly class ThreadTypes
{
    public function __construct(
        private Connection $db,
        private ForumPolicy $policy,
        private ThreadRepository $threads,
        private QuestionService $questions,
        private SuggestionService $suggestions,
        private ModerationLog $log,
        private ContentChanges $changes,
    ) {
    }

    public function change(Visitor $visitor, Thread $thread, ThreadType $type): void
    {
        if (!$this->policy->canChangeThreadType($visitor, $thread)) {
            throw new ForbiddenException();
        }
        if ($type === $thread->type) {
            return;
        }
        $this->changes->thread($thread);
        $this->db->transaction(function () use ($visitor, $thread, $type): void {
            $this->apply($thread, $type);
            $this->log->record($visitor, 'thread_type_' . $type->value, 'thread', $thread->id, $thread->title, $thread->userId);
        });
        $this->questions->typeChanged($thread);
    }

    /** A thread came to this forum: where every thread is of one kind, it becomes one as well. */
    public function follow(int $threadId, Node $node): void
    {
        $type = $node->mode->fixedType();
        $thread = $type === null ? null : $this->threads->find($threadId);
        if ($type !== null && $thread !== null && $thread->type !== $type) {
            $this->apply($thread, $type);
        }
    }

    /** The change itself, as part of the caller's transaction. */
    private function apply(Thread $thread, ThreadType $type): void
    {
        if ($thread->isVisible()) {
            $this->questions->threadVisibilityChanged($thread, -1);
        }
        $this->db->update('threads', [
            'thread_type' => $type->value,
            'suggestion_status' => $type === ThreadType::Suggestion ? $this->suggestions->lastStatus($thread->id)->value : '',
        ], ['id' => $thread->id]);
        $after = $this->threads->find($thread->id);
        if ($after !== null && $after->isVisible()) {
            $this->questions->threadVisibilityChanged($after, +1);
        }
    }
}
