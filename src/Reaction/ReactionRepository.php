<?php

declare(strict_types=1);

namespace Inferno\Reaction;

use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Forum\Post;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\User\UserRepository;
use Inferno\User\UserSummary;
use Time\Duration;

final class ReactionRepository
{
    private const string CACHE_KEY = 'reactions';

    /** Latest reactions read per post: the line below it names up to three, and leaves out the reader and whom they ignore. */
    private const int LATEST = 8;

    /** @var array<int, Reaction>|null */
    private ?array $all = null;
    /** Which texts they were built with. */
    private string $texts = '';

    public function __construct(
        private readonly Connection $db,
        private readonly Cache $cache,
        private readonly UserRepository $users,
        private readonly ContentTranslations $translations,
    ) {
    }

    /**
     * @return array<int, Reaction> every reaction (including inactive ones still referenced by posts), by id
     */
    public function all(): array
    {
        $texts = $this->translations->state();
        if ($this->all === null || $this->texts !== $texts) {
            $this->texts = $texts;
            $rows = $this->cache->remember(self::CACHE_KEY, Duration::fromSeconds(60), fn (): array => $this->db->select('SELECT * FROM reactions ORDER BY display_order, id'));
            $this->all = [];
            foreach ($rows as $row) {
                $reaction = Reaction::fromRow($this->translations->row(Translatable::Reaction, $row));
                $this->all[$reaction->id] = $reaction;
            }
        }
        return $this->all;
    }

    /**
     * @return array<int, Reaction>
     */
    public function active(): array
    {
        return array_filter($this->all(), static fn (Reaction $r): bool => $r->isActive);
    }

    public function forget(): void
    {
        $this->all = null;
        $this->cache->delete(self::CACHE_KEY);
    }

    /**
     * The visitor's own reaction on each of the given posts.
     *
     * @param list<int> $postIds
     * @return array<int, int> post id => reaction id
     */
    public function forPosts(int $userId, array $postIds): array
    {
        if ($userId === 0 || $postIds === []) {
            return [];
        }
        return array_map(intval(...), $this->db->intPairs('SELECT post_id, reaction_id FROM post_reactions WHERE user_id = ? AND post_id IN (?)', [$userId, $postIds]));
    }

    /**
     * Who reacted last to each of the posts, for the line below them. A post
     * with thousands of reactions costs no more than one with a few.
     *
     * @param list<Post> $posts
     * @param list<int> $without members left out: the reader, whom that line names first, and those they ignore
     * @return array<int, list<string>> post id => names, latest first
     */
    public function latestNames(array $posts, array $without): array
    {
        $ids = array_values(array_map(static fn (Post $p): int => $p->id, array_filter($posts, static fn (Post $p): bool => $p->totalReactions() > 0)));
        if ($ids === []) {
            return [];
        }
        $latest = 'SELECT * FROM (SELECT post_id, user_id, created_at FROM post_reactions WHERE post_id = ? ORDER BY created_at DESC, user_id DESC LIMIT ' . self::LATEST . ') AS latest';
        $names = [];
        foreach ($this->db->select(
            'SELECT r.post_id, r.user_id, u.username FROM (' . implode(' UNION ALL ', array_fill(0, count($ids), $latest)) . ') AS r
             INNER JOIN users u ON u.id = r.user_id ORDER BY r.created_at DESC, r.user_id DESC',
            $ids,
        ) as $row) {
            if (!in_array((int) $row['user_id'], $without, true)) {
                $names[(int) $row['post_id']][] = (string) $row['username'];
            }
        }
        return $names;
    }

    /**
     * @return list<array{user: UserSummary, reaction: ?Reaction, created_at: int}>
     */
    public function reactors(int $postId, int $limit = 100): array
    {
        $rows = $this->db->select('SELECT user_id, reaction_id, created_at FROM post_reactions WHERE post_id = ? ORDER BY created_at DESC, user_id DESC LIMIT ?', [$postId, $limit]);
        $users = $this->users->summaries(array_map(static fn (array $r): int => (int) $r['user_id'], $rows));
        $reactions = $this->all();
        return array_values(array_filter(array_map(static fn (array $r): ?array => isset($users[(int) $r['user_id']]) ? [
            'user' => $users[(int) $r['user_id']],
            'reaction' => $reactions[(int) $r['reaction_id']] ?? null,
            'created_at' => (int) $r['created_at'],
        ] : null, $rows)));
    }
}
