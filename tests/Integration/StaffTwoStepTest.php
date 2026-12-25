<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Auth\TwoFactorService;
use Inferno\Console\ConsoleApplication;
use Inferno\Console\Output;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;

/**
 * A board can require two-step verification for staff: a moderator or
 * administrator without it keeps their membership, but their staff rights
 * wait until they set it up.
 */
final class StaffTwoStepTest extends ForumTestCase
{
    public function testStaffRightsWaitUntilTwoStepIsSetUp(): void
    {
        $moderator = $this->staffClient('Mod Mira');
        $moderator->get('/mod')->assertOk();

        $this->requireTwoStep();
        $moderator->get('/mod')->assertStatus(403)->assertSee('Set up two-step verification');
        $moderator->get('/')->assertOk()->assertSee('data-staff-rights-waiting');
        // Using the board as a member goes on.
        $moderator->get('/forums/5')->assertStatus(301);

        $this->enableTwoStep('Mod Mira');
        $moderator->get('/mod')->assertOk();
        $moderator->get('/')->assertDontSee('data-staff-rights-waiting');
    }

    public function testMembersWithoutStaffRightsAreNotAffected(): void
    {
        $this->requireTwoStep();
        $member = $this->memberClient('Plain Pat');
        $member->get('/')->assertOk()->assertDontSee('data-staff-rights-waiting');
    }

    public function testAdministratorsProtectTheirOwnAccountBeforeRequiringIt(): void
    {
        $this->staffClient('Mod Mira');
        $moderator = (int) $this->scalar("SELECT id FROM users WHERE username = 'Mod Mira'");
        $admin = $this->adminClient();
        // Before anything is required: who would be affected, the administrator included.
        $admin->get('/admin')->assertOk()->assertSee('2 staff accounts have no two-step verification')->assertSee('>Admin</a>, <a href="/admin/members/' . $moderator . '">Mod Mira</a>');

        $refused = $admin->post('/admin/settings', ['board_title' => 'Test Board', 'staff_two_step' => '1'], ['Referer' => 'http://localhost/admin/settings']);
        $admin->follow($refused)->assertOk()->assertSee('Set up two-step verification for your own account first');
        self::assertFalse($this->settings()->bool(Setting::StaffTwoStep));

        $this->enableTwoStep('Admin');
        $admin->post('/admin/settings', ['board_title' => 'Test Board', 'staff_two_step' => '1'])->assertRedirect('/admin/settings');
        self::assertTrue($this->settings()->bool(Setting::StaffTwoStep));
        // The administrator keeps their rights; the moderator's wait.
        $admin->get('/admin')->assertOk()->assertSee('The staff rights of 1 account wait for two-step verification')->assertSee('Mod Mira');
    }

    public function testRequiredTwoStepStaysOn(): void
    {
        $moderator = $this->staffClient('Mod Mira');
        $codes = $this->enableTwoStep('Mod Mira');
        $this->requireTwoStep();

        $moderator->get('/account/two-factor')->assertOk()->assertSee('it stays on while you have moderator or administrator rights')->assertDontSee('value="disable"');
        $moderator->post('/account/two-factor', ['action' => 'disable', 'current_password' => 'Member-password-1', 'code' => $codes[0]])->assertRedirect('/account/two-factor');
        self::assertGreaterThan(0, (int) $this->scalar("SELECT totp_enabled_at FROM users WHERE username = 'Mod Mira'"));

        // Without the requirement it can be turned off as before, with the password and a code.
        $this->settings()->save(['staff_two_step' => false]);
        $moderator->post('/account/two-factor', ['action' => 'disable', 'current_password' => 'Member-password-1'])->assertRedirect('/account/two-factor');
        self::assertGreaterThan(0, (int) $this->scalar("SELECT totp_enabled_at FROM users WHERE username = 'Mod Mira'"), 'Not without a code.');
        $moderator->post('/account/two-factor', ['action' => 'disable', 'current_password' => 'Member-password-1', 'code' => $codes[0]])->assertRedirect('/account/two-factor');
        self::assertSame(0, (int) $this->scalar("SELECT totp_enabled_at FROM users WHERE username = 'Mod Mira'"));
    }

    public function testTheServerCanTurnOffALostSecondStep(): void
    {
        $this->createMember('Mod Mira', 'Member-password-1', SystemGroup::Moderator->value);
        $this->enableTwoStep('Mod Mira');

        [$code, $output] = $this->console(['bin/inferno', 'user:reset-two-step', 'Mod Mira', '--yes']);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Two-step verification is off for Mod Mira', $output);
        self::assertSame(0, (int) $this->scalar("SELECT totp_enabled_at FROM users WHERE username = 'Mod Mira'"));

        [$code, $output] = $this->console(['bin/inferno', 'user:reset-two-step', 'Nobody Here', '--yes']);
        self::assertSame(1, $code);
        self::assertStringContainsString('No member is called', $output);
    }

    private function staffClient(string $name): TestClient
    {
        $this->createMember($name, 'Member-password-1', SystemGroup::Moderator->value);
        $client = $this->newClient();
        $client->login($name, 'Member-password-1')->assertRedirect('/');
        return $client;
    }

    private function requireTwoStep(): void
    {
        $this->settings()->save(['staff_two_step' => true]);
    }

    /** Stands in for setting it up with an authenticator app, which AuthenticationTest covers. */
    /**
     * @return list<string> the member's recovery codes
     */
    private function enableTwoStep(string $name): array
    {
        static::$db->execute('UPDATE users SET totp_secret = ?, totp_enabled_at = ? WHERE username = ?', ['set-up', $this->clock->timestamp(), $name]);
        return $this->app()->container->get(TwoFactorService::class)->regenerateRecoveryCodes((int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]));
    }

    private function settings(): Settings
    {
        return $this->app()->container->get(Settings::class);
    }

    /**
     * @param list<string> $argv
     * @return array{0: int, 1: string}
     */
    private function console(array $argv): array
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $code = new ConsoleApplication($this->app())->run($argv, new Output($stream));
        rewind($stream);
        return [$code, (string) stream_get_contents($stream)];
    }
}
