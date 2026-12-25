<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Layout\Menu;
use Inferno\Layout\MenuEditor;
use Inferno\Layout\MenuLink;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/** The menus and the blocks around the forum list, as administrators arrange them. */
final class LayoutTest extends ForumTestCase
{
    public function testANewBoardHasMenusAndBlocks(): void
    {
        $guest = $this->newClient()->get('/')->assertOk();
        self::assertSame(['Forums', 'What’s new', 'Members'], $this->menu($guest));
        self::assertSame(['Forums', 'What’s new', 'Members', 'Online now', 'Team', 'Contact', 'Formatting help'], $this->footer($guest));
        $guest->assertSee('Members online')->assertSee('Board statistics');
        $this->startThread($this->memberClient('Mira'), 'Something to read');
        $this->newClient()->get('/')->assertSee('Latest posts')->assertSee('Something to read');
    }

    public function testLinksGoWhereAdministratorsPutThem(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/menus')->assertOk()->assertSee('Main menu')->assertSee('Footer');
        $admin->get('/admin/menus/create/main')->assertOk()->assertSee('Unanswered')->assertSee('name="active" value="1" checked');
        $admin->post('/admin/menus/create/main', ['standard' => 'unanswered', 'title' => '', 'icon' => '', 'audience' => 'everyone', 'active' => '1'])->assertRedirect('/admin/menus');
        $admin->post('/admin/menus/create/main', ['standard' => '', 'url' => 'https://shop.example.org/', 'title' => 'Shop', 'icon' => 'heart', 'audience' => 'members', 'active' => '1'])->assertRedirect('/admin/menus');
        $admin->post('/admin/menus/create/main', ['standard' => '', 'url' => '/tags', 'title' => 'By topic', 'icon' => '', 'audience' => 'guests', 'active' => '1'])->assertRedirect('/admin/menus');

        $mira = $this->memberClient('Mira');
        $page = $mira->get('/')->assertSee('href="https://shop.example.org/" rel="noopener"')->assertSee('/whats-new?tab=unanswered');
        self::assertSame(['Forums', 'What’s new', 'Members', 'Unanswered', 'Shop'], $this->menu($page));
        self::assertSame(['Forums', 'What’s new', 'Members', 'Unanswered', 'By topic'], $this->menu($this->newClient()->get('/')));
        // A form that was refused keeps what was chosen.
        $admin->post('/admin/menus/create/main', ['standard' => '', 'url' => 'nowhere', 'title' => 'X', 'icon' => '', 'audience' => 'staff'], ['Referer' => 'http://localhost/admin/menus/create/main'])->assertRedirect('/admin/menus/create/main');
        $admin->get('/admin/menus/create/main')->assertSee('Enter a path that begins with a slash')->assertSee('value="nowhere"')->assertDontSee('name="active" value="1" checked');

        // Another wording, first, and one hidden.
        $forums = (int) $this->scalar("SELECT id FROM menu_items WHERE place = 'main' AND standard = 'forums'");
        $admin->post("/admin/menus/{$forums}/edit", ['title' => 'Talk', 'icon' => 'coffee', 'audience' => 'everyone', 'active' => '1'])->assertRedirect('/admin/menus');
        $new = (int) $this->scalar("SELECT id FROM menu_items WHERE place = 'main' AND standard = 'whats_new'");
        $admin->post("/admin/menus/{$new}/edit", ['title' => '', 'icon' => '', 'audience' => 'everyone'])->assertRedirect('/admin/menus');
        $members = (int) $this->scalar("SELECT id FROM menu_items WHERE place = 'main' AND standard = 'members'");
        $admin->post('/admin/menus/move/main', ['entry' => "item-{$members}", 'direction' => 'up']);
        $admin->post('/admin/menus/move/main', ['entry' => "item-{$members}", 'direction' => 'up']);
        $admin->post('/admin/menus/move/main', ['entry' => "item-{$members}", 'direction' => 'up']);
        self::assertSame(['Members', 'Talk', 'Unanswered', 'Shop'], $this->menu($mira->get('/')));
        self::assertSame('Forums', $this->footer($mira->get('/'))[0], 'The footer has links of its own.');

        $admin->post("/admin/menus/{$members}/delete")->assertRedirect('/admin/menus');
        self::assertSame(['Talk', 'Unanswered', 'Shop'], $this->menu($mira->get('/')));
        $admin->get('/admin/menus/create/main')->assertOk()->assertSee('<option value="members"');
        $admin->post('/admin/menus/create/main', ['standard' => 'forums', 'title' => '', 'icon' => '', 'audience' => 'everyone', 'active' => '1'], ['Referer' => 'http://localhost/admin/menus/create/main'])
            ->assertRedirect('/admin/menus/create/main');
        $admin->get('/admin/log')->assertSee('Removed a link from a menu')->assertSee('Reordered a menu');
    }

    public function testPagesStandAmongTheLinks(): void
    {
        $admin = $this->adminClient();
        foreach (['rules' => 'Rules', 'about' => 'About us'] as $slug => $title) {
            $admin->post('/admin/pages/create', ['slug' => $slug, 'audience' => 'everyone', 'placement' => 'navigation', 'display_order' => '0', 'published' => '1', 'locale' => 'en', 'title' => $title, 'message' => 'Text']);
        }
        $guest = $this->newClient();
        self::assertSame(['Forums', 'What’s new', 'Members', 'Rules', 'About us'], $this->menu($guest->get('/')));
        self::assertSame('Rules', $this->current($guest->get('/pages/rules')));

        $rules = (int) $this->scalar("SELECT id FROM pages WHERE slug = 'rules'");
        $admin->get('/admin/menus')->assertSee('/pages/rules');
        $admin->post('/admin/menus/move/main', ['entry' => "page-{$rules}", 'direction' => 'up'])->assertRedirect('/admin/menus#menu-main');
        self::assertSame(['Forums', 'What’s new', 'Rules', 'Members', 'About us'], $this->menu($guest->get('/')));
        // What is added later still goes to the end.
        $admin->post('/admin/pages/create', ['slug' => 'faq', 'audience' => 'everyone', 'placement' => 'navigation', 'display_order' => '0', 'published' => '1', 'locale' => 'en', 'title' => 'FAQ', 'message' => 'Text']);
        self::assertSame(['Forums', 'What’s new', 'Rules', 'Members', 'About us', 'FAQ'], $this->menu($guest->get('/')));
    }

    public function testALinkIsLeftOutWhereItLeadsNowhere(): void
    {
        $admin = $this->adminClient();
        self::assertNotContains('Groups', $this->footer($admin->get('/')), 'No group is open to anybody.');
        $this->app()->container->get(Settings::class)->save(['contact_form' => 'off']);
        static::$db->upsert('permission_entries', ['group_id' => 1, 'node_id' => 0, 'permission' => 'general.view_member_list', 'value' => 3], ['group_id', 'node_id', 'permission']);
        $this->app()->container->get(\Inferno\Permission\PermissionService::class)->rebuildAll();
        $guest = $this->newClient()->get('/');
        self::assertSame(['Forums', 'What’s new'], $this->menu($guest));
        self::assertNotContains('Contact', $this->footer($guest));
        self::assertContains('Members', $this->menu($admin->get('/')));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function addresses(): iterable
    {
        yield 'a path' => ['/pages/rules?x=1#top', '/pages/rules?x=1#top'];
        yield 'the start page' => ['/', '/'];
        yield 'another website' => [' https://example.org/a b ', 'https://example.org/a%20b'];
        yield 'another website, clean' => ['https://example.org/a', 'https://example.org/a'];
        yield 'e-mail' => ['mailto:team@example.org', 'mailto:team@example.org'];
        yield 'a script' => ['javascript:alert(1)', null];
        yield 'data' => ['data:text/html,x', null];
        yield 'another host without a scheme' => ['//example.org', null];
        yield 'the same, as browsers read it' => ['/\\example.org', null];
        yield 'no address' => ['rules', null];
        yield 'nothing' => ['', null];
    }

    #[DataProvider('addresses')]
    public function testLinksLeadOnlyToAddresses(string $input, ?string $address): void
    {
        self::assertSame($address, MenuEditor::address($input));
    }

    public function testKnowsWhichLinkAPageBelongsTo(): void
    {
        $forums = new MenuLink('/', 'Forums', '', ['forums', 'forum']);
        $new = new MenuLink('/new', 'New', '', ['whats-new']);
        $popular = new MenuLink('/popular', 'Popular', '', ['whats-new#popular']);
        $members = new MenuLink('/members', 'Members', '', ['members', 'member', 'staff']);
        $team = new MenuLink('/staff', 'Team', '', ['staff']);
        $links = [$forums, $new, $popular, $members, $team];
        self::assertSame($new, Menu::current($links, 'whats-new', 'posts'));
        self::assertSame($popular, Menu::current($links, 'whats-new', 'popular'));
        self::assertSame($team, Menu::current($links, 'staff'), 'It is about nothing else.');
        self::assertSame($members, Menu::current([$forums, $members], 'staff'));
        self::assertNull(Menu::current($links, 'search'));
        self::assertSame($forums, Menu::current($links, 'home'));
        $this->app()->container->get(Settings::class)->save(['start_page' => 'latest']);
        $this->newClient()->get('/')->assertOk();
        self::assertSame($new, Menu::current($links, 'home', 'threads'));
    }

    public function testBlocksShowWhatAdministratorsChose(): void
    {
        $admin = $this->adminClient();
        $mira = $this->memberClient('Mira');
        $this->startThread($mira, 'Nobody answered');
        $admin->get('/admin/blocks')->assertOk()->assertSee('Above the forums')->assertSee('Threads without a reply');
        $admin->get('/admin/blocks/create/text')->assertOk();
        $admin->post('/admin/blocks/create/text', ['place' => 'index_top', 'title' => 'Welcome', 'message' => 'Read the **rules** first. <script>alert(1)</script>', 'audience' => 'guests', 'active' => '1'])->assertRedirect('/admin/blocks');
        $admin->post('/admin/blocks/create/unanswered', ['place' => 'index_sidebar', 'title' => '', 'items' => '3', 'audience' => 'everyone', 'active' => '1'])->assertRedirect('/admin/blocks');
        $admin->get('/admin/blocks/create/unanswered')->assertStatus(404);

        $guest = $this->newClient()->get('/')->assertSee('Welcome')->assertSee('Read the <strong>rules</strong> first.')->assertDontSee('<script>alert(1)');
        $guest->assertSee('Without a reply')->assertSee('Nobody answered');
        self::assertLessThan(strpos($guest->body(), 'class="node-list'), strpos($guest->body(), 'Read the <strong>'), 'Above the forums.');
        $mira->get('/')->assertDontSee('Read the <strong>rules</strong>');

        // Below the forums, for members, with other words.
        $text = (int) $this->scalar("SELECT id FROM blocks WHERE kind = 'text'");
        $admin->get("/admin/blocks/{$text}/edit")->assertOk()->assertSee('Read the **rules** first.');
        $admin->post("/admin/blocks/{$text}/edit", ['place' => 'index_bottom', 'title' => '', 'message' => 'Thanks for *reading*.', 'audience' => 'members', 'active' => '1'])->assertRedirect('/admin/blocks');
        $page = $mira->get('/')->assertSee('Thanks for <em>reading</em>.');
        self::assertGreaterThan(strpos($page->body(), 'class="node-list'), strpos($page->body(), 'Thanks for <em>'));
        $admin->get('/admin/log')->assertSee('Changed a block');
        $admin->post("/admin/blocks/{$text}/edit", ['place' => 'index_sidebar', 'message' => '', 'audience' => 'members'], ['Referer' => "http://localhost/admin/blocks/{$text}/edit"])->assertRedirect("/admin/blocks/{$text}/edit");
        // One that has no business there.
        $featured = (int) $this->scalar("SELECT id FROM blocks WHERE kind = 'featured'");
        $admin->post("/admin/blocks/{$featured}/edit", ['place' => 'index_sidebar', 'audience' => 'everyone', 'active' => '1']);
        self::assertSame('index_top', $this->scalar('SELECT place FROM blocks WHERE id = ?', [$featured]));
    }

    public function testBlocksAreOrderedAndHidden(): void
    {
        $admin = $this->adminClient();
        $id = fn (string $kind): int => (int) $this->scalar('SELECT id FROM blocks WHERE kind = ?', [$kind]);
        $admin->post("/admin/blocks/{$id('statistics')}/move", ['direction' => 'up'])->assertRedirect('/admin/blocks#place-index_sidebar');
        $admin->post("/admin/blocks/{$id('online')}/move", ['direction' => 'up']);
        self::assertSame(['online', 'birthdays', 'statistics', 'latest_posts'], static::$db->strings("SELECT kind FROM blocks WHERE place = 'index_sidebar' ORDER BY display_order"));

        // Without any there is no sidebar.
        static::$db->execute('UPDATE blocks SET is_active = ?', [false]);
        $this->cache->clear();
        $admin->get('/')->assertOk()->assertDontSee('<aside class="sidebar"')->assertDontSee('with-sidebar');
        $admin->post("/admin/blocks/{$id('online')}/delete")->assertRedirect('/admin/blocks');
        $admin->get('/admin/blocks')->assertOk()->assertSee('/admin/blocks/create/online');
    }

    /** What a block lists, each reader may read. */
    public function testListsShowOnlyWhatTheReaderMayRead(): void
    {
        $admin = $this->adminClient();
        foreach (['popular', 'unanswered'] as $kind) {
            $admin->post("/admin/blocks/create/{$kind}", ['place' => 'index_sidebar', 'title' => '', 'items' => '5', 'audience' => 'everyone', 'active' => '1']);
        }
        $this->startThread($admin, 'Internal matters');
        static::$db->upsert('permission_entries', ['group_id' => 1, 'node_id' => self::GENERAL, 'permission' => 'forum.view_threads', 'value' => 3], ['group_id', 'node_id', 'permission']);
        $this->app()->container->get(\Inferno\Permission\PermissionService::class)->rebuildAll();
        $admin->get('/')->assertSee('Internal matters');
        $this->newClient()->get('/')->assertDontSee('Internal matters');
    }

    public function testWordsComeInTheReadersLanguage(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/menus/create/main', ['standard' => '', 'url' => '/pages/x', 'title' => 'Start here', 'icon' => '', 'audience' => 'everyone', 'active' => '1']);
        $admin->post('/admin/blocks/create/text', ['place' => 'index_top', 'title' => 'Welcome', 'message' => 'Hello **there**.', 'audience' => 'everyone', 'active' => '1']);
        $item = (int) $this->scalar("SELECT id FROM menu_items WHERE url = '/pages/x'");
        $block = (int) $this->scalar("SELECT id FROM blocks WHERE kind = 'text'");
        $admin->get('/admin/translations?kind=menu&locale=de')->assertOk()->assertSee('Start here');
        $admin->post('/admin/translations', ['kind' => 'menu', 'locale' => 'de', "menu-{$item}-title" => 'Hier anfangen'])->assertRedirect();
        $admin->post('/admin/translations', ['kind' => 'block', 'locale' => 'de', "block-{$block}-title" => 'Willkommen', "block-{$block}-body" => 'Hallo **du**.'])->assertRedirect();

        $german = $this->newClient();
        $german->get('/');
        $german->post('/language', ['locale' => 'de']);
        $page = $german->get('/')->assertSee('Willkommen')->assertSee('Hallo <strong>du</strong>.');
        self::assertSame(['Foren', 'Neuigkeiten', 'Mitglieder', 'Hier anfangen'], $this->menu($page));
        $this->newClient()->get('/')->assertSee('Hello <strong>there</strong>.')->assertSee('Start here');
    }

    public function testOnlyThoseWhoSetUpTheBoardMay(): void
    {
        $mira = $this->memberClient('Mira');
        foreach (['/admin/menus', '/admin/menus/create/main', '/admin/blocks', '/admin/blocks/create/text'] as $path) {
            $mira->get($path)->assertStatus(403);
        }
        $mira->post('/admin/menus/move/main', ['entry' => 'item-1', 'direction' => 'down'])->assertStatus(403);
        $mira->post('/admin/blocks/1/delete')->assertStatus(403);
        $this->adminClient()->get('/admin/menus/create/elsewhere')->assertStatus(404);
    }

    /** @return list<string> the wording of the links in the main menu */
    private function menu(TestResponse $page): array
    {
        return $this->links($page, '~<nav class="primary-nav"[^>]*>(.*?)</nav>~s');
    }

    /** @return list<string> */
    private function footer(TestResponse $page): array
    {
        return $this->links($page, '~<div class="app-footer__links">\s*<strong[^>]*>[^<]*</strong>(.*?)</div>~s');
    }

    private function current(TestResponse $page): ?string
    {
        return preg_match('~<a class="primary-nav__link is-active"[^>]*>(.*?)</a>~s', $page->body(), $m) === 1 ? trim(strip_tags($m[1])) : null;
    }

    /** @return list<string> */
    private function links(TestResponse $page, string $within): array
    {
        self::assertSame(1, preg_match($within, $page->body(), $part));
        preg_match_all('~<a [^>]*>(.*?)</a>~s', $part[1] ?? '', $links);
        return array_map(static fn (string $link): string => html_entity_decode(trim(strip_tags($link)), ENT_QUOTES | ENT_HTML5), $links[1]);
    }
}
