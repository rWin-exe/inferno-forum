<?php

declare(strict_types=1);

namespace Inferno\Layout;

use Inferno\Database\Connection;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;
use Inferno\Page\Page;
use Inferno\Page\PageService;

use function Inferno\View\safe_url;

/** Changes the menus: their links, and the order of those and of the pages between them. */
final readonly class MenuEditor
{
    /** The icons to choose from; those of the standard links are among them. */
    public const array ICONS = [
        'link', 'external-link', 'home', 'messages', 'message', 'folder', 'zap', 'flame', 'star', 'question', 'hash', 'tag',
        'users', 'user', 'shield', 'activity', 'award', 'trophy', 'heart', 'coffee', 'life-buoy', 'lightbulb', 'megaphone', 'calendar',
        'map-pin', 'globe', 'book', 'file', 'scroll', 'image', 'download', 'archive', 'mail', 'rss', 'poll', 'puzzle', 'wrench', 'sparkles', 'search', 'info',
    ];

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Menu $menu,
        private PageService $pages,
        private ContentTranslations $translations,
    ) {
    }

    public function find(int $id): ?MenuItem
    {
        $row = $this->db->first('SELECT * FROM menu_items WHERE id = ?', [$id]);
        return $row === null ? null : MenuItem::fromRow($row);
    }

    /**
     * What stands in a menu, links and pages, in its order.
     *
     * @return list<MenuItem|Page>
     */
    public function entries(MenuPlace $place): array
    {
        $entries = [];
        foreach ($this->db->select('SELECT * FROM menu_items WHERE place = ? ORDER BY display_order, id', [$place->value]) as $row) {
            $item = MenuItem::fromRow($row);
            $entries[] = [$item->displayOrder, 0, $item->id, $item];
        }
        foreach ($this->pages->all() as $position => $page) {
            if ($page->placement === $place->pages()) {
                $entries[] = [$page->displayOrder, 1, $position, $page];
            }
        }
        usort($entries, static fn (array $a, array $b): int => array_slice($a, 0, 3) <=> array_slice($b, 0, 3));
        return array_column($entries, 3);
    }

    /**
     * The standard links that are not in a menu yet.
     *
     * @return list<StandardLink>
     */
    public function missing(MenuPlace $place): array
    {
        $there = $this->db->strings("SELECT standard FROM menu_items WHERE place = ? AND standard <> ''", [$place->value]);
        return array_values(array_filter(StandardLink::cases(), static fn (StandardLink $link): bool => !in_array($link->value, $there, true)));
    }

    /**
     * An address a menu may lead to: a path on the board ("/pages/rules"),
     * another website, or an e-mail address. Null for anything else.
     */
    public static function address(string $input): ?string
    {
        $input = trim($input);
        if (preg_match('~^/(?![/\\\\])[^\s\\\\]*$~D', $input) === 1) {
            return $input;
        }
        if (preg_match('~^mailto:[^\s@]+@[^\s@]+$~Di', $input) === 1) {
            return $input;
        }
        return preg_match('~^https?://~i', $input) === 1 ? safe_url($input) : null;
    }

    /** A new link goes to the end of its menu. */
    public function save(?int $id, MenuPlace $place, ?StandardLink $standard, string $url, string $title, string $icon, Audience $audience, bool $active): int
    {
        $values = ['title' => $title, 'url' => $standard === null ? $url : '', 'icon' => $icon, 'audience' => $audience->value, 'is_active' => $active];
        if ($id === null) {
            $id = $this->db->insert('menu_items', [
                ...$values,
                'place' => $place->value,
                'standard' => $standard->value ?? '',
                'display_order' => 1 + max(0, (int) $this->db->scalar('SELECT MAX(display_order) FROM menu_items WHERE place = ?', [$place->value]), (int) $this->db->scalar('SELECT MAX(display_order) FROM pages WHERE placement = ?', [$place->pages()->value])),
                'created_at' => $this->clock->timestamp(),
            ]);
        } else {
            $this->db->update('menu_items', $values, ['id' => $id]);
        }
        $this->menu->forget();
        return $id;
    }

    public function delete(MenuItem $item): void
    {
        $this->db->transaction(function (Connection $db) use ($item): void {
            $db->delete('menu_items', ['id' => $item->id]);
            $this->translations->forget(Translatable::Menu, [$item->id]);
        });
        $this->menu->forget();
    }

    /**
     * Moves an entry one place up or down.
     *
     * @param string $key "item-3" for a link, "page-5" for a page
     * @return bool whether there was a place to move to
     */
    public function move(MenuPlace $place, string $key, bool $up): bool
    {
        $entries = $this->entries($place);
        $at = array_find_key($entries, static fn (MenuItem|Page $entry): bool => self::key($entry) === $key);
        if ($at === null) {
            return false;
        }
        $to = $at + ($up ? -1 : 1);
        if (!isset($entries[$to])) {
            return false;
        }
        [$entries[$at], $entries[$to]] = [$entries[$to], $entries[$at]];
        $this->db->transaction(static function (Connection $db) use ($entries): void {
            // Up to zero, where pages begin that are added later.
            foreach ($entries as $position => $entry) {
                $db->update($entry instanceof Page ? 'pages' : 'menu_items', ['display_order' => ($position - count($entries)) * 10], ['id' => $entry->id]);
            }
        });
        $this->menu->forget();
        $this->pages->forget();
        return true;
    }

    public static function key(MenuItem|Page $entry): string
    {
        return ($entry instanceof Page ? 'page-' : 'item-') . $entry->id;
    }
}
