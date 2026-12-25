<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;
use Time\Duration;

/**
 * Thread prefixes and the forums they are available in. Both tables are
 * small and seldom change, so they are kept whole.
 */
final class PrefixRepository
{
    private const string CACHE_KEY = 'thread_prefixes';

    /** @var array{prefixes: list<array<string, scalar|null>>, nodes: list<array<string, scalar|null>>}|null */
    private ?array $rows = null;
    /** @var array<int, ThreadPrefix>|null by id, in display order */
    private ?array $prefixes = null;
    /** Which texts they were built with. */
    private string $texts = '';
    /** @var array<int, list<int>>|null node id => prefix ids */
    private ?array $byNode = null;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly ContentTranslations $translations,
        private readonly Cache $cache,
    ) {
    }

    /**
     * @return array<int, ThreadPrefix>
     */
    public function all(): array
    {
        $texts = $this->translations->state();
        if ($this->prefixes === null || $this->texts !== $texts) {
            $this->texts = $texts;
            $this->prefixes = [];
            foreach ($this->rows()['prefixes'] as $row) {
                $row = $this->translations->row(Translatable::Prefix, $row);
                $this->prefixes[(int) $row['id']] = new ThreadPrefix(
                    (int) $row['id'],
                    (string) $row['title'],
                    PrefixStyle::tryFrom((string) $row['style']) ?? PrefixStyle::Neutral,
                    (int) $row['display_order'],
                );
            }
        }
        return $this->prefixes;
    }

    public function find(int $id): ?ThreadPrefix
    {
        return $id > 0 ? ($this->all()[$id] ?? null) : null;
    }

    /**
     * Prefixes members can choose in a forum, in display order.
     *
     * @return list<ThreadPrefix>
     */
    public function forNode(int $nodeId): array
    {
        $ids = $this->nodeMap()[$nodeId] ?? [];
        return array_values(array_filter($this->all(), static fn (ThreadPrefix $p): bool => in_array($p->id, $ids, true)));
    }

    public function isAvailable(int $prefixId, int $nodeId): bool
    {
        return in_array($prefixId, $this->nodeMap()[$nodeId] ?? [], true);
    }

    /**
     * @return list<int>
     */
    public function nodeIds(int $prefixId): array
    {
        $ids = [];
        foreach ($this->nodeMap() as $nodeId => $prefixIds) {
            if (in_array($prefixId, $prefixIds, true)) {
                $ids[] = $nodeId;
            }
        }
        return $ids;
    }

    /**
     * Creates or updates a prefix and the forums it is offered in. Threads
     * in forums that no longer offer it keep it until they are edited.
     *
     * @param list<int> $nodeIds
     */
    public function save(?int $id, string $title, PrefixStyle $style, int $displayOrder, array $nodeIds): int
    {
        $id = $this->db->transaction(function (Connection $db) use ($id, $title, $style, $displayOrder, $nodeIds): int {
            $values = ['title' => $title, 'style' => $style->value, 'display_order' => $displayOrder];
            if ($id === null) {
                $id = $db->insert('thread_prefixes', [...$values, 'created_at' => $this->clock->timestamp()]);
            } else {
                $db->update('thread_prefixes', $values, ['id' => $id]);
                $db->delete('node_prefixes', ['prefix_id' => $id]);
            }
            foreach (array_unique($nodeIds) as $nodeId) {
                $db->insert('node_prefixes', ['node_id' => $nodeId, 'prefix_id' => $id], idColumn: null);
            }
            return $id;
        });
        $this->forget();
        return $id;
    }

    /** Deletes a prefix; threads that carried it simply lose it. */
    public function delete(int $id): void
    {
        $this->db->transaction(function (Connection $db) use ($id): void {
            $db->update('threads', ['prefix_id' => 0], ['prefix_id' => $id]);
            $db->delete('node_prefixes', ['prefix_id' => $id]);
            $db->delete('thread_prefixes', ['id' => $id]);
            $this->translations->forget(Translatable::Prefix, [$id]);
        });
        $this->forget();
    }

    public function forget(): void
    {
        $this->rows = null;
        $this->prefixes = null;
        $this->byNode = null;
        $this->cache->delete(self::CACHE_KEY);
    }

    /**
     * @return array{prefixes: list<array<string, scalar|null>>, nodes: list<array<string, scalar|null>>}
     */
    private function rows(): array
    {
        return $this->rows ??= $this->cache->remember(self::CACHE_KEY, Duration::fromSeconds(60), fn (): array => [
            'prefixes' => $this->db->select('SELECT * FROM thread_prefixes ORDER BY display_order, title, id'),
            'nodes' => $this->db->select('SELECT node_id, prefix_id FROM node_prefixes'),
        ]);
    }

    /**
     * @return array<int, list<int>>
     */
    private function nodeMap(): array
    {
        if ($this->byNode === null) {
            $this->byNode = [];
            foreach ($this->rows()['nodes'] as $row) {
                $this->byNode[(int) $row['node_id']][] = (int) $row['prefix_id'];
            }
        }
        return $this->byNode;
    }
}
