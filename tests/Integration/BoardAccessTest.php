<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Settings\Settings;
use Inferno\User\SystemGroup;

/**
 * Closed and private boards: content is locked away, but signing in and
 * recovering an account must keep working, or administrators lock
 * themselves out.
 */
final class BoardAccessTest extends ForumTestCase
{
    public function testAdministratorsCanSignInWhileTheBoardIsClosed(): void
    {
        $this->closeBoard();

        $this->client->get('/')->assertStatus(503);
        $this->client->get('/login')->assertOk();
        $this->client->login('Admin', self::ADMIN_PASSWORD)->assertRedirect('/');
        $this->client->get('/')->assertOk();
    }

    public function testMembersCanSignInButNotBrowseWhileTheBoardIsClosed(): void
    {
        $this->createMember('Mira', 'Member-password-1');
        $this->closeBoard();

        $this->client->login('Mira', 'Member-password-1')->assertRedirect('/');
        $this->client->get('/')->assertStatus(503);
        $this->client->get('/threads/1')->assertStatus(503);
    }

    public function testAccountRecoveryWorksWhileTheBoardIsClosed(): void
    {
        $this->createMember('Mira', 'Member-password-1');
        $this->closeBoard();

        $this->client->get('/password/forgot')->assertOk();
        $this->client->post('/password/forgot', ['email' => 'mira@example.test'])->assertRedirect();
        self::assertCount(1, $this->mail->messages);
    }

    public function testGuestsCanSignInToAPrivateBoard(): void
    {
        $this->app()->container->get(PermissionService::class)->saveEntries(SystemGroup::Guest->value, 0, []);
        $this->app()->container->get(PermissionService::class)->rebuildAll();

        $this->client->get('/forums/5')->assertRedirect('/login');
        $this->client->get('/login')->assertOk();
        $this->client->login('Admin', self::ADMIN_PASSWORD)->assertRedirect('/forums/5');
        $this->client->follow($this->client->get('/forums/5'))->assertOk()->assertSee('General Discussion');
    }

    public function testPagesForEveryoneAndTheContactFormStayOpenOnAPrivateOrClosedBoard(): void
    {
        $pages = $this->app()->container->get(\Inferno\Page\PageService::class);
        $pages->save(null, 'legal-notice', \Inferno\Page\PageAudience::Everyone, \Inferno\Page\PagePlacement::Footer, 0, true, 'en', 'Legal notice', 'Operated by Jane Doe.', 1);
        $pages->save(null, 'members-faq', \Inferno\Page\PageAudience::Members, \Inferno\Page\PagePlacement::Footer, 0, true, 'en', 'Members FAQ', 'For members.', 1);
        $this->app()->container->get(PermissionService::class)->saveEntries(SystemGroup::Guest->value, 0, []);
        $this->app()->container->get(PermissionService::class)->rebuildAll();

        // A legal notice must be reachable, whoever may read the board.
        $this->client->get('/pages/legal-notice')->assertOk()->assertSee('Operated by Jane Doe.');
        $this->client->get('/pages/members-faq')->assertRedirect('/login');
        // So must a way to reach the team.
        $this->client->get('/contact')->assertOk();
        $this->closeBoard();
        $this->newClient()->get('/pages/legal-notice')->assertOk()->assertSee('Operated by Jane Doe.');
    }

    public function testMembersWhoMayNotViewTheBoardCanStillTakeTheirDataAndLeave(): void
    {
        $mira = $this->memberClient('Mira');
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(SystemGroup::Guest->value, 0, []);
        $permissions->saveEntries(SystemGroup::Registered->value, 0, []);
        $permissions->rebuildAll();

        $mira->get('/')->assertStatus(403)
            ->assertSee('Your account may not view this board. You can still download your data or delete your account.')
            ->assertSee('href="/account/privacy">')
            ->assertSee('Your data and account')
            ->assertDontSee('Back to the forums');
        $mira->get('/account')->assertStatus(403);
        $mira->get('/account/security')->assertStatus(403);

        // The privacy page opens, without links to the pages that stay closed.
        $mira->get('/account/privacy')->assertOk()
            ->assertSee('action="/account/privacy/export"')
            ->assertDontSee('href="/account/security"')
            ->assertDontSee('href="/alerts"');
        $export = $mira->post('/account/privacy/export', ['export_password' => 'Member-pass-4-x'])->assertOk();
        self::assertSame('application/zip', $export->header('Content-Type'));
        $mira->post('/account/privacy/delete', ['delete_password' => 'Member-pass-4-x', 'understood' => '1'])
            ->assertRedirect('/account/privacy');
        $mira->post('/account/privacy/cancel')->assertRedirect('/account/privacy');

        // Guests still sign in first.
        $this->client->get('/account/privacy')->assertRedirect('/login');
    }

    public function testAForumWhoseThreadsAreHiddenSaysSo(): void
    {
        $this->startThread($this->adminClient(), 'Plans for the team');
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(SystemGroup::Guest->value, self::GENERAL, ['forum.view_threads' => PermissionValue::Deny]);
        $permissions->saveEntries(SystemGroup::Registered->value, self::GENERAL, ['forum.view_threads' => PermissionValue::Deny]);

        // The forum stays listed and opens, without its threads and with a reason.
        $this->client->get('/forums/' . self::GENERAL . '/general-discussion')->assertOk()
            ->assertSee('General Discussion')
            ->assertSee('Guests do not see the threads of this forum.')
            ->assertSee('href="/login?return=%2Fforums%2F' . self::GENERAL . '%2Fgeneral-discussion"')
            ->assertDontSee('Plans for the team');
        $this->memberClient('Mira')->get('/forums/' . self::GENERAL . '/general-discussion')->assertOk()
            ->assertSee('Your account may not read the threads of this forum.')
            ->assertDontSee('Plans for the team');
        $this->adminClient()->get('/forums/' . self::GENERAL . '/general-discussion')->assertOk()
            ->assertSee('Plans for the team')
            ->assertDontSee('data-threads-hidden');
    }

    private function closeBoard(): void
    {
        $this->app()->container->get(Settings::class)->save(['board_closed' => true]);
    }
}
