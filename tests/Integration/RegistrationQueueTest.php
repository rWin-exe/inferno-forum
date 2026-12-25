<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Mail\Message;
use Inferno\Permission\PermissionService;
use Inferno\Queue\JobRunner;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;
use Time\Duration;

final class RegistrationQueueTest extends ForumTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app()->container->get(Settings::class)->save(['approve_registrations' => true]);
    }

    public function testModeratorsApproveRegistrationsWithTheNoteInView(): void
    {
        $this->apply('Newcomer', 'I run the climbing club in town.');
        $id = $this->userId('Newcomer');
        self::assertSame('moderated', $this->scalar('SELECT state FROM users WHERE id = ?', [$id]));
        self::assertSame('I run the climbing club in town.', $this->scalar('SELECT note FROM registration_requests WHERE user_id = ?', [$id]));

        $this->memberClient('Mira')->get('/mod/registrations')->assertStatus(403);
        $moder = $this->moderator('Moder');
        $moder->get('/mod')->assertOk()->assertSee('Registrations to approve')->assertSee('href="/mod/registrations"');
        // Moderators see the domain of the address, not the address.
        $moder->get('/mod/registrations')->assertOk()
            ->assertSee('Newcomer')->assertSee('I run the climbing club in town.')
            ->assertSee('…@example.test')->assertDontSee('newcomer@example.test');

        $moder->post("/mod/registrations/{$id}/approve")->assertRedirect('/mod/registrations');
        $moder->get('/mod/registrations')->assertSee('Newcomer is now a member.')->assertSee('No registration is waiting.');
        self::assertSame('valid', $this->scalar('SELECT state FROM users WHERE id = ?', [$id]));
        self::assertNull($this->row('SELECT user_id FROM registration_requests WHERE user_id = ?', [$id]));
        self::assertSame('registration_approve', $this->scalar("SELECT action FROM moderation_log WHERE content_type = 'user' AND content_id = ? ORDER BY id DESC", [$id]));
        $mail = $this->lastMailTo('newcomer@example.test');
        self::assertStringEndsWith(': your account is approved', $mail->subject);
        self::assertStringContainsString('has approved your account', $mail->html);

        // The registration no longer waits, so a late second decision changes nothing.
        $moder->post("/mod/registrations/{$id}/reject", ['reason' => 'Too late'])->assertRedirect('/mod/registrations');
        $moder->get('/mod/registrations')->assertSee('This registration no longer waits');
        self::assertSame('valid', $this->scalar('SELECT state FROM users WHERE id = ?', [$id]));
    }

    public function testRejectedRegistrationsAreDeletedAndTheApplicantLearnsWhy(): void
    {
        $this->apply('Climber', '');
        $id = $this->userId('Climber');
        $admin = $this->adminClient();
        // Whoever manages members sees the whole address.
        $admin->get('/mod/registrations')->assertOk()->assertSee('climber@example.test')->assertSee('No note to the team.');

        $admin->post("/mod/registrations/{$id}/reject", ['reason' => 'We only take members of the club.'])->assertRedirect('/mod/registrations');
        $admin->get('/mod/registrations')->assertSee('The registration of Climber was rejected');
        self::assertNull($this->row('SELECT id FROM users WHERE id = ?', [$id]));
        self::assertNull($this->row('SELECT user_id FROM registration_requests WHERE user_id = ?', [$id]));
        $mail = $this->lastMailTo('climber@example.test');
        self::assertStringStartsWith('Your registration on ', $mail->subject);
        self::assertStringContainsString('Reason: We only take members of the club.', $mail->html);
        // The log keeps the decision, but like any deleted account, the applicant leaves no name or reason in it.
        $entry = $this->row("SELECT username, content_title, details FROM moderation_log WHERE action = 'registration_reject'");
        self::assertNotNull($entry);
        self::assertSame('Admin', $entry['username']);
        self::assertNotSame('Climber', $entry['content_title']);
        self::assertNull($entry['details']);

        // The name and the address are free again.
        $this->clock->advance(Duration::fromMinutes(1));
        $this->apply('Climber', 'I am in the club now.');
        self::assertSame('moderated', $this->scalar("SELECT state FROM users WHERE username = 'Climber'"));
    }

    public function testRegistrationsWaitForTheTeamOnlyOnceTheAddressIsConfirmed(): void
    {
        $this->app()->container->get(Settings::class)->save(['email_verification' => true]);
        $client = $this->apply('Zoe', 'Hello team');
        self::assertSame('email_pending', $this->scalar("SELECT state FROM users WHERE username = 'Zoe'"));
        $admin = $this->adminClient();
        $admin->get('/mod/registrations')->assertOk()->assertSee('No registration is waiting.')->assertDontSee('Hello team');

        preg_match('~/account/verify-email/([A-Za-z0-9_-]{43})~', $this->lastMailTo('zoe@example.test')->html, $link);
        $client->get('/account/verify-email/' . $link[1])->assertRedirect('/');
        self::assertSame('moderated', $this->scalar("SELECT state FROM users WHERE username = 'Zoe'"));
        $admin->get('/mod/registrations')->assertSee('Zoe')->assertSee('Hello team');
    }

    public function testApprovalInTheAdminAreaAlsoTellsTheApplicant(): void
    {
        $this->apply('Lena', 'Hi there');
        $id = $this->userId('Lena');
        $this->adminClient()->post("/admin/members/{$id}", [
            'username' => 'Lena',
            'email' => 'lena@example.test',
            'state' => 'valid',
            'primary_group_id' => SystemGroup::Registered->value,
            'secondary_groups' => [],
            'custom_title' => '',
            'password' => '',
        ])->assertRedirect();
        self::assertSame('valid', $this->scalar('SELECT state FROM users WHERE id = ?', [$id]));
        self::assertNull($this->row('SELECT user_id FROM registration_requests WHERE user_id = ?', [$id]));
        self::assertStringEndsWith(': your account is approved', $this->lastMailTo('lena@example.test')->subject);
    }

    public function testTheNoteIsOfferedOnlyWhileRegistrationsNeedApproval(): void
    {
        $client = $this->newClient();
        $client->get('/register')->assertOk()->assertSee('A note to the team')->assertSee('name="note"');
        $page = $client->get('/register');
        $this->clock->advance(Duration::fromSeconds(10));
        $client->post('/register', [...$this->signUp($page, 'Talker'), 'note' => str_repeat('a', 501)], ['Referer' => 'http://localhost/register'])->assertRedirect('/register');
        self::assertNull($this->row("SELECT id FROM users WHERE username = 'Talker'"));

        $this->app()->container->get(Settings::class)->save(['approve_registrations' => false]);
        $this->newClient()->get('/register')->assertOk()->assertDontSee('name="note"');
        $this->apply('Talker', 'Not stored');
        self::assertSame('valid', $this->scalar("SELECT state FROM users WHERE username = 'Talker'"));
        self::assertNull($this->row('SELECT user_id FROM registration_requests'));
    }

    public function testBoardsCanKeepRegistrationsForAdministrators(): void
    {
        $this->apply('Newcomer', '');
        $id = $this->userId('Newcomer');
        static::$db->execute("DELETE FROM permission_entries WHERE permission = 'moderation.approve_registrations' AND group_id = ?", [SystemGroup::Moderator->value]);
        $this->app()->container->get(PermissionService::class)->rebuildAll();

        $moder = $this->moderator('Moder');
        $moder->get('/mod')->assertOk()->assertDontSee('Registrations to approve');
        $moder->get('/mod/registrations')->assertStatus(403);
        $moder->post("/mod/registrations/{$id}/approve")->assertStatus(403);
        self::assertSame('moderated', $this->scalar('SELECT state FROM users WHERE id = ?', [$id]));
    }

    public function testAddressesAndOtherAccountsOnThemNeedTheRightToSeeAddresses(): void
    {
        $this->memberClient('Earlier');
        $this->apply('Newcomer', '');
        $moder = $this->moderator('Moder');
        $earlierId = $this->userId('Earlier');
        foreach (static::$db->column('SELECT DISTINCT user_id FROM login_log') as $userId) {
            static::$db->execute('UPDATE login_log SET ip = ? WHERE user_id = ?', ['198.51.100.' . (int) $userId, (int) $userId]);
        }
        static::$db->execute('UPDATE login_log SET ip = ? WHERE user_id = ?', ['203.0.113.9', $earlierId]);
        static::$db->execute('UPDATE registration_requests SET ip = ?', ['203.0.113.9']);

        $page = $moder->get('/mod/registrations')->assertOk()->assertSee('203.0.113.9')->assertSee('1 other account uses these addresses:');
        $page->assertSee('href="/mod/members/' . $earlierId . '"');
        self::assertSame(1, substr_count($page->body(), 'data-shared-accounts'));

        // Moderators see addresses only where they may see them in every forum.
        static::$db->insert('permission_entries', ['group_id' => SystemGroup::Moderator->value, 'node_id' => self::GENERAL, 'permission' => 'forum_mod.view_ips', 'value' => 3], idColumn: null);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $moder->get('/mod/registrations')->assertOk()->assertSee('Newcomer')->assertDontSee('203.0.113.9')->assertDontSee('data-shared-accounts');
    }

    /** Registers through the form, the way a person does. */
    private function apply(string $name, string $note): TestClient
    {
        $client = $this->newClient();
        $page = $client->get('/register')->assertOk();
        $this->clock->advance(Duration::fromSeconds(10));
        $client->post('/register', [...$this->signUp($page, $name), 'note' => $note], ['Referer' => 'http://localhost/register'])->assertRedirect('/');
        return $client;
    }

    /**
     * @return array<string, string>
     */
    private function signUp(\Inferno\Tests\Support\TestResponse $page, string $name): array
    {
        return [
            ...$this->registrationFields($page),
            'username' => $name,
            'email' => strtolower($name) . '@example.test',
            'password' => 'A-good-passphrase-7',
            'password_confirmation' => 'A-good-passphrase-7',
            'website' => '',
        ];
    }

    private function moderator(string $name): TestClient
    {
        $password = 'Member-pass-' . strlen($name) . '-x';
        $this->createMember($name, $password, SystemGroup::Moderator->value);
        $client = $this->newClient();
        $client->login($name, $password)->assertRedirect('/');
        return $client;
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }

    private function lastMailTo(string $address): Message
    {
        $this->app()->container->get(JobRunner::class)->run(100, 5.0);
        $mails = array_values(array_filter($this->mail->messages, static fn (Message $message): bool => $message->to === $address));
        self::assertNotSame([], $mails, "No e-mail to {$address}.");
        return $mails[count($mails) - 1];
    }
}
