<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

final class PagesTest extends ForumTestCase
{
    public function testTheTeamWritesAPageThatEveryoneReads(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/pages')->assertOk()->assertSee('No pages yet');
        $created = $admin->post('/admin/pages/create', $this->fields(['slug' => 'legal-notice', 'title' => 'Legal notice', 'message' => "## Operator\n\nJane Doe, *Example Street 1*"]));
        $id = $this->lastPage();
        $created->assertRedirect("/admin/pages/{$id}/edit?locale=en");

        // A draft is only for the team, as a preview.
        $this->newClient()->get('/pages/legal-notice')->assertStatus(404);
        $admin->get('/pages/legal-notice')->assertOk()->assertSee('not published yet')->assertSee('<em>Example Street 1</em>');

        $admin->post("/admin/pages/{$id}/edit", $this->fields(['slug' => 'legal-notice', 'title' => 'Legal notice', 'message' => "## Operator\n\nJane Doe, *Example Street 1*", 'published' => '1']))->assertRedirect();
        $guest = $this->newClient();
        $page = $guest->get('/pages/legal-notice')->assertOk();
        $page->assertSee('<h1>Legal notice</h1>')->assertDontSee('not published yet')->assertDontSee("/admin/pages/{$id}/edit");
        // Linked from the footer, listed in the sitemap.
        $guest->get('/')->assertOk()->assertSee('<a href="/pages/legal-notice">Legal notice</a>');
        $guest->get('/sitemaps/forums.xml')->assertOk()->assertSee('<loc>http://localhost/pages/legal-notice</loc>');
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM admin_log WHERE action IN ('page_create', 'page_update')"));
    }

    public function testReadersSeeTheirLanguageOrTheBoards(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/pages/create', $this->fields(['slug' => 'rules', 'title' => 'House rules', 'message' => 'Be kind.', 'published' => '1', 'placement' => 'navigation']));
        $id = $this->lastPage();
        $admin->post("/admin/pages/{$id}/edit", $this->fields(['slug' => 'rules', 'title' => 'Hausregeln', 'message' => 'Sei freundlich.', 'published' => '1', 'placement' => 'navigation', 'locale' => 'de']));

        $english = $this->newClient();
        $english->get('/pages/rules')->assertOk()->assertSee('Be kind.')->assertSee('lang="en"');
        $english->get('/')->assertSee('href="/pages/rules">');

        $mira = $this->memberClient('Mira');
        static::$db->execute("UPDATE users SET locale = 'de' WHERE username = 'Mira'");
        $mira->get('/pages/rules')->assertOk()->assertSee('Sei freundlich.')->assertSee('<h1>Hausregeln</h1>');
        $mira->get('/')->assertSee('Hausregeln</a>');

        // A language that has no text of its own falls back to the board's.
        $admin->post("/admin/pages/{$id}/delete", ['locale' => 'de'])->assertRedirect("/admin/pages/{$id}/edit");
        $mira->get('/pages/rules')->assertOk()->assertSee('Be kind.');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM pages'));
    }

    public function testAudiencesDecideWhoMayOpenAPage(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/pages/create', $this->fields(['slug' => 'members-faq', 'title' => 'Members FAQ', 'message' => 'For members.', 'published' => '1', 'audience' => 'members']));
        $admin->post('/admin/pages/create', $this->fields(['slug' => 'team-handbook', 'title' => 'Team handbook', 'message' => 'For the team.', 'published' => '1', 'audience' => 'staff']));

        $guest = $this->newClient();
        $guest->get('/pages/members-faq')->assertRedirect('/login');
        $guest->get('/')->assertDontSee('Members FAQ')->assertDontSee('Team handbook');
        $guest->get('/sitemaps/forums.xml')->assertDontSee('members-faq');

        $mira = $this->memberClient('Mira');
        $mira->get('/pages/members-faq')->assertOk()->assertSee('For members.');
        $mira->get('/pages/team-handbook')->assertStatus(404);
        $mira->get('/')->assertSee('Members FAQ')->assertDontSee('Team handbook');
        $admin->get('/pages/team-handbook')->assertOk();
    }

    public function testEveryVersionIsKeptToCompareAndRestore(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/pages/create', $this->fields(['slug' => 'faq', 'title' => 'FAQ', 'message' => 'Old answer about avatars.']));
        $id = $this->lastPage();
        $this->pass();
        $admin->post("/admin/pages/{$id}/edit", $this->fields(['slug' => 'faq', 'title' => 'FAQ', 'message' => 'New answer about avatars.']));
        // Saving without a change adds nothing.
        $admin->post("/admin/pages/{$id}/edit", $this->fields(['slug' => 'faq', 'title' => 'FAQ', 'message' => 'New answer about avatars.']));
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM page_revisions'));

        $first = (int) $this->scalar('SELECT MIN(id) FROM page_revisions');
        $history = $admin->get("/admin/pages/{$id}/history?locale=en&compare={$first}")->assertOk();
        $history->assertSee('<del><span class="visually-hidden">Removed: </span>Old</del>')->assertSee('<ins><span class="visually-hidden">Added: </span>New</ins>');

        $admin->post("/admin/pages/{$id}/restore/{$first}")->assertRedirect("/admin/pages/{$id}/edit?locale=en");
        self::assertSame('Old answer about avatars.', $this->scalar("SELECT body FROM page_translations WHERE page_id = ? AND locale = 'en'", [$id]));
        self::assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM page_revisions'));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM admin_log WHERE action = 'page_restore'"));
        // A revision of another page cannot be restored here.
        $admin->post('/admin/pages/create', $this->fields(['slug' => 'other', 'title' => 'Other', 'message' => 'Other text.']));
        $other = (int) $this->scalar('SELECT MAX(id) FROM page_revisions');
        $admin->post("/admin/pages/{$id}/restore/{$other}")->assertStatus(404);
    }

    public function testAddressesAreCheckedAndOnlyTheTeamManagesPages(): void
    {
        $admin = $this->adminClient();
        $back = ['Referer' => 'http://localhost/admin/pages/create'];
        foreach (['Legal Notice', 'legal--notice', '-legal', 'legal_notice', '../admin'] as $slug) {
            $admin->post('/admin/pages/create', $this->fields(['slug' => $slug]), $back)->assertRedirect('/admin/pages/create');
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM pages'));
        $admin->post('/admin/pages/create', $this->fields(['slug' => 'imprint']))->assertRedirect();
        $id = $this->lastPage();
        $admin->follow($admin->post('/admin/pages/create', $this->fields(['slug' => 'imprint']), $back))->assertSee('Another page already has this address.');

        $mira = $this->memberClient('Mira');
        $mira->get('/admin/pages')->assertStatus(403);
        $mira->post('/admin/pages/create', $this->fields(['slug' => 'mine']))->assertStatus(403);

        // Deleting the page takes its languages and history with it.
        $admin->post("/admin/pages/{$id}/delete")->assertRedirect('/admin/pages');
        foreach (['pages', 'page_translations', 'page_revisions'] as $table) {
            self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), $table);
        }
        $this->newClient()->get('/pages/imprint')->assertStatus(404);
    }

    public function testAccountDeletionKeepsThePageWithoutTheAuthor(): void
    {
        $this->createMember('Rhea', 'Member-password-1', group: 3);
        $rhea = $this->newClient();
        $rhea->login('Rhea', 'Member-password-1')->assertRedirect('/');
        $rhea->post('/admin/pages/create', $this->fields(['slug' => 'about', 'title' => 'About', 'message' => 'About us.']))->assertRedirect();
        $id = (int) $this->scalar("SELECT id FROM users WHERE username = 'Rhea'");
        $user = $this->app()->container->get(\Inferno\User\UserRepository::class)->find($id);
        self::assertNotNull($user);
        $this->app()->container->get(\Inferno\Privacy\AccountEraser::class)->erase($user);
        self::assertSame([0], array_map(intval(...), static::$db->column('SELECT user_id FROM page_revisions')));
        self::assertSame(0, (int) $this->scalar('SELECT updated_by_user_id FROM page_translations'));
        $this->adminClient()->get("/admin/pages/{$this->lastPage()}/history?locale=en")->assertOk()->assertSee('Someone no longer here');
    }

    /** The newest page (ids are not reused on every database, even after a rollback). */
    private function lastPage(): int
    {
        return (int) $this->scalar('SELECT MAX(id) FROM pages');
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function fields(array $overrides = []): array
    {
        return [
            'slug' => 'page', 'title' => 'A page', 'message' => 'Some text.', 'audience' => 'everyone', 'placement' => 'footer',
            'display_order' => '0', 'locale' => 'en', ...$overrides,
        ];
    }
}
