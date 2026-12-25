<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Auth\Visitor;
use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\System\SystemState;
use Inferno\User\UserRepository;
use Inferno\User\UserSummary;
use Time\Duration;

/**
 * Community experts: members whose answers in a forum's question threads
 * helped often enough are its experts, shown beside their posts there, on
 * the forum page and on their profile. Earned, never handed out: from
 * accepted solutions and helpful votes on answers written within the
 * window the administrators set. Answers to one's own questions, hidden
 * content, and banned or inactive members don't count.
 *
 * Recomputed for the member concerned right after a solution or a vote
 * changes, and for everyone by the background tasks once an hour (sooner
 * after the settings changed), which also catches moved threads, deleted
 * posts and answers ageing out of the window. A member who stops being
 * an expert is remembered for a while, so coming back soon isn't
 * announced again.
 */
final readonly class ExpertService
{
    public const int SHOWN_ON_FORUM = 8;
    private const int FULL_REFRESH_SECONDS = 3600;
    private const int REMEMBER_LAPSED_DAYS = 90;
    private const string STATE_REFRESHED = 'experts.refreshed_at';
    private const string STATE_RULES = 'experts.rules';
    /** The forums that have experts at all: most have none, and their thread pages need not ask. */
    private const string CACHE_FORUMS = 'experts.forums';

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Settings $settings,
        private AlertService $alerts,
        private NodeRepository $nodes,
        private UserRepository $users,
        private SystemState $state,
        private ForumPolicy $policy,
        private Cache $cache,
        private ContentTranslations $translations,
    ) {
    }

    /**
     * Recomputes the experts of one forum or all, for one member or all.
     *
     * @return array{added: int, lapsed: int}
     */
    public function refresh(?int $nodeId = null, ?int $userId = null): array
    {
        $now = $this->clock->timestamp();
        $min = $this->settings->int(Setting::ExpertMinSolutions);
        $perSolution = $this->settings->int(Setting::ExpertVotesPerSolution);
        $days = $this->settings->int(Setting::ExpertWindowDays);
        $since = $days > 0 ? $now - $days * 86400 : 0;

        $scores = $min === 0 ? [] : $this->scores($nodeId, $userId, $since);
        $eligible = $this->eligible(array_values(array_unique(array_map(static fn (array $s): int => $s['user'], $scores))), $now);
        $qualified = array_filter($scores, static fn (array $s): bool => isset($eligible[$s['user']])
            && $s['solutions'] + ($perSolution > 0 ? intdiv($s['votes'], $perSolution) : 0) >= $min);

        [$scopeSql, $scopeParams] = $this->scope($nodeId, $userId, 'e');
        $known = [];
        foreach ($this->db->select("SELECT e.node_id, e.user_id, e.solutions, e.votes, e.lapsed_at FROM node_experts e WHERE {$scopeSql}", $scopeParams) as $row) {
            $known[$row['node_id'] . ':' . $row['user_id']] = $row;
        }

        $announce = [];
        $lapsed = 0;
        $returned = 0;
        $this->db->transaction(function (Connection $db) use ($qualified, $known, $now, &$announce, &$lapsed, &$returned): void {
            foreach ($qualified as $key => $score) {
                $row = $known[$key] ?? null;
                $where = ['node_id' => $score['node'], 'user_id' => $score['user']];
                if ($row === null) {
                    $db->insert('node_experts', [...$where, 'solutions' => $score['solutions'], 'votes' => $score['votes'], 'since' => $now, 'lapsed_at' => 0], idColumn: null);
                    $announce[] = $score;
                } elseif ((int) $row['lapsed_at'] > 0) {
                    $db->update('node_experts', ['solutions' => $score['solutions'], 'votes' => $score['votes'], 'since' => $now, 'lapsed_at' => 0], $where);
                    $returned++;
                } elseif ((int) $row['solutions'] !== $score['solutions'] || (int) $row['votes'] !== $score['votes']) {
                    $db->update('node_experts', ['solutions' => $score['solutions'], 'votes' => $score['votes']], $where);
                }
            }
            foreach ($known as $key => $row) {
                if (!isset($qualified[$key]) && (int) $row['lapsed_at'] === 0) {
                    $db->update('node_experts', ['lapsed_at' => $now], ['node_id' => (int) $row['node_id'], 'user_id' => (int) $row['user_id']]);
                    $lapsed++;
                }
            }
        });
        [$scopeSql, $scopeParams] = $this->scope($nodeId, $userId, 'node_experts');
        $this->db->execute("DELETE FROM node_experts WHERE lapsed_at > 0 AND lapsed_at < ? AND {$scopeSql}", [$now - self::REMEMBER_LAPSED_DAYS * 86400, ...$scopeParams]);
        if ($announce !== [] || $lapsed > 0 || $returned > 0) {
            $this->cache->delete(self::CACHE_FORUMS);
        }

        foreach ($announce as $score) {
            $node = $this->nodes->find($score['node']);
            if ($node !== null) {
                $this->alerts->send($score['user'], null, AlertType::Expert, 'node', $node->id, ['forum' => $this->translations->stored(Translatable::Forum, $node->id, 'title', $node->title)]);
            }
        }
        return ['added' => count($announce), 'lapsed' => $lapsed];
    }

    /**
     * For the background tasks: everyone, once an hour or right after the
     * rules changed. Returns the members who became or stopped being experts.
     */
    public function refreshDue(): int
    {
        $rules = implode(':', [
            $this->settings->int(Setting::ExpertMinSolutions),
            $this->settings->int(Setting::ExpertWindowDays),
            $this->settings->int(Setting::ExpertVotesPerSolution),
        ]);
        $last = (int) ($this->state->get(self::STATE_REFRESHED) ?? 0);
        if ($rules === $this->state->get(self::STATE_RULES) && $this->clock->timestamp() - $last < self::FULL_REFRESH_SECONDS) {
            return 0;
        }
        $result = $this->refresh();
        $this->state->set(self::STATE_REFRESHED, (string) $this->clock->timestamp());
        $this->state->set(self::STATE_RULES, $rules);
        return $result['added'] + $result['lapsed'];
    }

    /**
     * The experts among a page's authors, in the page's forum.
     *
     * @param list<int> $userIds
     * @return array<int, array{solutions: int, votes: int}> user id => what made them experts
     */
    public function among(int $nodeId, array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)));
        if ($userIds === [] || $this->settings->int(Setting::ExpertMinSolutions) === 0 || !$this->hasExperts($nodeId)) {
            return [];
        }
        $experts = [];
        foreach ($this->db->select('SELECT user_id, solutions, votes FROM node_experts WHERE node_id = ? AND lapsed_at = 0 AND user_id IN (?)', [$nodeId, $userIds]) as $row) {
            $experts[(int) $row['user_id']] = ['solutions' => (int) $row['solutions'], 'votes' => (int) $row['votes']];
        }
        return $experts;
    }

    /**
     * A forum's experts, most solutions (then votes) first.
     *
     * @return list<array{user: UserSummary, solutions: int, votes: int, since: int}>
     */
    public function forForum(int $nodeId, int $limit = self::SHOWN_ON_FORUM): array
    {
        if ($this->settings->int(Setting::ExpertMinSolutions) === 0 || !$this->hasExperts($nodeId)) {
            return [];
        }
        $rows = $this->db->select(
            'SELECT user_id, solutions, votes, since FROM node_experts WHERE node_id = ? AND lapsed_at = 0 ORDER BY solutions DESC, votes DESC, since, user_id LIMIT ?',
            [$nodeId, $limit],
        );
        $users = $this->users->summaries(array_map(static fn (array $r): int => (int) $r['user_id'], $rows));
        $experts = [];
        foreach ($rows as $row) {
            $user = $users[(int) $row['user_id']] ?? null;
            if ($user !== null) {
                $experts[] = ['user' => $user, 'solutions' => (int) $row['solutions'], 'votes' => (int) $row['votes'], 'since' => (int) $row['since']];
            }
        }
        return $experts;
    }

    /**
     * The forums a member is an expert in, as far as the viewer may see them.
     *
     * @return list<array{node: Node, solutions: int, votes: int}>
     */
    public function forumsOf(Visitor $viewer, int $userId): array
    {
        if ($this->settings->int(Setting::ExpertMinSolutions) === 0) {
            return [];
        }
        $forums = [];
        foreach ($this->db->select('SELECT node_id, solutions, votes FROM node_experts WHERE user_id = ? AND lapsed_at = 0 ORDER BY solutions DESC, votes DESC, since', [$userId]) as $row) {
            $node = $this->nodes->find((int) $row['node_id']);
            if ($node !== null && $this->policy->canViewNode($viewer, $node)) {
                $forums[] = ['node' => $node, 'solutions' => (int) $row['solutions'], 'votes' => (int) $row['votes']];
            }
        }
        return $forums;
    }

    /** The member is gone: so is their standing as an expert. */
    public function forget(int $userId): void
    {
        $this->db->delete('node_experts', ['user_id' => $userId]);
        $this->cache->delete(self::CACHE_FORUMS);
    }

    /** Whether the forum has any experts now; kept in the cache until they change. */
    private function hasExperts(int $nodeId): bool
    {
        $forums = $this->cache->remember(self::CACHE_FORUMS, Duration::fromHours(1), fn (): array => array_map(
            intval(...),
            $this->db->column('SELECT DISTINCT node_id FROM node_experts WHERE lapsed_at = 0'),
        ));
        return in_array($nodeId, $forums, true);
    }

    /**
     * Solutions and helpful votes by forum and member.
     *
     * @return array<string, array{node: int, user: int, solutions: int, votes: int}> keyed "node:user"
     */
    private function scores(?int $nodeId, ?int $userId, int $since): array
    {
        $filter = '';
        $params = [$since];
        if ($nodeId !== null) {
            $filter .= ' AND t.node_id = ?';
            $params[] = $nodeId;
        }
        if ($userId !== null) {
            $filter .= ' AND p.user_id = ?';
            $params[] = $userId;
        }
        $answered = "t.thread_type = 'question' AND t.state = 'visible' AND p.state = 'visible' AND p.user_id > 0 AND p.user_id <> t.user_id AND p.created_at > ?";

        $scores = [];
        foreach ($this->db->select(
            "SELECT t.node_id, p.user_id, COUNT(*) AS n FROM threads t INNER JOIN posts p ON p.id = t.solution_post_id
             WHERE t.solution_post_id > 0 AND {$answered}{$filter} GROUP BY t.node_id, p.user_id",
            $params,
        ) as $row) {
            $key = $row['node_id'] . ':' . $row['user_id'];
            $scores[$key] = ['node' => (int) $row['node_id'], 'user' => (int) $row['user_id'], 'solutions' => (int) $row['n'], 'votes' => 0];
        }
        // One member's answers come by their posts; everyone's by the votes, which are fewer than the posts.
        $voted = $userId !== null ? 'p.vote_count > 0' : 'p.id IN (SELECT post_id FROM post_votes) AND p.vote_count > 0';
        foreach ($this->db->select(
            "SELECT t.node_id, p.user_id, SUM(p.vote_count) AS n FROM posts p INNER JOIN threads t ON t.id = p.thread_id
             WHERE {$voted} AND p.id <> t.first_post_id AND {$answered}{$filter} GROUP BY t.node_id, p.user_id",
            $params,
        ) as $row) {
            $key = $row['node_id'] . ':' . $row['user_id'];
            $scores[$key] ??= ['node' => (int) $row['node_id'], 'user' => (int) $row['user_id'], 'solutions' => 0, 'votes' => 0];
            $scores[$key]['votes'] = (int) $row['n'];
        }
        return $scores;
    }

    /**
     * Members whose answers count: active accounts that aren't banned.
     *
     * @param list<int> $userIds
     * @return array<int, true>
     */
    private function eligible(array $userIds, int $now): array
    {
        $eligible = [];
        foreach (array_chunk($userIds, 500) as $chunk) {
            $active = array_map(intval(...), $this->db->column("SELECT id FROM users WHERE state = 'valid' AND id IN (?)", [$chunk]));
            $banned = array_map(intval(...), $this->db->column('SELECT user_id FROM bans WHERE user_id IN (?) AND (expires_at = 0 OR expires_at > ?)', [$chunk, $now]));
            $eligible += array_fill_keys(array_diff($active, $banned), true);
        }
        return $eligible;
    }

    /**
     * @return array{0: string, 1: list<int>}
     */
    private function scope(?int $nodeId, ?int $userId, string $table): array
    {
        $sql = '1 = 1';
        $params = [];
        if ($nodeId !== null) {
            $sql .= " AND {$table}.node_id = ?";
            $params[] = $nodeId;
        }
        if ($userId !== null) {
            $sql .= " AND {$table}.user_id = ?";
            $params[] = $userId;
        }
        return [$sql, $params];
    }
}
