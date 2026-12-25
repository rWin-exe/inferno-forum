<?php

declare(strict_types=1);

namespace Inferno\Poll;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Thread;
use Inferno\Http\Exception\ConflictException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\View\Runtime;

/**
 * Polls on threads: creating, editing, voting and closing.
 *
 * Every vote change locks the poll row first (by updating it), so two
 * requests from the same member cannot both count as a first vote.
 */
final readonly class PollService
{
    public function __construct(
        private Connection $db,
        private Clock $clock,
        private ForumPolicy $policy,
    ) {
    }

    public function find(int $threadId): ?Poll
    {
        $row = $this->db->first('SELECT * FROM polls WHERE thread_id = ?', [$threadId]);
        if ($row === null) {
            return null;
        }
        $options = array_map(
            static fn (array $o): PollOption => new PollOption((int) $o['id'], (string) $o['label'], (int) $o['vote_count']),
            $this->db->select('SELECT id, label, vote_count FROM poll_options WHERE thread_id = ? ORDER BY display_order, id', [$threadId]),
        );
        return new Poll(
            threadId: (int) $row['thread_id'],
            question: (string) $row['question'],
            maxChoices: (int) $row['max_choices'],
            changeVote: (bool) $row['change_vote'],
            results: PollResults::tryFrom((string) $row['results']) ?? PollResults::Always,
            closeAt: (int) $row['close_at'],
            voterCount: (int) $row['voter_count'],
            createdAt: (int) $row['created_at'],
            options: $options,
        );
    }

    /**
     * The options a member voted for.
     *
     * @return list<int>
     */
    public function choicesOf(int $threadId, int $userId): array
    {
        if ($userId === 0) {
            return [];
        }
        return array_map(intval(...), $this->db->column(
            'SELECT option_id FROM poll_votes WHERE thread_id = ? AND user_id = ? ORDER BY option_id',
            [$threadId, $userId],
        ));
    }

    public function view(Visitor $visitor, Thread $thread): ?PollView
    {
        $poll = $this->find($thread->id);
        if ($poll === null) {
            return null;
        }
        $choices = $this->choicesOf($thread->id, $visitor->id);
        $mayVote = $this->policy->canVoteInPoll($visitor, $thread, $poll);
        return new PollView(
            poll: $poll,
            choices: $choices,
            isClosed: $poll->isClosed($this->clock->timestamp()),
            canVote: $mayVote && ($choices === [] || $poll->changeVote),
            canChangeVote: $mayVote && $choices !== [] && $poll->changeVote,
            showResults: $this->policy->canSeePollResults($thread, $poll, $choices !== []),
            canManage: $this->policy->canManagePoll($visitor, $thread),
        );
    }

    public function create(int $threadId, PollInput $input): void
    {
        $now = $this->clock->timestamp();
        $this->db->transaction(function (Connection $db) use ($threadId, $input, $now): void {
            $db->insert('polls', [
                'thread_id' => $threadId,
                'question' => $input->question,
                'max_choices' => $input->maxChoices,
                'change_vote' => $input->changeVote,
                'results' => $input->results->value,
                'close_at' => $input->closeInDays !== null && $input->closeInDays > 0 ? $now + $input->closeInDays * 86_400 : 0,
                'created_at' => $now,
            ], idColumn: null);
            foreach ($input->newOptions as $order => $label) {
                $db->insert('poll_options', ['thread_id' => $threadId, 'display_order' => $order, 'label' => $label]);
            }
            $db->update('threads', ['has_poll' => true], ['id' => $threadId]);
        });
    }

    /**
     * Updates the question, settings and options. Options left out of the
     * input are removed together with their votes.
     */
    public function update(Poll $poll, PollInput $input): void
    {
        $now = $this->clock->timestamp();
        $this->db->transaction(function (Connection $db) use ($poll, $input, $now): void {
            $values = [
                'question' => $input->question,
                'max_choices' => $input->maxChoices,
                'change_vote' => $input->changeVote,
                'results' => $input->results->value,
            ];
            if ($input->closeInDays !== null) {
                $values['close_at'] = $input->closeInDays === 0 ? 0 : $now + $input->closeInDays * 86_400;
            }
            $db->update('polls', $values, ['thread_id' => $poll->threadId]);

            $order = 0;
            foreach ($poll->options as $option) {
                if (isset($input->existingOptions[$option->id])) {
                    $db->update('poll_options', ['label' => $input->existingOptions[$option->id], 'display_order' => $order++], ['id' => $option->id]);
                } else {
                    $db->delete('poll_votes', ['option_id' => $option->id]);
                    $db->delete('poll_options', ['id' => $option->id]);
                }
            }
            foreach ($input->newOptions as $label) {
                $db->insert('poll_options', ['thread_id' => $poll->threadId, 'display_order' => $order++, 'label' => $label]);
            }
            $db->execute(
                'UPDATE polls SET voter_count = (SELECT COUNT(DISTINCT user_id) FROM poll_votes WHERE thread_id = ?) WHERE thread_id = ?',
                [$poll->threadId, $poll->threadId],
            );
        });
    }

    /**
     * Records a member's vote, replacing an earlier one if the poll allows it.
     *
     * @param list<int> $optionIds
     */
    public function vote(Poll $poll, int $userId, array $optionIds): void
    {
        $optionIds = array_values(array_unique($optionIds));
        if ($optionIds === [] || array_any($optionIds, static fn (int $id): bool => $poll->option($id) === null)) {
            throw new ValidationException(['choice' => Runtime::translator()->get('polls.error_choose')]);
        }
        if (count($optionIds) > $poll->choiceLimit()) {
            throw new ValidationException(['choice' => Runtime::translator()->get('polls.error_too_many', ['max' => $poll->choiceLimit()])]);
        }

        $now = $this->clock->timestamp();
        $this->db->transaction(function (Connection $db) use ($poll, $userId, $optionIds, $now): void {
            $db->execute('UPDATE polls SET voter_count = voter_count WHERE thread_id = ?', [$poll->threadId]);
            $previous = $this->choicesOf($poll->threadId, $userId);
            if ($previous !== [] && !$poll->changeVote) {
                throw new ConflictException(Runtime::translator()->get('polls.error_already_voted'));
            }
            $this->removeVotes($db, $poll->threadId, $userId, $previous);
            foreach ($optionIds as $optionId) {
                $db->insert('poll_votes', ['thread_id' => $poll->threadId, 'user_id' => $userId, 'option_id' => $optionId, 'voted_at' => $now], idColumn: null);
            }
            $db->execute('UPDATE poll_options SET vote_count = vote_count + 1 WHERE id IN (?)', [$optionIds]);
            if ($previous === []) {
                $db->execute('UPDATE polls SET voter_count = voter_count + 1 WHERE thread_id = ?', [$poll->threadId]);
            }
        });
    }

    public function withdraw(Poll $poll, int $userId): void
    {
        $this->db->transaction(function (Connection $db) use ($poll, $userId): void {
            $db->execute('UPDATE polls SET voter_count = voter_count WHERE thread_id = ?', [$poll->threadId]);
            $previous = $this->choicesOf($poll->threadId, $userId);
            if ($previous !== []) {
                $this->removeVotes($db, $poll->threadId, $userId, $previous);
                $db->execute('UPDATE polls SET voter_count = voter_count - 1 WHERE thread_id = ? AND voter_count > 0', [$poll->threadId]);
            }
        });
    }

    /** Closes the poll now, or reopens it without an end date. */
    public function setClosed(Poll $poll, bool $closed): void
    {
        $this->db->update('polls', ['close_at' => $closed ? $this->clock->timestamp() : 0], ['thread_id' => $poll->threadId]);
    }

    public function delete(int $threadId): void
    {
        $this->db->transaction(function (Connection $db) use ($threadId): void {
            foreach (['poll_votes', 'poll_options', 'polls'] as $table) {
                $db->delete($table, ['thread_id' => $threadId]);
            }
            $db->update('threads', ['has_poll' => false], ['id' => $threadId]);
        });
    }

    /**
     * @param list<int> $optionIds
     */
    private function removeVotes(Connection $db, int $threadId, int $userId, array $optionIds): void
    {
        if ($optionIds === []) {
            return;
        }
        $db->delete('poll_votes', ['thread_id' => $threadId, 'user_id' => $userId]);
        $db->execute('UPDATE poll_options SET vote_count = vote_count - 1 WHERE id IN (?) AND vote_count > 0', [$optionIds]);
    }
}
