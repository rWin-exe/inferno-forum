<?php

declare(strict_types=1);

namespace Inferno\Reaction;

use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Post;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadHighlights;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\NotFoundException;
use Inferno\Kernel\Clock;
use Inferno\User\User;

/**
 * Adds, changes or removes a member's reaction on a post. The post's
 * per-reaction counts and score are recomputed from post_reactions inside
 * the transaction, so they can never drift.
 */
final readonly class ReactionService
{
    /** Reactions read to name the latest and show their emoji; beyond them they are only counted. */
    private const int ALERT_SAMPLE = 50;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private ReactionRepository $reactions,
        private AlertService $alerts,
        private ForumPolicy $policy,
        private ThreadHighlights $highlights,
    ) {
    }

    /**
     * Toggles, as the reaction bar does: reacting with the current reaction
     * removes it. A retired reaction can only be removed.
     *
     * @return array{reaction_id: ?int, counts: array<int, int>, score: int}
     */
    public function react(Visitor $visitor, Post $post, Thread $thread, int $reactionId): array
    {
        return $this->change($visitor, $post, $thread, $reactionId, toggle: true);
    }

    /**
     * Gives the reaction, replacing the member's previous one; giving the
     * same reaction again changes nothing.
     *
     * @return array{reaction_id: ?int, counts: array<int, int>, score: int}
     */
    public function set(Visitor $visitor, Post $post, Thread $thread, int $reactionId): array
    {
        return $this->change($visitor, $post, $thread, $reactionId, toggle: false);
    }

    /**
     * Takes back the member's reaction, if there is one.
     *
     * @return array{reaction_id: ?int, counts: array<int, int>, score: int}
     */
    public function remove(Visitor $visitor, Post $post, Thread $thread): array
    {
        return $this->change($visitor, $post, $thread, null, toggle: false);
    }

    /**
     * @param ?int $reactionId the reaction to give, or null to take the member's back
     * @return array{reaction_id: ?int, counts: array<int, int>, score: int}
     */
    private function change(Visitor $visitor, Post $post, Thread $thread, ?int $reactionId, bool $toggle): array
    {
        $user = $visitor->requireMember();
        if (!$this->policy->canReact($visitor, $post, $thread)) {
            throw new ForbiddenException();
        }
        $reaction = $reactionId === null ? null : ($this->reactions->all()[$reactionId] ?? throw new NotFoundException());

        $result = $this->db->transaction(function (Connection $db) use ($user, $post, $reaction, $toggle): array {
            $existing = $db->scalar('SELECT reaction_id FROM post_reactions WHERE post_id = ? AND user_id = ?', [$post->id, $user->id]);
            $existing = $existing === null ? null : (int) $existing;
            $target = $reaction === null || ($toggle && $existing === $reaction->id) ? null : $reaction->id;
            if ($target === $existing) {
                [$counts, $score] = $this->recount($post->id);
                return ['reaction_id' => $existing, 'counts' => $counts, 'score' => $score, 'changed' => false];
            }
            // A retired reaction can't be given any more, only taken back.
            if ($reaction !== null && $target !== null && !$reaction->isActive) {
                throw new NotFoundException();
            }

            if ($target === null) {
                $db->delete('post_reactions', ['post_id' => $post->id, 'user_id' => $user->id]);
            } elseif ($existing !== null) {
                $db->update('post_reactions', ['reaction_id' => $target, 'created_at' => $this->clock->timestamp()], ['post_id' => $post->id, 'user_id' => $user->id]);
            } else {
                $db->insert('post_reactions', [
                    'post_id' => $post->id,
                    'user_id' => $user->id,
                    'reaction_id' => $target,
                    'post_user_id' => $post->userId,
                    'created_at' => $this->clock->timestamp(),
                ], idColumn: null);
            }

            [$counts, $score] = $this->recount($post->id);
            $db->update('posts', ['reaction_counts' => $counts === [] ? '' : json_encode((object) $counts, JSON_THROW_ON_ERROR), 'reaction_score' => $score], ['id' => $post->id]);
            if ($post->userId > 0 && $score !== $post->reactionScore) {
                $db->execute('UPDATE users SET reaction_score = reaction_score + ? WHERE id = ?', [$score - $post->reactionScore, $post->userId]);
            }
            return ['reaction_id' => $target, 'counts' => $counts, 'score' => $score, 'changed' => true];
        });

        if ($result['changed']) {
            $this->highlights->forget($post->threadId);
            $this->updateAlert($post, $thread, $user, $result['reaction_id'] !== null ? $reaction : null);
        }

        return ['reaction_id' => $result['reaction_id'], 'counts' => $result['counts'], 'score' => $result['score']];
    }

    /**
     * The author hears of the reactions to a post in one alert until they
     * look: it names the member who reacted last, counts the others and
     * shows up to three of their reactions. It is worked out again from the
     * reactions given since it began, so a reaction changed or taken back
     * changes it too, and the alert goes when nobody is left in it.
     */
    private function updateAlert(Post $post, Thread $thread, User $user, ?Reaction $given): void
    {
        if ($post->userId <= 0 || $post->userId === $user->id) {
            return;
        }
        // What the author has already seen of this member's reaction alone is out of date now.
        $this->alerts->retractSeen(AlertType::Reaction, 'post', $post->id, $user->id);
        $alert = $this->alerts->unviewed($post->userId, AlertType::Reaction, 'post', $post->id);
        if ($alert === null) {
            if ($given !== null) {
                $this->alerts->send($post->userId, $user->summary(), AlertType::Reaction, 'post', $post->id, [
                    'title' => $thread->title,
                    'emoji' => $given->emoji,
                    'reaction' => $given->title,
                    'others' => 0,
                    'since' => $this->clock->timestamp(),
                ]);
            }
            return;
        }

        $since = (int) ($alert->data['since'] ?? $alert->createdAt);
        // Members the author ignores are left out, as their reactions send no alert.
        $from = 'FROM post_reactions WHERE post_id = ? AND created_at >= ? AND user_id <> ?
                 AND user_id NOT IN (SELECT ignored_user_id FROM user_ignores WHERE user_id = ?)';
        $params = [$post->id, $since, $post->userId, $post->userId];
        // Within one second, the member reacting now counts as the latest.
        $rows = $this->db->select(
            "SELECT user_id, reaction_id {$from} ORDER BY created_at DESC, CASE WHEN user_id = ? THEN 0 ELSE 1 END, user_id DESC LIMIT " . self::ALERT_SAMPLE,
            [...$params, $user->id],
        );
        if ($rows === []) {
            $this->alerts->remove($alert);
            return;
        }
        $count = count($rows) < self::ALERT_SAMPLE ? count($rows) : (int) $this->db->scalar("SELECT COUNT(*) {$from}", $params);
        $catalogue = $this->reactions->all();
        $emoji = array_slice(array_values(array_unique(array_filter(array_map(
            static fn (array $row): string => $catalogue[(int) $row['reaction_id']]->emoji ?? '',
            $rows,
        ), static fn (string $e): bool => $e !== ''))), 0, 3);
        $newest = (int) $rows[0]['user_id'];
        $latest = $catalogue[(int) $rows[0]['reaction_id']] ?? null;
        $this->alerts->rewrite($alert, $newest, $newest === $user->id ? $user->username : (string) $this->db->scalar('SELECT username FROM users WHERE id = ?', [$newest]), [
            ...$alert->data,
            'title' => $thread->title,
            'emoji' => implode(' ', $emoji),
            'reaction' => $latest->title ?? '',
            'others' => $count - 1,
            'since' => $since,
        ], touch: $given !== null && $newest === $user->id);
    }

    /**
     * Recounts a post's reactions after rows were removed elsewhere (for
     * example those of a deleted member); the author's score follows.
     */
    public function refreshPost(int $postId): void
    {
        $post = $this->db->first('SELECT user_id, reaction_score FROM posts WHERE id = ?', [$postId]);
        if ($post === null) {
            return;
        }
        [$counts, $score] = $this->recount($postId);
        $this->db->update('posts', ['reaction_counts' => $counts === [] ? '' : json_encode((object) $counts, JSON_THROW_ON_ERROR), 'reaction_score' => $score], ['id' => $postId]);
        $delta = $score - (int) $post['reaction_score'];
        if ((int) $post['user_id'] > 0 && $delta !== 0) {
            $this->db->execute('UPDATE users SET reaction_score = reaction_score + ? WHERE id = ?', [$delta, (int) $post['user_id']]);
        }
    }

    /**
     * @return array{0: array<int, int>, 1: int}
     */
    private function recount(int $postId): array
    {
        $counts = array_map(intval(...), $this->db->intPairs(
            'SELECT reaction_id, COUNT(*) FROM post_reactions WHERE post_id = ? GROUP BY reaction_id',
            [$postId],
        ));
        $all = $this->reactions->all();
        $score = 0;
        foreach ($counts as $id => $count) {
            $score += ($all[$id]->score ?? 0) * $count;
        }
        // Stable display order: as configured in the Admin CP.
        $ordered = [];
        foreach ($all as $id => $reaction) {
            if (isset($counts[$id])) {
                $ordered[$id] = $counts[$id];
            }
        }
        return [$ordered, $score];
    }
}
