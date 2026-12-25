<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Settings\Settings;
use Inferno\User\SystemGroup;
use Time\Duration;

/**
 * Closing the board for maintenance from its own Admin CP page: a message,
 * an expected end that visitors and search engines are told, the team
 * still at work, and every change in the admin log.
 */
final class MaintenanceModeTest extends ForumTestCase
{
    public function testAnAdministratorClosesTheBoardWithAMessageAndAnExpectedEnd(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/maintenance')->assertOk()->assertSee('The board is open.')->assertSee('Not known');

        $admin->post('/admin/maintenance', ['closed' => '1', 'message' => 'Moving to a new server.', 'duration' => '60'])->assertRedirect('/admin/maintenance');
        $admin->get('/admin/maintenance')->assertOk()->assertSee('The board is closed.')->assertSee('Expected back:');
        self::assertTrue($this->app()->container->get(Settings::class)->bool(\Inferno\Settings\Setting::BoardClosed));
        self::assertSame($this->clock->timestamp() + 3600, (int) $this->scalar("SELECT value FROM options WHERE name = 'board_reopens_at'"));

        $guest = $this->newClient()->get('/')->assertStatus(503);
        $guest->assertSee('We’ll be back soon')->assertSee('Moving to a new server.')->assertSee('Expected back:')->assertSee('In about an hour')->assertSee('Team sign-in');
        self::assertSame('3600', $guest->header('retry-after'));
        self::assertStringContainsString('noindex', $guest->body());

        $entry = $this->row("SELECT * FROM admin_log WHERE action = 'maintenance_on'") ?? [];
        $changes = json_decode((string) $entry['changes'], true);
        self::assertSame(['closed', 'message', 'reopens_at'], array_column($changes, 'field'));
        self::assertSame([false, true], [$changes[0]['from'], $changes[0]['to']]);
        self::assertSame('Moving to a new server.', $changes[1]['to']);
        self::assertSame(gmdate('Y-m-d H:i', $this->clock->timestamp() + 3600) . ' UTC', $changes[2]['to']);
    }

    public function testTheExpectedEndIsOnlyShownWhileItLiesAhead(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/maintenance', ['closed' => '1', 'message' => '', 'duration' => '15'])->assertRedirect();
        $this->newClient()->get('/')->assertStatus(503)->assertSee('We are performing maintenance and will be back shortly.')->assertSee('In 15 minutes');

        $this->clock->advance(Duration::fromMinutes(20));
        $page = $this->newClient()->get('/')->assertStatus(503)->assertDontSee('Expected back:');
        // Search engines are told to come back in ten minutes rather than at a time already past.
        self::assertSame('600', $page->header('retry-after'));
        $admin->get('/admin/maintenance')->assertRedirect('/confirm?return=%2Fadmin%2Fmaintenance');
        $this->confirmAgain($admin);
        $admin->get('/admin/maintenance')->assertOk()->assertSee('The expected end has passed:');

        // Keeping the closed state but saying nothing about the end.
        $admin->post('/admin/maintenance', ['closed' => '1', 'message' => 'Still busy.', 'duration' => 'none'])->assertRedirect();
        $this->newClient()->get('/')->assertStatus(503)->assertSee('Still busy.')->assertDontSee('Expected back:');
        self::assertSame(0, (int) $this->scalar("SELECT value FROM options WHERE name = 'board_reopens_at'"));
        self::assertSame('maintenance_update', $this->scalar('SELECT action FROM admin_log ORDER BY id DESC LIMIT 1'));
    }

    public function testModeratorsKeepWorkingAndMembersWaitWhileTheBoardIsClosed(): void
    {
        $this->createMember('Mira', 'Member-password-1');
        $this->createMember('Moritz', 'Member-password-1', SystemGroup::Moderator->value);
        $this->adminClient()->post('/admin/maintenance', ['closed' => '1', 'message' => 'Back after lunch.', 'duration' => '60'])->assertRedirect();

        $moderator = $this->newClient();
        $moderator->login('Moritz', 'Member-password-1')->assertRedirect('/');
        $moderator->get('/')->assertOk()->assertSee('The board is closed: only the team can use it.');
        $moderator->follow($moderator->get('/forums/5'))->assertOk()->assertSee('General Discussion');

        $member = $this->newClient();
        $member->login('Mira', 'Member-password-1')->assertRedirect('/');
        $member->get('/forums/5')->assertStatus(503)->assertSee('Back after lunch.')->assertSee('You are signed in as Mira.')->assertDontSee('Team sign-in');

        // Groups can be given the same right in the permissions.
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(SystemGroup::Registered->value, 0, [...$permissions->entries(SystemGroup::Registered->value), 'general.use_closed_board' => PermissionValue::Allow]);
        $permissions->rebuildAll();
        $member->follow($member->get('/forums/5'))->assertOk();
    }

    public function testRegistrationWaitsButSigningInAndRecoveryStayOpen(): void
    {
        $this->adminClient()->post('/admin/maintenance', ['closed' => '1', 'message' => '', 'duration' => 'none'])->assertRedirect();
        $guest = $this->newClient();
        $guest->get('/register')->assertStatus(503);
        $guest->get('/login')->assertOk();
        $guest->get('/password/forgot')->assertOk();
    }

    public function testApiClientsAreToldWhenToComeBack(): void
    {
        $this->adminClient()->post('/admin/maintenance', ['closed' => '1', 'message' => 'Upgrading the database.', 'duration' => '120'])->assertRedirect();
        $response = $this->newClient()->get('/', ['Accept' => 'application/json'])->assertStatus(503);
        $json = $response->json();
        self::assertSame('Upgrading the database.', $json['error']);
        self::assertSame(gmdate(DATE_ATOM, $this->clock->timestamp() + 7200), $json['reopens_at']);
        self::assertSame('7200', $response->header('retry-after'));
    }

    public function testTheAdministratorPreviewsThePageAndReopensTheBoard(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/maintenance', ['closed' => '1', 'message' => 'Short break.', 'duration' => '30'])->assertRedirect();
        $admin->get('/admin/maintenance/preview')->assertOk()->assertSee('Preview: this is what visitors see while the board is closed.')->assertSee('Short break.')->assertSee('Team sign-in');
        $admin->get('/')->assertOk()->assertSee('Maintenance settings');

        $admin->post('/admin/maintenance', ['message' => 'Short break.', 'duration' => 'keep'])->assertRedirect();
        $this->newClient()->get('/')->assertOk();
        $entry = $this->row("SELECT * FROM admin_log WHERE action = 'maintenance_off'") ?? [];
        // Reopening also forgets the expected end.
        self::assertSame([
            ['field' => 'closed', 'from' => true, 'to' => false],
            ['field' => 'reopens_at', 'from' => gmdate('Y-m-d H:i', $this->clock->timestamp() + 1800) . ' UTC', 'to' => null],
        ], json_decode((string) $entry['changes'], true));
        // Saving without a change records nothing.
        $admin->post('/admin/maintenance', ['message' => 'Short break.', 'duration' => 'keep'])->assertRedirect();
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM admin_log WHERE action LIKE 'maintenance%'"));
    }

    public function testTheMessageHasALimitAndOnlySettingsAdministratorsChangeIt(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/maintenance', ['closed' => '1', 'message' => str_repeat('x', 1001), 'duration' => 'none'])->assertRedirect('/admin/maintenance');
        $admin->get('/admin/maintenance')->assertSee('The message can have at most 1,000 characters.');
        self::assertFalse($this->app()->container->get(Settings::class)->bool(\Inferno\Settings\Setting::BoardClosed));

        $this->createMember('Mira', 'Member-password-1', SystemGroup::Moderator->value);
        $moderator = $this->newClient();
        $moderator->login('Mira', 'Member-password-1');
        $moderator->get('/admin/maintenance')->assertStatus(403);
        $moderator->post('/admin/maintenance', ['closed' => '1'])->assertStatus(403);
        // The setting no longer appears among the general settings.
        $admin->get('/admin/settings')->assertOk()->assertDontSee('name="board_closed"');
    }
}
