<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Http\Request;
use Inferno\I18n\Language;
use Inferno\I18n\LocaleNegotiator;
use Inferno\I18n\PseudoLocale;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionSet;
use Inferno\User\User;
use Time\Duration;

/**
 * Sections of the board in one language: a category or forum may be marked
 * as written in German, with everything below it. The forums of a language
 * have a list of their own at /de, next to those for everyone.
 *
 * Forum lists and What's new leave out the languages a visitor does not
 * read. That is about what is offered, never about rights: links, search and
 * alerts lead into every forum the visitor may see. Guests who have not
 * picked a language read the pages of a section in its language.
 */
final class LanguageSections
{
    private const string CACHE = 'forums.languages';

    /** @var array<int, string>|null */
    private ?array $byForum = null;
    /** The language the visitor reads the board in; '' outside a visit. */
    private string $own = '';
    /** @var list<string>|null the languages a member chose, null if they follow the interface */
    private ?array $chosen = null;
    /** The section the page belongs to, '' if it is in none. */
    private string $current = '';
    /** Whether the page is the list of that section. */
    private bool $onlyCurrent = false;

    public function __construct(
        private readonly Connection $db,
        private readonly Cache $cache,
        private readonly LocaleNegotiator $locales,
    ) {
    }

    /**
     * Takes note of who asks for which page, before anything is rendered.
     *
     * @param string $locale the visitor's language
     * @param bool $picked whether they picked it themselves
     * @return string the language of the page
     */
    public function enter(Request $request, ?User $user, PermissionSet $permissions, string $locale, bool $picked): string
    {
        $this->own = $locale;
        $this->chosen = $user?->forumLanguages;
        $this->current = '';
        $this->onlyCurrent = false;
        $languages = $request->isApi() || $request->isEmbedded() ? [] : $this->byForum();
        if ($languages === []) {
            return $locale;
        }
        $path = $request->path();
        if (preg_match('~^/(forums|threads)/([0-9]{1,18})(?:/|$)~D', $path, $match) === 1) {
            $forum = $match[1] === 'forums' ? (int) $match[2] : (int) $this->db->scalar('SELECT node_id FROM threads WHERE id = ?', [(int) $match[2]]);
            // A page the visitor is refused does not tell what language its forum is in.
            $this->current = $permissions->has(Permission::ViewNode, $forum) ? $languages[$forum] ?? '' : '';
        } else {
            $this->current = $this->ofPath($path) ?? '';
            $this->onlyCurrent = $this->current !== '';
        }
        return $user === null && !$picked && $this->current !== '' ? $this->current : $locale;
    }

    /** The section whose list has this address ("/de"), or null. */
    public function ofPath(string $path): ?string
    {
        $tag = strtolower(trim($path, '/'));
        return array_find(array_unique($this->byForum()), static fn (string $locale): bool => strtolower(Language::tag($locale)) === $tag);
    }

    /** The language members write in there, '' in a forum for everyone. */
    public function of(int $forumId): string
    {
        return $this->byForum()[$forumId] ?? '';
    }

    public function has(string $locale): bool
    {
        return in_array($locale, $this->byForum(), true);
    }

    /**
     * The languages of these forums, in the order the board lists languages.
     *
     * @return list<string>
     */
    public function among(NodeTree $forums): array
    {
        $byForum = $this->byForum();
        $found = [];
        foreach ($byForum === [] ? [] : $forums->all() as $node) {
            if ($node->type !== NodeType::Category && isset($byForum[$node->id])) {
                $found[$byForum[$node->id]] = true;
            }
        }
        return array_values(array_filter($this->locales->available(), static fn (string $locale): bool => isset($found[$locale])));
    }

    /**
     * The languages the visitor's lists show: those they chose, or their own.
     *
     * @return list<string>
     */
    public function shown(NodeTree $forums): array
    {
        return match (true) {
            $this->onlyCurrent => [$this->current],
            $this->chosen !== null => array_values(array_intersect($this->among($forums), $this->chosen)),
            default => $this->goingWith($this->own, $forums),
        };
    }

    /**
     * What the lists show to someone who only chose the language of the
     * interface: its forums, or all where it has none.
     *
     * @return list<string>
     */
    public function goingWith(string $locale, NodeTree $forums): array
    {
        $among = $this->among($forums);
        return in_array($locale, $among, true) ? [$locale] : $among;
    }

    /**
     * The languages the visitor's lists leave out.
     *
     * @return list<string>
     */
    public function leftOut(NodeTree $forums): array
    {
        return array_values(array_diff($this->among($forums), $this->shown($forums)));
    }

    /** The forums for everyone and those in the languages the visitor's lists show. */
    public function listed(NodeTree $forums): NodeTree
    {
        $leftOut = $this->leftOut($forums);
        return $leftOut === [] ? $forums : $forums->filter(fn (Node $node): bool => !in_array($this->of($node->id), $leftOut, true));
    }

    /**
     * The section whose list a page's links to the forums lead to: the page's
     * own, if the visitor's usual list would leave it out. '' for the usual one.
     */
    public function toReturnTo(): string
    {
        $usual = $this->chosen ?? ($this->has($this->own) ? [$this->own] : null);
        return $usual === null || in_array($this->current, $usual, true) ? '' : $this->current;
    }

    /**
     * The languages a forum can be in, by code.
     *
     * @return array<string, string>
     */
    public function choices(): array
    {
        return array_filter($this->locales->options(), static fn (string $locale): bool => !PseudoLocale::is($locale), ARRAY_FILTER_USE_KEY);
    }

    /** After forums changed. */
    public function forget(): void
    {
        $this->byForum = null;
        $this->cache->delete(self::CACHE);
    }

    /**
     * The language of every forum that is in one: its own or that of the
     * uppermost category above it, as long as the language is installed.
     *
     * @return array<int, string>
     */
    private function byForum(): array
    {
        if ($this->byForum !== null) {
            return $this->byForum;
        }
        $languages = $this->cache->remember(self::CACHE, Duration::fromMinutes(1), function (): array {
            $nodes = $this->db->keyed('SELECT id, parent_id, language FROM nodes');
            $languages = [];
            foreach (array_any($nodes, static fn (array $node): bool => $node['language'] !== '') ? $nodes : [] as $id => $node) {
                $guard = 0;
                for ($above = $node; $above !== null && $guard++ < 64; $above = $nodes[(int) $above['parent_id']] ?? null) {
                    if ($above['language'] !== '') {
                        $languages[(int) $id] = (string) $above['language'];
                    }
                }
            }
            return $languages;
        });
        return $this->byForum = array_intersect($languages, $this->locales->available());
    }
}
