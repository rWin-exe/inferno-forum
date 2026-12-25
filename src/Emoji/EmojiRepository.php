<?php

declare(strict_types=1);

namespace Inferno\Emoji;

use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Time\Duration;

/** The board's own emoji. All of them are read at once: there are few, and any message can name any. */
final class EmojiRepository
{
    private const string CACHE_KEY = 'custom_emoji';

    /** @var array<string, CustomEmoji>|null */
    private ?array $all = null;

    public function __construct(
        private readonly Connection $db,
        private readonly Cache $cache,
    ) {
    }

    /** @return array<array-key, CustomEmoji> by shortcode, in the order people see them */
    public function all(): array
    {
        if ($this->all === null) {
            $rows = $this->cache->remember(self::CACHE_KEY, Duration::fromSeconds(60), fn (): array => $this->db->select('SELECT * FROM custom_emoji ORDER BY category, display_order, shortcode'));
            $this->all = [];
            foreach ($rows as $row) {
                $emoji = CustomEmoji::fromRow($row);
                $this->all[$emoji->shortcode] = $emoji;
            }
        }
        return $this->all;
    }

    public function find(int $id): ?CustomEmoji
    {
        return array_find($this->all(), static fn (CustomEmoji $emoji): bool => $emoji->id === $id);
    }

    /** @return list<array{category: string, emoji: non-empty-list<CustomEmoji>}> by category; '' for those without one, which come first */
    public function byCategory(): array
    {
        $groups = [];
        foreach ($this->all() as $emoji) {
            $last = array_key_last($groups);
            if ($last !== null && $groups[$last]['category'] === $emoji->category) {
                $groups[$last]['emoji'][] = $emoji;
            } else {
                $groups[] = ['category' => $emoji->category, 'emoji' => [$emoji]];
            }
        }
        return $groups;
    }

    /** @return list<string> the names of the categories in use */
    public function categories(): array
    {
        return array_values(array_filter(array_column($this->byCategory(), 'category'), static fn (string $category): bool => $category !== ''));
    }

    /** @return list<string> the files in use */
    public function files(): array
    {
        $files = [];
        foreach ($this->all() as $emoji) {
            array_push($files, ...$emoji->files());
        }
        return array_values(array_unique($files));
    }

    public function forget(): void
    {
        $this->all = null;
        $this->cache->delete(self::CACHE_KEY);
    }
}
