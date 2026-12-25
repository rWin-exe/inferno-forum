<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\HttpException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\Moderation\ModerationLog;
use Inferno\Queue\Handlers\SuggestionNews;
use Inferno\Queue\JobQueue;
use Inferno\Security\RateLimiter;
use Inferno\Support\Str;
use Inferno\View\Runtime;
use Inferno\Webhook\ContentChanges;
use Time\Duration;

/**
 * Suggestions: threads members support with a vote, and which the team
 * answers with a status.
 *
 * One vote per member, never for one's own suggestion, and only for: there
 * are no votes against. Who voted stays private. threads.vote_count is
 * recomputed from thread_votes in the transaction that changes them, so it
 * cannot drift. A forum can limit how many open suggestions a member supports
 * at a time; once one is done or declined, its vote is free again.
 *
 * A duplicate passes its supporters and its author on to the original. Those
 * votes remember where they came from, so that reopening the duplicate takes
 * them back.
 */
final readonly class SuggestionService
{
    public const int NOTE_MAX = 1000;
    /** How far a chain of duplicates is followed. */
    private const int MAX_CHAIN = 20;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private ForumPolicy $policy,
        private ThreadRepository $threads,
        private NodeRepository $nodes,
        private ThreadEvents $events,
        private ModerationLog $log,
        private RateLimiter $limiter,
        private JobQueue $queue,
        private ContentChanges $changes,
    ) {
    }

    /**
     * Supports a suggestion, or takes the support back.
     *
     * @return array{voted: bool, count: int, left: int|null} left: how many
     *         more the member may support in this forum, null for any number
     */
    public function vote(Visitor $visitor, Thread $thread, bool $support): array
    {
        $user = $visitor->requireMember();
        if (!$this->policy->canVoteSuggestion($visitor, $thread)) {
            throw new ForbiddenException();
        }
        $wait = $this->limiter->hit(RateLimiter::bucket('suggestion-vote', (string) $user->id), 60, Duration::fromMinutes(10));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, Runtime::translator()->get('questions.vote_flood'));
        }
        $limit = $this->nodes->find($thread->nodeId)->voteLimit ?? 0;
        $count = $this->db->transaction(function (Connection $db) use ($user, $thread, $support, $limit): int {
            $this->lock($thread->id);
            if (!$support) {
                $db->delete('thread_votes', ['thread_id' => $thread->id, 'user_id' => $user->id]);
            } elseif ($db->scalar('SELECT 1 FROM thread_votes WHERE thread_id = ? AND user_id = ?', [$thread->id, $user->id]) === null) {
                if ($limit > 0) {
                    // Two votes at once cannot both take the last one that is left.
                    $db->scalar('SELECT id FROM users WHERE id = ?' . $db->dialect->lockRows(), [$user->id]);
                    if ($this->supported($user->id, $thread->nodeId) >= $limit) {
                        throw new HttpException(409, Runtime::translator()->get('suggestions.no_votes_left', ['limit' => $limit]), fixedCode: 'vote_limit');
                    }
                }
                $db->insertIgnore('thread_votes', ['thread_id' => $thread->id, 'user_id' => $user->id, 'via_thread_id' => 0, 'created_at' => $this->clock->timestamp()], ['thread_id', 'user_id']);
            }
            return $this->recount($thread->id);
        });
        return ['voted' => $support, 'count' => $count, 'left' => $limit > 0 ? max(0, $limit - $this->supported($user->id, $thread->nodeId)) : null];
    }

    public function hasVoted(int $userId, int $threadId): bool
    {
        return $userId > 0 && $this->db->scalar('SELECT 1 FROM thread_votes WHERE thread_id = ? AND user_id = ?', [$threadId, $userId]) !== null;
    }

    /** How many more suggestions of the forum the visitor may support right now; null for any number. */
    public function votesLeft(Visitor $visitor, Node $node): ?int
    {
        return $node->voteLimit === 0 || $visitor->isGuest ? null : max(0, $node->voteLimit - $this->supported($visitor->id, $node->id));
    }

    /**
     * How many threads of each status a forum lists; '' counts those that
     * are no suggestions.
     *
     * @param list<ContentState> $states
     * @return array<string, int>
     */
    public function counts(int $nodeId, array $states): array
    {
        $counts = [];
        foreach ($this->db->select(
            'SELECT suggestion_status, COUNT(*) AS n FROM threads WHERE node_id = ? AND state IN (?) GROUP BY suggestion_status',
            [$nodeId, array_map(static fn (ContentState $state): string => $state->value, $states)],
        ) as $row) {
            $counts[(string) $row['suggestion_status']] = (int) $row['n'];
        }
        return $counts;
    }

    /**
     * The team's word on a suggestion: a status with an optional note, and
     * for a duplicate the suggestion that it repeats. Its author, whoever
     * supports or watches it hear of a new status; a changed note alone
     * corrects the note without telling anyone.
     *
     * @param bool $announce whether to tell them
     */
    public function setStatus(Visitor $visitor, Thread $thread, SuggestionStatus $status, string $note = '', ?Thread $original = null, bool $announce = true): void
    {
        if (!$this->policy->canSetSuggestionStatus($visitor, $thread)) {
            throw new ForbiddenException();
        }
        $note = trim(Str::clean($note));
        if (Str::length($note) > self::NOTE_MAX) {
            throw new ValidationException(['note' => Runtime::translator()->get('validation.max_length', ['max' => self::NOTE_MAX])]);
        }
        $original = $status === SuggestionStatus::Duplicate ? $this->originalFor($visitor, $thread, $original) : null;
        $originalId = $original->id ?? 0;
        if ($status === $thread->suggestionStatus && $originalId === $thread->duplicateOf) {
            $this->reviseNote($visitor, $thread, $note);
            return;
        }
        $this->db->transaction(function (Connection $db) use ($visitor, $thread, $status, $note, $original, $originalId): void {
            $this->lock($thread->id, $originalId);
            $this->changes->thread($thread);
            $db->update('threads', ['suggestion_status' => $status->value, 'duplicate_of' => $originalId], ['id' => $thread->id]);
            $this->passOn($thread->id);
            $this->events->record($thread->id, 'status', $visitor->id, [
                'status' => $status->value,
                ...($note !== '' ? ['note' => $note] : []),
                ...($original !== null ? ['thread_id' => $original->id, 'title' => $original->title, 'node_id' => $original->nodeId, 'open' => $original->isVisible()] : []),
            ]);
            $this->log->record($visitor, 'suggestion_status', 'thread', $thread->id, $thread->title, $thread->userId, ['suggestion_status' => $status->value]);
        });
        if ($announce) {
            SuggestionNews::queue($this->queue, $thread->id, $status, $visitor->id);
        }
    }

    /** What the team said with the current status, if it said it here (an import brings only the status). */
    public function answer(Thread $thread): ?ThreadEvent
    {
        $event = $thread->isSuggestion() ? $this->events->latest($thread->id, 'status') : null;
        return $event !== null && $event->string('status') === $thread->suggestionStatus->value ? $event : null;
    }

    /** The status a thread had when it last was a suggestion. */
    public function lastStatus(int $threadId): SuggestionStatus
    {
        $event = $this->events->latest($threadId, 'status');
        return SuggestionStatus::tryFrom($event?->string('status') ?? '') ?? SuggestionStatus::Open;
    }

    /**
     * The suggestions that repeat this one.
     *
     * @return list<Thread> oldest first
     */
    public function duplicates(Thread $thread, int $limit = 10): array
    {
        return array_map(Thread::fromRow(...), $this->db->select(
            "SELECT * FROM threads WHERE duplicate_of = ? AND suggestion_status = 'duplicate' AND state = 'visible' ORDER BY id LIMIT " . $limit,
            [$thread->id],
        ));
    }

    /**
     * Everything posted in $from went to another thread, and $from is about
     * to go: who supported it, and who suggested it, supports that thread
     * from now on, and its duplicates are duplicates of that thread. Part of
     * the merge's transaction; settle() finishes the work once the thread's
     * starter is known.
     */
    public function carry(Thread $from, int $toId): void
    {
        // What $from passed on to its original stays there for good.
        $this->db->update('thread_votes', ['via_thread_id' => 0], ['via_thread_id' => $from->id]);
        $votes = [];
        foreach ($this->db->select('SELECT user_id, via_thread_id, created_at FROM thread_votes WHERE thread_id = ?', [$from->id]) as $vote) {
            $votes[(int) $vote['user_id']] = ['via' => (int) $vote['via_thread_id'], 'at' => (int) $vote['created_at']];
        }
        if ($from->isSuggestion() && $from->userId > 0) {
            $votes[$from->userId] ??= ['via' => 0, 'at' => $from->createdAt];
        }
        $this->add($toId, $votes);
        $this->db->delete('thread_votes', ['thread_id' => $from->id]);
        // An original that went into its own duplicate: that takes its place.
        $this->db->update('threads', ['suggestion_status' => $from->suggestionStatus->value, 'duplicate_of' => $from->duplicateOf], ['id' => $toId, 'duplicate_of' => $from->id]);
        $this->db->update('threads', ['duplicate_of' => $toId], ['duplicate_of' => $from->id]);
    }

    /**
     * After posts moved into or out of a thread, it may start with somebody
     * else's: they do not support their own suggestion, while whoever
     * started it before, and still has that post in it, now does.
     */
    public function settle(Thread $before, int $threadId, bool $keptItsPosts): void
    {
        $after = $this->threads->find($threadId);
        if ($after === null || (!$after->isSuggestion() && $after->voteCount === 0 && $this->db->scalar('SELECT 1 FROM thread_votes WHERE thread_id = ? LIMIT 1', [$threadId]) === null)) {
            return;
        }
        if ($keptItsPosts && $before->isSuggestion() && $before->userId > 0 && $before->userId !== $after->userId) {
            $this->add($threadId, [$before->userId => ['via' => 0, 'at' => $before->createdAt]]);
        }
        if ($after->userId > 0) {
            $this->db->delete('thread_votes', ['thread_id' => $threadId, 'user_id' => $after->userId]);
        }
        $this->recount($threadId);
        $this->passOn($threadId);
    }

    /** The member's votes are withdrawn (their account is erased, or was a spammer's); the counts follow. */
    public function withdrawAll(int $userId): int
    {
        $threadIds = $this->db->ints('SELECT thread_id FROM thread_votes WHERE user_id = ?', [$userId]);
        $this->db->delete('thread_votes', ['user_id' => $userId]);
        foreach (array_chunk($threadIds, 500) as $chunk) {
            $this->db->execute('UPDATE threads SET vote_count = (SELECT COUNT(*) FROM thread_votes v WHERE v.thread_id = threads.id) WHERE id IN (?)', [$chunk]);
        }
        return count($threadIds);
    }

    /** How many suggestions of the forum the member supports that are still open to votes. */
    private function supported(int $userId, int $nodeId): int
    {
        return (int) $this->db->scalar(
            "SELECT COUNT(*) FROM thread_votes v INNER JOIN threads t ON t.id = v.thread_id
              WHERE v.user_id = ? AND t.node_id = ? AND t.thread_type = 'suggestion' AND t.state = 'visible' AND t.suggestion_status IN (?)",
            [$userId, $nodeId, SuggestionStatus::active()],
        );
    }

    /**
     * The suggestion that a duplicate repeats: the one chosen or, where that
     * is a duplicate itself, the one it repeats.
     */
    private function originalFor(Visitor $visitor, Thread $thread, ?Thread $original): Thread
    {
        $error = null;
        for ($step = 0; $original !== null && $original->suggestionStatus === SuggestionStatus::Duplicate && $original->isSuggestion() && $original->duplicateOf !== 0; $step++) {
            if ($step === self::MAX_CHAIN || $original->duplicateOf === $thread->id) {
                $error = 'suggestions.error_circle';
                break;
            }
            $original = $this->threads->find($original->duplicateOf);
        }
        $error ??= match (true) {
            $original === null => 'suggestions.error_original',
            $original->id === $thread->id => 'suggestions.error_same',
            !$original->isSuggestion() || !$original->isVisible() || !$this->policy->canViewThread($visitor, $original) => 'suggestions.error_no_suggestion',
            default => null,
        };
        if ($error !== null || $original === null) {
            throw new ValidationException(['original' => Runtime::translator()->get($error ?? 'suggestions.error_original')]);
        }
        return $original;
    }

    /** The status stays, but its note changed: corrected in place, and nobody is told. */
    private function reviseNote(Visitor $visitor, Thread $thread, string $note): void
    {
        $event = $this->answer($thread);
        if (($event?->string('note') ?? '') === $note) {
            return;
        }
        $this->db->transaction(function () use ($visitor, $thread, $note, $event): void {
            if ($event === null) {
                $this->events->record($thread->id, 'status', $visitor->id, ['status' => $thread->suggestionStatus->value, 'note' => $note]);
            } else {
                $data = $event->data;
                unset($data['note']);
                $this->events->revise($event, [...$data, ...($note !== '' ? ['note' => $note] : [])]);
            }
            $this->log->record($visitor, 'suggestion_note', 'thread', $thread->id, $thread->title, $thread->userId);
        });
    }

    /**
     * Gives the original of a duplicate the duplicate's supporters and its
     * author, or takes them back where the thread is no duplicate (any more).
     * What this changes on another duplicate goes on from there.
     *
     * @param array<int, true> $seen threads this has been through already
     */
    private function passOn(int $threadId, array $seen = []): void
    {
        $thread = isset($seen[$threadId]) || count($seen) >= self::MAX_CHAIN ? null : $this->threads->find($threadId);
        if ($thread === null) {
            return;
        }
        $seen[$threadId] = true;
        $originalId = $thread->isSuggestion() && $thread->suggestionStatus === SuggestionStatus::Duplicate ? $thread->duplicateOf : 0;
        $changed = [];
        foreach ($this->db->ints('SELECT DISTINCT thread_id FROM thread_votes WHERE via_thread_id = ? AND thread_id <> ?', [$threadId, $originalId]) as $formerId) {
            $this->db->delete('thread_votes', ['thread_id' => $formerId, 'via_thread_id' => $threadId]);
            $changed[] = $formerId;
        }
        $original = $originalId === 0 ? null : $this->threads->find($originalId);
        if ($original !== null) {
            $this->lock($originalId);
            $votes = [];
            foreach ($this->db->select('SELECT user_id, created_at FROM thread_votes WHERE thread_id = ?', [$threadId]) as $vote) {
                $votes[(int) $vote['user_id']] = ['via' => $threadId, 'at' => (int) $vote['created_at']];
            }
            if ($thread->userId > 0) {
                $votes[$thread->userId] = ['via' => $threadId, 'at' => $thread->createdAt];
            }
            // Nobody supports their own suggestion, not even through somebody else's.
            unset($votes[$original->userId]);
            $passed = $this->db->ints('SELECT user_id FROM thread_votes WHERE thread_id = ? AND via_thread_id = ?', [$originalId, $threadId]);
            foreach (array_chunk(array_values(array_diff($passed, array_keys($votes))), 500) as $gone) {
                $this->db->execute('DELETE FROM thread_votes WHERE thread_id = ? AND via_thread_id = ? AND user_id IN (?)', [$originalId, $threadId, $gone]);
            }
            $this->add($originalId, $votes);
            $changed[] = $originalId;
        }
        foreach ($changed as $id) {
            $this->recount($id);
            $this->passOn($id, $seen);
        }
    }

    /**
     * Adds votes of members who do not support the thread yet.
     *
     * @param array<int, array{via: int, at: int}> $votes by member
     */
    private function add(int $threadId, array $votes): void
    {
        foreach ($this->db->ints('SELECT user_id FROM thread_votes WHERE thread_id = ?', [$threadId]) as $userId) {
            unset($votes[$userId]);
        }
        $rows = [];
        foreach ($votes as $userId => $vote) {
            $rows[] = ['thread_id' => $threadId, 'user_id' => $userId, 'via_thread_id' => $vote['via'], 'created_at' => $vote['at']];
        }
        $this->db->insertMany('thread_votes', $rows);
    }

    private function recount(int $threadId): int
    {
        $count = (int) $this->db->scalar('SELECT COUNT(*) FROM thread_votes WHERE thread_id = ?', [$threadId]);
        $this->db->update('threads', ['vote_count' => $count], ['id' => $threadId]);
        return $count;
    }

    /** Votes for these threads wait until this transaction is done; always in the same order, so that two never wait for each other. */
    private function lock(int ...$threadIds): void
    {
        sort($threadIds);
        foreach (array_filter($threadIds) as $id) {
            $this->db->scalar('SELECT id FROM threads WHERE id = ?' . $this->db->dialect->lockRows(), [$id]);
        }
    }
}
