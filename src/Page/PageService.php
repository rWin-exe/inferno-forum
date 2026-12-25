<?php

declare(strict_types=1);

namespace Inferno\Page;

use Inferno\Auth\Visitor;
use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Forum\MessageRenderer;
use Inferno\Kernel\Clock;
use Inferno\Support\Value;
use Time\Duration;

/**
 * Pages of the board's own: saving a page and its text per language (each
 * save is kept for the history), finding them, and the links in the footer
 * and the main menu, which every page shows and are therefore cached.
 */
final readonly class PageService
{
    private const string LINKS_KEY = 'pages.links';

    public const string SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    public function __construct(
        private Connection $db,
        private MessageRenderer $renderer,
        private Cache $cache,
        private Clock $clock,
    ) {
    }

    public function find(int $id): ?Page
    {
        $row = $this->db->first('SELECT * FROM pages WHERE id = ?', [$id]);
        return $row === null ? null : $this->hydrate([$row])[0];
    }

    public function findBySlug(string $slug): ?Page
    {
        $row = $this->db->first('SELECT * FROM pages WHERE slug = ?', [$slug]);
        return $row === null ? null : $this->hydrate([$row])[0];
    }

    /**
     * @return list<Page>
     */
    public function all(): array
    {
        return $this->hydrate($this->db->select('SELECT * FROM pages ORDER BY display_order, id'));
    }

    public function slugTaken(string $slug, int $exceptId = 0): bool
    {
        return $this->db->scalar('SELECT 1 FROM pages WHERE slug = ? AND id <> ?', [$slug, $exceptId]) !== null;
    }

    /**
     * Creates or changes a page and its text in one language; the text is
     * also kept as a revision.
     */
    public function save(
        ?int $id,
        string $slug,
        PageAudience $audience,
        PagePlacement $placement,
        int $displayOrder,
        bool $published,
        string $locale,
        string $title,
        string $body,
        int $userId,
    ): Page {
        $now = $this->clock->timestamp();
        $html = $this->renderer->render($body)->html;
        $pageId = $this->db->transaction(function (Connection $db) use ($id, $slug, $audience, $placement, $displayOrder, $published, $locale, $title, $body, $html, $userId, $now): int {
            $values = [
                'slug' => $slug, 'audience' => $audience->value, 'placement' => $placement->value,
                'display_order' => $displayOrder, 'is_published' => $published, 'updated_at' => $now,
            ];
            if ($id === null) {
                $id = $db->insert('pages', [...$values, 'created_at' => $now]);
            } else {
                $db->update('pages', $values, ['id' => $id]);
            }
            $current = $db->first('SELECT title, body FROM page_translations WHERE page_id = ? AND locale = ?', [$id, $locale]);
            $db->upsert('page_translations', [
                'page_id' => $id, 'locale' => $locale, 'title' => $title, 'body' => $body, 'body_html' => $html,
                'render_version' => $this->renderer->version(), 'updated_by_user_id' => $userId, 'updated_at' => $now,
            ], ['page_id', 'locale']);
            // A save that changes neither title nor text adds nothing to the history.
            if ($current === null || (string) $current['title'] !== $title || (string) $current['body'] !== $body) {
                $db->insert('page_revisions', ['page_id' => $id, 'locale' => $locale, 'title' => $title, 'body' => $body, 'user_id' => $userId, 'created_at' => $now]);
            }
            return $id;
        });
        $this->forget();
        return $this->find($pageId) ?? throw new \LogicException('The page just saved is gone.');
    }

    public function delete(int $id): void
    {
        $this->db->transaction(function (Connection $db) use ($id): void {
            foreach (['page_revisions', 'page_translations'] as $table) {
                $db->delete($table, ['page_id' => $id]);
            }
            $db->delete('pages', ['id' => $id]);
        });
        $this->forget();
    }

    /** Removes one language of a page; its history stays until the page goes. */
    public function deleteText(int $id, string $locale): void
    {
        $this->db->delete('page_translations', ['page_id' => $id, 'locale' => $locale]);
        $this->forget();
    }

    /**
     * @return list<array{id: int, title: string, body: string, user_id: int, username: string, created_at: int}> newest first
     */
    public function revisions(int $pageId, string $locale): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'title' => (string) $row['title'], 'body' => (string) $row['body'],
            'user_id' => (int) $row['user_id'], 'username' => (string) ($row['username'] ?? ''), 'created_at' => (int) $row['created_at'],
        ], $this->db->select(
            'SELECT r.id, r.title, r.body, r.user_id, u.username, r.created_at FROM page_revisions r LEFT JOIN users u ON u.id = r.user_id
             WHERE r.page_id = ? AND r.locale = ? ORDER BY r.id DESC LIMIT 200',
            [$pageId, $locale],
        ));
    }

    /**
     * @return array{page_id: int, locale: string, title: string, body: string}|null
     */
    public function revision(int $id): ?array
    {
        $row = $this->db->first('SELECT page_id, locale, title, body FROM page_revisions WHERE id = ?', [$id]);
        return $row === null ? null : ['page_id' => (int) $row['page_id'], 'locale' => (string) $row['locale'], 'title' => (string) $row['title'], 'body' => (string) $row['body']];
    }

    /**
     * The HTML of a text, rendered again when the formatter changed since.
     */
    public function html(Page $page, PageText $text): string
    {
        if ($text->renderVersion === $this->renderer->version()) {
            return $text->bodyHtml;
        }
        $html = $this->renderer->render($text->body)->html;
        $this->db->update('page_translations', ['body_html' => $html, 'render_version' => $this->renderer->version()], ['page_id' => $page->id, 'locale' => $text->locale]);
        return $html;
    }

    /**
     * Links to the published pages this visitor may open, for the footer
     * or the main menu, in the order the team set.
     *
     * @return list<array{slug: string, title: string, order: int}>
     */
    public function links(Visitor $visitor, PagePlacement $placement, string $locale, string $boardLocale): array
    {
        $links = [];
        foreach ($this->linkRows() as $row) {
            $audience = PageAudience::tryFrom($row['audience']) ?? PageAudience::Staff;
            $visible = match ($audience) {
                PageAudience::Everyone => true,
                PageAudience::Members => !$visitor->isGuest,
                PageAudience::Staff => $visitor->user?->isStaff === true,
            };
            if ($row['placement'] === $placement->value && $visible) {
                $title = $row['titles'][$locale] ?? $row['titles'][$boardLocale] ?? (array_values($row['titles'])[0] ?? '');
                $links[] = ['slug' => $row['slug'], 'title' => $title, 'order' => $row['order']];
            }
        }
        return $links;
    }

    /**
     * Published pages that guests may read, for the sitemap.
     *
     * @return list<array{slug: string, updated_at: int}>
     */
    public function publicPages(): array
    {
        return array_map(static fn (array $row): array => ['slug' => (string) $row['slug'], 'updated_at' => (int) $row['updated_at']], $this->db->select(
            "SELECT slug, updated_at FROM pages WHERE is_published = 1 AND audience = 'everyone' ORDER BY display_order, id",
        ));
    }

    /** Whether a page that everyone may read is linked in the footer or the menu. */
    public function hasPublicLink(): bool
    {
        return $this->db->scalar("SELECT 1 FROM pages WHERE is_published = 1 AND audience = 'everyone' AND placement <> 'none' LIMIT 1") !== null;
    }

    public function forget(): void
    {
        $this->cache->delete(self::LINKS_KEY);
    }

    /**
     * @return list<array{slug: string, audience: string, placement: string, order: int, titles: array<string, string>}>
     */
    private function linkRows(): array
    {
        $cached = $this->cache->remember(self::LINKS_KEY, Duration::fromHours(1), function (): array {
            $rows = [];
            foreach ($this->db->select("SELECT id, slug, audience, placement, display_order FROM pages WHERE is_published = 1 AND placement <> 'none' ORDER BY display_order, id") as $row) {
                $rows[(int) $row['id']] = ['slug' => (string) $row['slug'], 'audience' => (string) $row['audience'], 'placement' => (string) $row['placement'], 'order' => (int) $row['display_order'], 'titles' => []];
            }
            if ($rows !== []) {
                foreach ($this->db->select('SELECT page_id, locale, title FROM page_translations WHERE page_id IN (?)', [array_keys($rows)]) as $text) {
                    $rows[(int) $text['page_id']]['titles'][(string) $text['locale']] = (string) $text['title'];
                }
            }
            return array_values($rows);
        });
        $links = [];
        foreach (Value::list($cached) as $row) {
            $row = Value::array($row);
            $titles = [];
            foreach (Value::array($row['titles'] ?? null) as $locale => $title) {
                $titles[(string) $locale] = Value::string($title);
            }
            $links[] = ['slug' => Value::string($row['slug'] ?? null), 'audience' => Value::string($row['audience'] ?? null), 'placement' => Value::string($row['placement'] ?? null), 'order' => Value::int($row['order'] ?? null), 'titles' => $titles];
        }
        return $links;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<Page>
     */
    private function hydrate(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $texts = [];
        foreach ($this->db->select('SELECT * FROM page_translations WHERE page_id IN (?) ORDER BY locale', [array_map(static fn (array $row): int => Value::int($row['id'] ?? null), $rows)]) as $row) {
            $texts[(int) $row['page_id']][(string) $row['locale']] = new PageText(
                (string) $row['locale'], (string) $row['title'], (string) $row['body'], (string) $row['body_html'], (int) $row['render_version'], (int) $row['updated_at'],
            );
        }
        return array_map(static fn (array $row): Page => new Page(
            Value::int($row['id'] ?? null),
            Value::string($row['slug'] ?? null),
            PageAudience::tryFrom(Value::string($row['audience'] ?? null)) ?? PageAudience::Staff,
            PagePlacement::tryFrom(Value::string($row['placement'] ?? null)) ?? PagePlacement::None,
            Value::int($row['display_order'] ?? null),
            Value::bool($row['is_published'] ?? null),
            Value::int($row['updated_at'] ?? null),
            $texts[Value::int($row['id'] ?? null)] ?? [],
        ), $rows);
    }
}
