<?php

declare(strict_types=1);

namespace Inferno\Layout;

use Inferno\Auth\Visitor;
use Inferno\Cache\Cache;
use Inferno\Contact\ContactService;
use Inferno\Database\Connection;
use Inferno\Group\GroupDirectory;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\LocaleNegotiator;
use Inferno\I18n\Translatable;
use Inferno\I18n\Translator;
use Inferno\Legal\LegalKind;
use Inferno\Legal\LegalService;
use Inferno\Page\PageService;
use Inferno\Permission\Permission;
use Inferno\Routing\Router;
use Inferno\Support\Value;
use Time\Duration;

use function Inferno\View\forum_list_url;
use function Inferno\View\start_page;

/**
 * The main menu and the links in the footer: the board's own, those an
 * administrator added, and the pages placed there, in one order.
 */
final readonly class Menu
{
    private const string CACHE_KEY = 'menus';

    public function __construct(
        private Connection $db,
        private Cache $cache,
        private Router $router,
        private Translator $translator,
        private ContentTranslations $translations,
        private LocaleNegotiator $locales,
        private PageService $pages,
        private LegalService $legal,
        private ContactService $contact,
        private GroupDirectory $groups,
    ) {
    }

    /**
     * The links this visitor gets: only those that lead them somewhere.
     *
     * @return list<MenuLink>
     */
    public function for(Visitor $visitor, MenuPlace $place): array
    {
        $links = [];
        foreach ($this->items() as $item) {
            if ($item->place === $place && $item->isActive && $item->audience->includes($visitor) && ($item->standard === null || $this->isOpen($item->standard, $visitor))) {
                $links[] = [$item->displayOrder, 0, $item->id, $this->link($item)];
            }
        }
        foreach ($this->pages->links($visitor, $place->pages(), $this->translator->locale(), $this->locales->defaultLocale()) as $position => $page) {
            $links[] = [$page['order'], 1, $position, new MenuLink($this->router->url('page', ['slug' => $page['slug']]), $page['title'], 'file', ["page#{$page['slug']}"])];
        }
        usort($links, static fn (array $a, array $b): int => array_slice($a, 0, 3) <=> array_slice($b, 0, 3));
        return array_column($links, 3);
    }

    /**
     * Which of the links the page belongs to: the one that is only about
     * it, else the one that covers it among others.
     *
     * @param list<MenuLink> $links
     * @param string $variant the tab or the page's own name, where one route has several
     */
    public static function current(array $links, string $route, string $variant = ''): ?MenuLink
    {
        // The board's address shows what an administrator chose.
        $names = $route !== 'home' ? [$route] : match (start_page()) {
            'latest' => ['whats-new'],
            'featured' => ['featured', 'forums'],
            default => ['forums'],
        };
        foreach ($names as $name) {
            foreach ($variant === '' ? [$name] : ["{$name}#{$variant}", $name] as $wanted) {
                $matching = array_filter($links, static fn (MenuLink $link): bool => in_array($wanted, $link->routes, true));
                usort($matching, static fn (MenuLink $a, MenuLink $b): int => count($a->routes) <=> count($b->routes));
                if ($matching !== []) {
                    return $matching[0];
                }
            }
        }
        return null;
    }

    /**
     * Every link as it is set up, in order.
     *
     * @return list<MenuItem>
     */
    public function items(): array
    {
        $rows = $this->cache->remember(self::CACHE_KEY, Duration::fromHours(1), fn (): array => $this->db->select(
            'SELECT id, place, standard, url, title, icon, audience, display_order, is_active FROM menu_items ORDER BY display_order, id',
        ));
        return array_map(static fn (mixed $row): MenuItem => MenuItem::fromRow(Value::array($row)), Value::list($rows));
    }

    public function forget(): void
    {
        $this->cache->delete(self::CACHE_KEY);
    }

    public function link(MenuItem $item): MenuLink
    {
        $title = $item->title === '' ? '' : $this->translations->text(Translatable::Menu, $item->id, 'title', $item->title);
        if ($item->standard === null) {
            $onBoard = str_starts_with($item->url, '/');
            return new MenuLink(
                $onBoard ? rtrim($this->router->url('home'), '/') . $item->url : $item->url,
                $title,
                $item->icon !== '' ? $item->icon : ($onBoard ? 'link' : 'external-link'),
                isExternal: !$onBoard,
            );
        }
        return new MenuLink(
            $this->address($item->standard),
            $title !== '' ? $title : $this->translator->get($item->standard->phrase()),
            $item->icon !== '' ? $item->icon : $item->standard->icon(),
            $item->standard->routes(),
        );
    }

    /** Whether the page is there and the visitor may open it. */
    private function isOpen(StandardLink $link, Visitor $visitor): bool
    {
        return match ($link) {
            StandardLink::Members => $visitor->can(Permission::ViewMemberList),
            StandardLink::Online => $visitor->can(Permission::ViewOnline),
            StandardLink::Team => $visitor->can(Permission::ViewProfiles),
            StandardLink::Groups => $visitor->can(Permission::ViewProfiles) && $this->groups->anyPublic(),
            StandardLink::Terms => isset($this->legal->current()[LegalKind::Terms->value]),
            StandardLink::Privacy => isset($this->legal->current()[LegalKind::Privacy->value]),
            StandardLink::Contact => $this->contact->availableTo($visitor),
            default => true,
        };
    }

    private function address(StandardLink $link): string
    {
        return match ($link) {
            StandardLink::Forums => forum_list_url(),
            StandardLink::Popular => $this->router->url('whats-new', [], ['tab' => 'popular']),
            StandardLink::Unanswered => $this->router->url('whats-new', [], ['tab' => 'unanswered']),
            StandardLink::Team => $this->router->url('staff'),
            StandardLink::WhatsNew => $this->router->url('whats-new'),
            StandardLink::Terms => $this->router->url('legal.terms'),
            StandardLink::Privacy => $this->router->url('legal.privacy'),
            StandardLink::Formatting => $this->router->url('help.formatting'),
            default => $this->router->url($link->value),
        };
    }
}
