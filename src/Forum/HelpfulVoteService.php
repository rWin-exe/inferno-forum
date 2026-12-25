<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\I18n\Translator;
use Inferno\Kernel\Clock;
use Inferno\Security\RateLimiter;
use Time\Duration;

/**
 * Helpful votes: in question threads, members mark the replies that helped
 * them. One vote per member and reply, never on one's own post or on the
 * question itself; who voted stays private, only the count is shown. The
 * count is recomputed from post_votes in the same transaction, so it can't
 * drift, and the author's standing as an expert follows.
 */
final readonly class HelpfulVoteService
{
    public function __construct(
        private Connection $db,
        private Clock $clock,
        private ForumPolicy $policy,
        private RateLimiter $limiter,
        private ExpertService $experts,
        private Translator $translator,
        private ThreadHighlights $highlights,
    ) {
    }

    /**
     * Votes a reply helpful, or takes the vote back.
     *
     * @return array{voted: bool, count: int}
     */
    public function vote(Visitor $visitor, Post $post, Thread $thread, bool $helpful): array
    {
        $user = $visitor->requireMember();
        if (!$this->policy->canVoteAnswer($visitor, $post, $thread)) {
            throw new ForbiddenException();
        }
        $wait = $this->limiter->hit(RateLimiter::bucket('helpful-vote', (string) $user->id), 60, Duration::fromMinutes(10));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->translator->get('questions.vote_flood'));
        }

        [$changed, $count] = $this->db->transaction(function (Connection $db) use ($post, $user, $helpful): array {
            $changed = $helpful
                ? $db->insertIgnore('post_votes', ['post_id' => $post->id, 'user_id' => $user->id, 'created_at' => $this->clock->timestamp()], ['post_id', 'user_id'])
                : $db->delete('post_votes', ['post_id' => $post->id, 'user_id' => $user->id]) > 0;
            $count = (int) $db->scalar('SELECT COUNT(*) FROM post_votes WHERE post_id = ?', [$post->id]);
            $db->update('posts', ['vote_count' => $count], ['id' => $post->id]);
            return [$changed, $count];
        });
        if ($changed) {
            $this->highlights->forget($thread->id);
        }
        if ($changed && $post->userId > 0) {
            $this->experts->refresh($thread->nodeId, $post->userId);
        }
        return ['voted' => $helpful, 'count' => $count];
    }

    /**
     * The replies among these the member voted helpful.
     *
     * @param list<int> $postIds
     * @return array<int, true>
     */
    public function votedOn(int $userId, array $postIds): array
    {
        if ($userId === 0 || $postIds === []) {
            return [];
        }
        return array_fill_keys(array_map(intval(...), $this->db->column('SELECT post_id FROM post_votes WHERE user_id = ? AND post_id IN (?)', [$userId, $postIds])), true);
    }

    /** The member's votes are withdrawn (their account is erased, or was a spammer's); the counts follow. */
    public function withdrawAll(int $userId): int
    {
        $postIds = $this->db->ints('SELECT post_id FROM post_votes WHERE user_id = ?', [$userId]);
        $this->db->delete('post_votes', ['user_id' => $userId]);
        foreach (array_chunk($postIds, 500) as $chunk) {
            $this->db->execute('UPDATE posts SET vote_count = (SELECT COUNT(*) FROM post_votes v WHERE v.post_id = posts.id) WHERE id IN (?)', [$chunk]);
        }
        return count($postIds);
    }
}
