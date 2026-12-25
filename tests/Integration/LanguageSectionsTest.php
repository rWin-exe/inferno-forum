<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Api\ApiKeys;
use Inferno\Api\ApiScope;
use Inferno\Permission\PermissionValue;
use Inferno\Tests\Support\TestClient;
use Override;

/**
 * Forums in one language: their list at /de, what other lists leave out, and
 * the language guests read them in.
 */
final class LanguageSectionsTest extends ForumTestCase
{
    /** A category with a forum in German, and one in English; the forums of the installation are for everyone. */
    private int $german;
    private int $english;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $admin = $this->adminClient();
        $this->german = $this->forum($admin, 'Werkstatt', $this->forum($admin, 'Auf Deutsch', 0, 'de', 'category'));
        $this->english = $this->forum($admin, 'Workshop', $this->forum($admin, 'In English', 0, 'en', 'category'));
    }

    public function testEachLanguageHasAListOfItsOwn(): void
    {
        $german = $this->newClient()->get('/de')->assertOk();
        // Guests who picked no language read the list in its own.
        $german->assertSee('<html lang="de"')->assertSee('Foren · Deutsch')->assertSee('Werkstatt')->assertSee('Allgemeines')->assertDontSee('Workshop')
            ->assertSee('<link rel="canonical" href="http://localhost/de">')
            ->assertSee('<link rel="alternate" hreflang="en" href="http://localhost/en">')
            ->assertSee('<link rel="alternate" hreflang="x-default" href="http://localhost/">')
            ->assertSee('href="http://localhost/feeds/de/threads.atom"')
            ->assertSee('<a href="/de" lang="de" hreflang="de" aria-current="page">Deutsch</a>');
        $this->newClient()->get('/en')->assertOk()->assertSee('<html lang="en"')->assertSee('<link rel="alternate" hreflang="de" href="http://localhost/de">')->assertSee('Workshop')->assertDontSee('Werkstatt');

        $this->newClient()->get('/DE')->assertStatus(301)->assertRedirect('/de');
        $this->newClient()->get('/de/')->assertStatus(301)->assertRedirect('/de');
        foreach (['/fr', '/pt-BR', '/xyz'] as $none) {
            $this->newClient()->get($none)->assertStatus(404);
        }

        // Members keep their language and only see the other forums.
        $this->memberClient('Mira')->get('/de')->assertOk()->assertSee('<html lang="en"')->assertSee('Werkstatt')->assertDontSee('Workshop');
        // A guest's own choice counts as well, and the switch leads to the other list.
        $guest = $this->newClient();
        $guest->post('/language', ['locale' => 'en'], ['Referer' => 'http://localhost/de'])->assertRedirect('/en');
        $guest->get('/de')->assertSee('<html lang="en"')->assertSee('Werkstatt');
    }

    public function testTheForumListShowsWhatTheReaderReads(): void
    {
        $this->newClient()->get('/')->assertSee('Workshop')->assertDontSee('Werkstatt')->assertSee('General Discussion')
            ->assertSee('<a href="/en" lang="en" hreflang="en" aria-current="true">English</a>')->assertSee('<a href="/de" lang="de" hreflang="de" >Deutsch</a>')
            ->assertDontSee('#forum-languages');
        $this->newClient()->get('/', ['Accept-Language' => 'de'])->assertSee('Werkstatt')->assertDontSee('Workshop');

        $mira = $this->memberClient('Mira');
        $mira->get('/')->assertSee('Workshop')->assertDontSee('Werkstatt')->assertSee('/account/preferences#forum-languages');
        $this->choose($mira, ['de', 'en']);
        self::assertSame('de,en', $this->scalar("SELECT forum_languages FROM users WHERE username = 'Mira'"));
        $mira->get('/')->assertSee('Workshop')->assertSee('Werkstatt');
        $this->choose($mira, []);
        self::assertSame('', $this->scalar("SELECT forum_languages FROM users WHERE username = 'Mira'"));
        $mira->get('/')->assertDontSee('Workshop')->assertDontSee('Werkstatt')->assertSee('General Discussion');

        // What goes with the interface is no choice of its own: it changes along with it.
        $this->choose($mira, ['en']);
        self::assertNull($this->scalar("SELECT forum_languages FROM users WHERE username = 'Mira'"));
        $this->choose($mira, ['en'], 'de');
        self::assertNull($this->scalar("SELECT forum_languages FROM users WHERE username = 'Mira'"));
        $mira->get('/')->assertSee('Werkstatt')->assertDontSee('Workshop');

        // Whoever reads the board in a language without forums sees them all.
        static::$db->execute("UPDATE nodes SET language = '' WHERE language = 'de'");
        $this->cache->clear();
        $mira->get('/')->assertSee('Werkstatt')->assertSee('Workshop');
        $mira->get('/de')->assertStatus(404);
    }

    public function testListsLeaveOutOtherLanguagesAndSaySo(): void
    {
        $author = $this->memberClient('Jonas');
        $german = $this->startThread($author, 'Welcher Hobel für Eiche', 'Ich suche einen **Hobel**.', $this->german);
        $english = $this->startThread($author, 'Which plane for oak', 'Looking for a plane.', $this->english);
        $everyone = $this->startThread($author, 'Photos of our benches', 'Post yours.');

        static::$db->execute('UPDATE posts SET reaction_score = 3');

        $mira = $this->memberClient('Mira');
        foreach (['/whats-new', '/whats-new?tab=posts', '/whats-new?tab=unanswered', '/whats-new?tab=unread', '/whats-new/best'] as $list) {
            $mira->get($list)->assertOk()->assertSee('Which plane for oak')->assertSee('Photos of our benches')->assertDontSee('Welcher Hobel')
                ->assertSee('Languages left out: <a href="/de" lang="de" hreflang="de">Deutsch</a>.')->assertSee('Choose languages');
        }
        $mira->get('/')->assertDontSee('Welcher Hobel');
        $mira->get('/de')->assertSee('Welcher Hobel')->assertDontSee('Which plane');
        $this->newClient()->get('/whats-new', ['Accept-Language' => 'de'])->assertSee('Welcher Hobel')->assertDontSee('Which plane')->assertSee('Ausgelassene Sprachen: <a href="/en"');

        // Nobody is kept out: links, search and what one follows lead there.
        $mira->follow($mira->get("/threads/{$german}"))->assertOk()->assertSee('Welcher Hobel');
        $mira->post('/members/' . (int) $this->scalar("SELECT id FROM users WHERE username = 'Jonas'") . '/follow', ['follow' => '1']);
        $mira->get('/whats-new?tab=following')->assertSee('Welcher Hobel')->assertSee('Which plane')->assertDontSee('Languages left out');

        $this->choose($mira, ['de', 'en']);
        $mira->get('/whats-new')->assertSee('Welcher Hobel')->assertSee('Which plane')->assertDontSee('Languages left out');

        // Featured threads as well, on the start page and on their own.
        $admin = $this->adminClient();
        foreach ([$german, $english, $everyone] as $thread) {
            $admin->post("/threads/{$thread}/feature", ['excerpt' => ''])->assertRedirect();
        }
        $this->newClient()->get('/featured')->assertSee('Which plane')->assertSee('Photos of our benches')->assertDontSee('Welcher Hobel')->assertSee('Languages left out');
        self::assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM featured_threads'));
    }

    public function testPagesOfASectionSpeakItsLanguage(): void
    {
        $author = $this->memberClient('Jonas');
        $thread = $this->startThread($author, 'Welcher Hobel für Eiche', 'Ich suche einen **Hobel**.', $this->german);

        // Without a choice, guests read the section in its language, whatever their browser asks for.
        foreach (["/forums/{$this->german}", "/threads/{$thread}"] as $address) {
            $guest = $this->newClient();
            $page = $guest->follow($guest->get($address, ['Accept-Language' => 'en']))->assertOk()->assertSee('<html lang="de"')->assertSee('Welcher Hobel');
            // Nothing to mark: the page is in German itself. Its way back leads to the German list.
            $page->assertSee('<li><a href="/de">Foren</a></li>')->assertDontSee('<span lang="de">');
        }
        $guest = $this->newClient();
        $guest->post('/language', ['locale' => 'en'], ['Referer' => "http://localhost/threads/{$thread}"]);
        $guest->follow($guest->get("/threads/{$thread}"))->assertSee('<html lang="en"')
            // In an English page, what members wrote is marked as German.
            ->assertSee('<span lang="de">Welcher Hobel für Eiche</span>')->assertSee('data-post-body dir="auto" lang="de">')->assertSee('<li><a href="/de">Forums</a></li>');

        $mira = $this->memberClient('Mira');
        $page = $mira->follow($mira->get("/threads/{$thread}"))->assertSee('<html lang="en"')->assertSee('name="message" lang="de"');
        $page->assertSee('<li><a href="/de">Forums</a></li>');
        $mira->follow($mira->get('/forums/' . self::GENERAL))->assertSee('<li><a href="/">Forums</a></li>');
        $this->choose($mira, ['de', 'en']);
        $mira->follow($mira->get("/threads/{$thread}"))->assertSee('<li><a href="/">Forums</a></li>');

        // A page a guest is refused does not tell what language its forum is in.
        $admin = $this->adminClient();
        $admin->post("/admin/nodes/{$this->german}/permissions", ['group' => 1, 'perm' => ['forum.view' => PermissionValue::Never->value]])->assertRedirect();
        foreach (["/forums/{$this->german}", "/threads/{$thread}", '/de'] as $address) {
            $refused = $this->newClient()->get($address, ['Accept-Language' => 'en']);
            self::assertContains($refused->status(), [403, 404, 302, 303], $address);
            self::assertStringNotContainsString('Hobel', $refused->body());
        }
        $this->newClient()->get("/threads/{$thread}", ['Accept-Language' => 'en'])->assertDontSee('<html lang="de"');
        $this->newClient()->get('/')->assertOk()->assertDontSee('hreflang="de"');
    }

    public function testFeedsSitemapAndApiKnowTheLanguages(): void
    {
        $author = $this->memberClient('Jonas');
        $this->startThread($author, 'Welcher Hobel für Eiche', 'Ich suche einen Hobel.', $this->german);
        $this->startThread($author, 'Which plane for oak', 'Looking for a plane.', $this->english);
        $this->startThread($author, 'Photos of our benches', 'Post yours.');

        $feed = $this->newClient()->get('/feeds/de/threads.atom')->assertOk()->body();
        self::assertStringContainsString('new threads (Deutsch)', $feed);
        self::assertStringContainsString('Welcher Hobel', $feed);
        self::assertStringContainsString('Photos of our benches', $feed);
        self::assertStringNotContainsString('Which plane', $feed);
        $this->newClient()->get('/feeds/fr/threads.atom')->assertStatus(404);
        self::assertStringContainsString('Which plane', $this->newClient()->get('/feeds/threads.atom')->body());

        $sitemap = $this->newClient()->get('/sitemaps/forums.xml')->assertOk()->body();
        self::assertStringContainsString('<loc>http://localhost/de</loc>', $sitemap);
        self::assertStringContainsString('<loc>http://localhost/en</loc>', $sitemap);

        // Keys see every forum the member may see, whatever the member reads.
        $jonas = (int) $this->scalar("SELECT id FROM users WHERE username = 'Jonas'");
        $key = ['Authorization' => 'Bearer ' . $this->app()->container->get(ApiKeys::class)->create('Test key', $jonas, [ApiScope::Read], 0, 1)[0]];
        $languages = array_column($this->newClient()->get('/api/v1/forums', $key)->assertOk()->json()['data'], 'language', 'id');
        self::assertSame(['de', 'en', null], [$languages[$this->german], $languages[$this->english], $languages[self::GENERAL]]);
        self::assertSame('de', $this->newClient()->get("/api/v1/forums/{$this->german}", $key)->assertOk()->json()['data']['language']);
    }

    public function testCategoriesDecideForWhatIsBelow(): void
    {
        $admin = $this->adminClient();
        $category = (int) $this->scalar('SELECT parent_id FROM nodes WHERE id = ?', [$this->german]);
        $admin->get('/admin/nodes')->assertOk()->assertSee('<span class="pill" lang="de">Deutsch</span>');
        $admin->get("/admin/nodes/{$category}/edit")->assertOk()->assertSee('<option value="de" lang="de" selected>Deutsch</option>');
        $admin->post('/admin/nodes/create', $this->form('Side room', $category, 'en', 'forum'), ['Referer' => 'http://localhost/admin/nodes/create'])->assertRedirect('/admin/nodes/create');
        $admin->get('/admin/nodes/create')->assertSee('Everything in the category above is in Deutsch, this forum as well.');
        $admin->post('/admin/nodes/create', $this->form('Side room', 0, 'tlh', 'forum'), ['Referer' => 'http://localhost/admin/nodes/create'])->assertRedirect('/admin/nodes/create');

        // A forum in German needs no German name.
        $admin->get('/admin/translations?kind=forum&locale=de')->assertOk()->assertSee('Workshop')->assertDontSee('Werkstatt');
        $admin->post("/admin/nodes/{$category}/edit", $this->form('Auf Deutsch', 0, '', 'category'))->assertRedirect('/admin/nodes');
        $this->newClient()->get('/de')->assertStatus(404);
        $this->newClient()->get('/')->assertSee('Werkstatt');
        $admin->get('/admin/translations?kind=forum&locale=de')->assertSee('Werkstatt');
        $admin->get('/admin/log')->assertOk()->assertSee('Language');
    }

    /**
     * @param list<string> $languages
     */
    private function choose(TestClient $member, array $languages, string $locale = 'en'): void
    {
        $member->post('/account/preferences', [
            'theme' => 'auto', 'locale' => $locale, 'timezone' => 'UTC', 'forum_languages_asked' => '1', 'forum_languages' => $languages,
        ])->assertRedirect('/account/preferences');
    }

    private function forum(TestClient $admin, string $title, int $parent, string $language = '', string $type = 'forum'): int
    {
        $admin->post('/admin/nodes/create', $this->form($title, $parent, $language, $type))->assertRedirect('/admin/nodes');
        return (int) $this->scalar('SELECT id FROM nodes WHERE title = ?', [$title]);
    }

    /**
     * @return array<string, string>
     */
    private function form(string $title, int $parent, string $language, string $type): array
    {
        return [
            'title' => $title, 'description' => '', 'node_type' => $type, 'parent_id' => (string) $parent, 'display_order' => '90', 'icon' => '', 'link_url' => '',
            'forum_mode' => 'discussions', 'default_sort' => 'last_post', 'allow_posting' => '1', 'count_messages' => '1', 'language' => $language,
        ];
    }
}
