<?php

declare(strict_types=1);

namespace Inferno\Website;

use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Support\Value;
use Time\Duration;

/** The websites that may show comments from this board, as administrators entered them. */
final class Websites
{
    private const string CACHE = 'websites';

    /** @var list<Website>|null */
    private ?array $all = null;

    public function __construct(
        private readonly Connection $db,
        private readonly Cache $cache,
        private readonly Clock $clock,
    ) {
    }

    /** @return list<Website> by title */
    public function all(): array
    {
        return $this->all ??= array_map(
            static fn (array $row): Website => new Website(
                (int) $row['id'],
                (string) $row['title'],
                explode("\n", (string) $row['origins']),
                (int) $row['node_id'],
                (int) $row['user_id'],
                (bool) $row['starts_early'],
                (bool) $row['is_active'],
            ),
            $this->cache->remember(self::CACHE, Duration::fromSeconds(60), fn (): array => $this->db->select(
                'SELECT id, title, origins, node_id, user_id, starts_early, is_active FROM websites ORDER BY title, id',
            )),
        );
    }

    public function find(int $id): ?Website
    {
        return array_find($this->all(), static fn (Website $site): bool => $site->id === $id);
    }

    /** The website a page belongs to, if it may show comments. */
    public function of(string $address): ?Website
    {
        return array_find($this->all(), static fn (Website $site): bool => $site->isActive && $site->covers($address));
    }

    /**
     * @param array{title: string, origins: list<string>, node_id: int, user_id: int, starts_early: bool, is_active: bool} $values
     */
    public function create(array $values): int
    {
        $id = $this->db->insert('websites', [...$values, 'origins' => implode("\n", $values['origins']), 'created_at' => $this->clock->timestamp()]);
        $this->changed();
        return $id;
    }

    /**
     * What a website could not do before may work with the new values, so
     * the last problem is forgotten.
     *
     * @param array{title: string, origins: list<string>, node_id: int, user_id: int, starts_early: bool, is_active: bool} $values
     */
    public function update(int $id, array $values): void
    {
        $this->db->update('websites', [...$values, 'origins' => implode("\n", $values['origins']), 'problem' => null, 'problem_at' => null], ['id' => $id]);
        $this->changed();
    }

    /** Its threads stay; which page they belong to is forgotten. */
    public function delete(int $id): void
    {
        $this->db->transaction(static function (Connection $db) use ($id): void {
            $db->delete('website_pages', ['website_id' => $id]);
            $db->delete('websites', ['id' => $id]);
        });
        $this->changed();
    }

    /** A forum goes away: the websites whose threads went there need another one. */
    public function forgetForum(int $nodeId): void
    {
        $this->db->update('websites', ['node_id' => 0], ['node_id' => $nodeId]);
        $this->changed();
    }

    private function changed(): void
    {
        $this->all = null;
        $this->cache->delete(self::CACHE);
    }

    /** Keeps why a page got no thread, for the administrators; null once one did. */
    public function note(Website $site, ?WebsiteProblem $problem): void
    {
        if ($problem === null) {
            $this->db->execute('UPDATE websites SET problem = NULL, problem_at = NULL WHERE id = ? AND problem_at IS NOT NULL', [$site->id]);
            return;
        }
        $this->db->update('websites', [
            'problem' => json_encode(['kind' => $problem->kind, 'details' => $problem->details, 'url' => $problem->url], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            'problem_at' => $this->clock->timestamp(),
        ], ['id' => $site->id]);
    }

    /** @return array<int, WebsiteProblem> the last problem of each website that has one */
    public function problems(): array
    {
        $problems = [];
        foreach ($this->db->select('SELECT id, problem, problem_at FROM websites WHERE problem_at IS NOT NULL') as $row) {
            $said = Value::map(json_decode((string) $row['problem'], true));
            $problems[(int) $row['id']] = new WebsiteProblem(
                Value::string($said['kind'] ?? null, 'unreadable'),
                Value::stringMap($said['details'] ?? null),
                Value::string($said['url'] ?? null),
                (int) $row['problem_at'],
            );
        }
        return $problems;
    }
}
