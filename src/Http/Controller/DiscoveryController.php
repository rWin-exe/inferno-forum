<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Database\Connection;
use Inferno\Discovery\IndexNow;
use Inferno\Formatter\PlainText;
use Inferno\Forum\Articles;
use Inferno\Forum\FeaturedThreads;
use Inferno\Forum\LanguageSections;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\PublicContent;
use Inferno\Forum\TagService;
use Inferno\Http\Controller;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\Language;
use Inferno\I18n\Translator;
use Inferno\Page\PageService;
use Inferno\Routing\Attribute\Get;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\View\Runtime;
use XMLWriter;

use function Inferno\View\absolute_route;

/**
 * How the board is found from outside: Atom feeds of new threads (all,
 * per forum and per tag), an XML sitemap, robots.txt and the IndexNow key
 * file. Everything here shows only what guests may see, whoever asks, so
 * the responses are the same for everyone.
 */
final class DiscoveryController extends Controller
{
    private const int FEED_ENTRIES = 30;
    private const string FEED_COLUMNS = 'SELECT t.id, t.title, t.created_at, t.user_id, t.username, t.node_id, p.message_html, p.last_edit_at';
    /** Threads per sitemap file, by id range (the protocol allows 50,000 URLs). */
    private const int SITEMAP_CHUNK = 10_000;
    private const array PRIVATE_PATHS = [
        '/account', '/admin', '/mod', '/alerts', '/conversations', '/login', '/register', '/invite', '/password', '/search', '/legal/accept', '/early-posts', '/cron',
    ];

    public function __construct(
        private readonly PublicContent $public,
        private readonly NodeRepository $nodes,
        private readonly TagService $tags,
        private readonly Connection $db,
        private readonly Settings $settings,
        private readonly IndexNow $indexNow,
        private readonly PageService $pages,
        private readonly FeaturedThreads $featured,
        private readonly Articles $articles,
        private readonly LanguageSections $languages,
    ) {
    }

    #[Get('/feeds/threads.atom', name: 'feed.threads')]
    public function threadsFeed(Request $request): Response
    {
        $forums = $this->public->forumIds();
        if ($forums === []) {
            $this->notFound();
        }
        $board = $this->settings->string(Setting::BoardTitle);
        return $this->feed($request, $this->newestThreads($forums), $this->t('feeds.latest_threads', ['board' => $board]), absolute_route('feed.threads'), absolute_route('home'));
    }

    /** New threads in the forums of one language and those for everyone, as listed at /de. */
    #[Get('/feeds/{language:language}/threads.atom', name: 'feed.language')]
    public function languageFeed(Request $request, string $language): Response
    {
        $locale = $this->languages->ofPath($language) ?? '';
        $forums = $this->public->forumIds();
        if (!in_array($locale, array_map($this->languages->of(...), $forums), true) || $locale === '') {
            $this->notFound();
        }
        $parameters = ['language' => Language::tag($locale)];
        return $this->feed(
            $request,
            $this->newestThreads(array_values(array_filter($forums, fn (int $id): bool => in_array($this->languages->of($id), ['', $locale], true)))),
            $this->t('feeds.language_threads', ['board' => $this->settings->string(Setting::BoardTitle), 'language' => $this->languages->choices()[$locale] ?? $locale]),
            absolute_route('feed.language', $parameters),
            absolute_route('forums.language', $parameters),
        );
    }

    #[Get('/feeds/featured.atom', name: 'feed.featured')]
    public function featuredFeed(Request $request): Response
    {
        $forums = $this->public->forumIds();
        if ($forums === []) {
            $this->notFound();
        }
        $board = $this->settings->string(Setting::BoardTitle);
        return $this->feed(
            $request,
            $this->featured->forFeed($forums, self::FEED_COLUMNS, self::FEED_ENTRIES),
            $this->t('feeds.featured_threads', ['board' => $board]),
            absolute_route('feed.featured'),
            absolute_route('featured'),
        );
    }

    #[Get('/forums/{id:int}/threads.atom', name: 'forum.feed')]
    public function forumFeed(Request $request, int $id): Response
    {
        $node = $this->nodes->find($id);
        if ($node === null || !$this->public->isPublicForum($id)) {
            $this->notFound();
        }
        return $this->feed(
            $request,
            $this->newestThreads([$id]),
            $this->t('feeds.forum_threads', ['forum' => $node->title, 'board' => $this->settings->string(Setting::BoardTitle)]),
            absolute_route('forum.feed', ['id' => $id]),
            absolute_route('forum', ['id' => $id, 'slug' => $node->slug]),
        );
    }

    /** New threads with a tag, from the forums guests can read. */
    #[Get('/tags/{id:int}/threads.atom', name: 'tag.feed')]
    public function tagFeed(Request $request, int $id): Response
    {
        $tag = $this->tags->find($id);
        $forums = $this->public->forumIds();
        $rows = $tag === null || $forums === [] ? [] : $this->db->select(
            self::FEED_COLUMNS . " FROM thread_tags tt INNER JOIN threads t ON t.id = tt.thread_id LEFT JOIN posts p ON p.id = t.first_post_id
             WHERE tt.tag_id = ? AND t.node_id IN (?) AND t.state = 'visible' ORDER BY tt.thread_id DESC LIMIT " . self::FEED_ENTRIES,
            [$id, $forums],
        );
        // Like the tag page: a tag only on threads guests cannot read does not exist for them.
        if ($tag === null || $rows === []) {
            $this->notFound();
        }
        return $this->feed(
            $request,
            $rows,
            $this->t('feeds.tag_threads', ['tag' => $tag->name, 'board' => $this->settings->string(Setting::BoardTitle)]),
            absolute_route('tag.feed', ['id' => $tag->id]),
            absolute_route('tag', ['id' => $tag->id, 'slug' => $tag->slug()]),
        );
    }

    #[Get('/sitemap.xml', name: 'sitemap')]
    public function sitemapIndex(): Response
    {
        if (!$this->public->isPublic()) {
            $this->notFound();
        }
        $xml = $this->xml();
        $xml->startElementNs(null, 'sitemapindex', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $this->sitemapEntry($xml, absolute_route('sitemap.forums'));
        for ($page = 1; $page <= $this->threadPages(); $page++) {
            $this->sitemapEntry($xml, absolute_route('sitemap.threads', ['page' => $page]));
        }
        $xml->endElement();
        return $this->xmlResponse($xml, 'application/xml');
    }

    #[Get('/sitemaps/forums.xml', name: 'sitemap.forums')]
    public function forumSitemap(): Response
    {
        if (!$this->public->isPublic()) {
            $this->notFound();
        }
        $xml = $this->urlset();
        $this->urlEntry($xml, absolute_route('home'), 0);
        if ($this->settings->string(Setting::StartPage) !== 'forums') {
            $this->urlEntry($xml, absolute_route('forums'), 0);
        }
        $forums = $this->public->forums();
        foreach (array_unique(array_map(fn (Node $node): string => $this->languages->of($node->id), $forums)) as $locale) {
            if ($locale !== '') {
                $this->urlEntry($xml, absolute_route('forums.language', ['language' => Language::tag($locale)]), 0);
            }
        }
        foreach ($forums as $node) {
            $this->urlEntry($xml, absolute_route('forum', ['id' => $node->id, 'slug' => $node->slug]), $node->lastPostAt);
        }
        // The board's own pages that guests may read.
        foreach ($this->pages->publicPages() as $page) {
            $this->urlEntry($xml, absolute_route('page', ['slug' => $page['slug']]), $page['updated_at']);
        }
        $xml->endElement();
        return $this->xmlResponse($xml, 'application/xml');
    }

    #[Get('/sitemaps/threads-{page:int}.xml', name: 'sitemap.threads')]
    public function threadSitemap(int $page): Response
    {
        $forums = $this->public->forumIds();
        if ($forums === [] || $page < 1 || $page > $this->threadPages()) {
            $this->notFound();
        }
        $rows = $this->db->select(
            "SELECT id, title, last_post_at FROM threads WHERE id > ? AND id <= ? AND state = 'visible' AND node_id IN (?) ORDER BY id",
            [($page - 1) * self::SITEMAP_CHUNK, $page * self::SITEMAP_CHUNK, $forums],
        );
        $xml = $this->urlset();
        foreach ($rows as $row) {
            $this->urlEntry($xml, absolute_route('thread', ['id' => (int) $row['id'], 'slug' => Str::slug((string) $row['title'])]), (int) $row['last_post_at']);
        }
        $xml->endElement();
        return $this->xmlResponse($xml, 'application/xml');
    }

    /**
     * The IndexNow key file: search engines fetch it to check that the
     * addresses they were sent come from this board.
     */
    #[Get('/{key:hex}.txt', name: 'indexnow.key')]
    public function indexNowKey(string $key): Response
    {
        if (!$this->indexNow->isKey($key)) {
            $this->notFound();
        }
        return new Response($key, 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-cache']);
    }

    #[Get('/robots.txt', name: 'robots')]
    public function robots(): Response
    {
        $lines = ['User-agent: *'];
        if (!$this->public->isPublic() || $this->settings->bool(Setting::BoardClosed)) {
            $lines[] = 'Disallow: /';
        } else {
            foreach (self::PRIVATE_PATHS as $path) {
                $lines[] = 'Disallow: ' . $this->url('home') . ltrim($path, '/');
            }
            $lines[] = '';
            $lines[] = 'Sitemap: ' . absolute_route('sitemap');
        }
        return new Response(implode("\n", $lines) . "\n", 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    /**
     * The newest visible threads in the given forums, for a feed.
     *
     * @param list<int> $forumIds
     * @return list<array<string, scalar|null>>
     */
    private function newestThreads(array $forumIds): array
    {
        // Thread ids grow with time, so the primary key finds the newest ones without sorting.
        return $this->db->select(
            self::FEED_COLUMNS . " FROM threads t LEFT JOIN posts p ON p.id = t.first_post_id
             WHERE t.node_id IN (?) AND t.state = 'visible' ORDER BY t.id DESC LIMIT " . self::FEED_ENTRIES,
            [$forumIds],
        );
    }

    /**
     * An Atom 1.0 feed (RFC 4287) of the given threads.
     *
     * @param list<array<string, scalar|null>> $rows
     */
    private function feed(Request $request, array $rows, string $title, string $self, string $alternate): Response
    {
        $updated = max([0, ...array_map(static fn (array $r): int => max((int) $r['created_at'], (int) $r['last_edit_at']), $rows)]);
        $etag = '"' . substr(hash('sha256', $self . '|' . $updated . '|' . implode(',', array_column($rows, 'id'))), 0, 32) . '"';
        if (($request->header('if-none-match') ?? '') === $etag) {
            return new Response('', 304, ['ETag' => $etag, 'Cache-Control' => 'public, max-age=600']);
        }

        $xml = $this->xml();
        $xml->startElementNs(null, 'feed', 'http://www.w3.org/2005/Atom');
        $xml->writeAttribute('xml:lang', $this->translator()->locale());
        $xml->writeElement('id', $self);
        $xml->writeElement('title', $title);
        $xml->writeElement('updated', gmdate(DATE_ATOM, $updated > 0 ? $updated : time()));
        $this->link($xml, 'self', $self, 'application/atom+xml');
        $this->link($xml, 'alternate', $alternate, 'text/html');
        $xml->startElement('generator');
        $xml->text('Inferno Forum');
        $xml->endElement();

        // The author of an article may have said better what it is about than its first lines do.
        $teasers = $this->articles->teasers(array_map(static fn (array $r): int => (int) $r['id'], $rows));
        foreach ($rows as $row) {
            $url = absolute_route('thread', ['id' => (int) $row['id'], 'slug' => Str::slug((string) $row['title'])]);
            $xml->startElement('entry');
            $xml->writeElement('id', $url);
            $xml->writeElement('title', (string) $row['title']);
            $this->link($xml, 'alternate', $url, 'text/html');
            $xml->writeElement('published', gmdate(DATE_ATOM, (int) $row['created_at']));
            $xml->writeElement('updated', gmdate(DATE_ATOM, max((int) $row['created_at'], (int) $row['last_edit_at'])));
            $xml->startElement('author');
            $xml->writeElement('name', (string) $row['username']);
            if ((int) $row['user_id'] > 0) {
                $xml->writeElement('uri', absolute_route('member', ['id' => (int) $row['user_id'], 'slug' => Str::slug((string) $row['username'])]));
            }
            $xml->endElement();
            $forum = $this->nodes->find((int) $row['node_id']);
            if ($forum !== null) {
                $xml->startElement('category');
                $xml->writeAttribute('term', $forum->title);
                $xml->endElement();
            }
            $xml->startElement('summary');
            $xml->writeAttribute('type', 'text');
            // Featured threads bring the team's excerpt along.
            $xml->text((string) ($row['summary'] ?? $teasers[(int) $row['id']] ?? Str::limit(PlainText::forExcerpt((string) ($row['message_html'] ?? '')), 500)));
            $xml->endElement();
            $xml->endElement();
        }
        $xml->endElement();
        return $this->xmlResponse($xml, 'application/atom+xml', ['ETag' => $etag, 'Cache-Control' => 'public, max-age=600']);
    }

    private function threadPages(): int
    {
        $maxId = (int) $this->db->scalar("SELECT MAX(id) FROM threads WHERE state = 'visible'");
        return max(1, (int) ceil($maxId / self::SITEMAP_CHUNK));
    }

    private function xml(): XMLWriter
    {
        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->startDocument('1.0', 'UTF-8');
        return $xml;
    }

    private function urlset(): XMLWriter
    {
        $xml = $this->xml();
        $xml->startElementNs(null, 'urlset', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        return $xml;
    }

    private function urlEntry(XMLWriter $xml, string $location, int $modified): void
    {
        $xml->startElement('url');
        $xml->writeElement('loc', $location);
        if ($modified > 0) {
            $xml->writeElement('lastmod', gmdate(DATE_ATOM, $modified));
        }
        $xml->endElement();
    }

    private function sitemapEntry(XMLWriter $xml, string $location): void
    {
        $xml->startElement('sitemap');
        $xml->writeElement('loc', $location);
        $xml->endElement();
    }

    private function link(XMLWriter $xml, string $rel, string $href, string $type): void
    {
        $xml->startElement('link');
        $xml->writeAttribute('rel', $rel);
        $xml->writeAttribute('type', $type);
        $xml->writeAttribute('href', $href);
        $xml->endElement();
    }

    /**
     * @param array<string, string> $headers
     */
    private function xmlResponse(XMLWriter $xml, string $type, array $headers = []): Response
    {
        $xml->endDocument();
        return new Response($xml->outputMemory(), 200, ['Content-Type' => $type . '; charset=utf-8', 'Cache-Control' => 'public, max-age=3600', ...$headers]);
    }

    private function translator(): Translator
    {
        return Runtime::translator();
    }
}
