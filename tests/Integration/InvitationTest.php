<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Alert\AlertType;
use Inferno\Invitation\Invitations;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Privacy\AccountEraser;
use Inferno\Privacy\DataExporter;
use Inferno\Queue\JobRunner;
use Inferno\Settings\Settings;
use Inferno\System\BackgroundTasks;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestResponse;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;
use Time\Duration;
use ZipArchive;

/**
 * Invitations: links that members pass on to a few people, and links of the
 * board for an event or a class; and the boards that let nobody in without
 * one.
 */
final class InvitationTest extends ForumTestCase
{
    public function testWhereABoardSaysSoOnlyTheInvitedJoin(): void
    {
        $this->settings(['registration_mode' => 'invite']);
        $guest = $this->newClient();
        $guest->get('/')->assertOk()->assertDontSee('href="/register');
        $guest->get('/login')->assertSee('New members join by invitation only.')->assertDontSee('href="/register');
        $guest->get('/register')->assertOk()->assertSee('New members join by invitation only.')->assertDontSee('name="username"');
        $guest->post('/register', $this->fields('Stranger'), ['Referer' => 'http://localhost/register'])->assertRedirect('/register');
        self::assertNull($this->row("SELECT id FROM users WHERE username = 'Stranger'"));

        $mira = $this->inviter('Mira');
        $link = $this->invite($mira, ['note' => "Hi Lena,\ncome and join us <3", 'people' => '1', 'days' => '7']);
        $guest->get($link)->assertRedirect('/register');
        $guest->get('/register')->assertOk()
            ->assertSee('Mira invites you')->assertSee('come and join us &lt;3')->assertSee('Mira is told when you join.')
            ->assertSee('name="username"');
        $guest->get('/')->assertSee('href="/register');
        $this->join($guest, 'Lena')->assertRedirect('/');
        $lena = $this->userId('Lena');
        self::assertSame('valid', $this->scalar('SELECT state FROM users WHERE id = ?', [$lena]));
        self::assertSame($this->userId('Mira'), (int) $this->scalar('SELECT inviter_user_id FROM invited_members WHERE user_id = ?', [$lena]));

        // Mira hears of it and sees who came.
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM alerts WHERE user_id = ? AND alert_type = ? AND content_id = ?', [$this->userId('Mira'), AlertType::Invited->value, $lena]));
        $mira->get('/alerts')->assertSee('Lena, whom you invited, is now a member.');
        $mira->get('/account/invitations')->assertOk()->assertSee('Used up')->assertSee('Members you invited')->assertSee('/lena"');

        // The invitation was for one person.
        $late = $this->newClient();
        $late->get($link)->assertRedirect('/register');
        $late->get('/register')->assertSee('This invitation has already been used as often as it could be.')->assertDontSee('name="username"');
        $late->post('/register', $this->fields('Late'), ['Referer' => 'http://localhost/register'])->assertRedirect('/register');
        self::assertNull($this->row("SELECT id FROM users WHERE username = 'Late'"));

        // Closed is closed, for the invited as well.
        $second = $this->invite($mira, ['people' => '1']);
        $this->settings(['registration_mode' => 'closed']);
        $late->get($second)->assertRedirect('/register');
        $late->get('/register')->assertSee('Registration is currently closed.')->assertDontSee('name="username"');
        $late->get('/login')->assertDontSee('href="/register')->assertDontSee('by invitation only');
        $mira->get('/account/invitations')->assertSee('Registration is closed at the moment.')->assertDontSee('name="people"');
    }

    public function testNobodyFindsALinkByTrying(): void
    {
        $link = $this->invite($this->inviter('Mira'));
        $code = substr($link, strlen('/invite/'));
        [$id, $signature] = explode('-', $code, 2);
        $guest = $this->newClient();
        foreach ([
            $id,
            $id . '-' . str_repeat('A', 22),
            $id . '-' . strrev($signature),
            ((int) $id + 1) . '-' . $signature,
            '0' . $code,
            $code . 'x',
            $id . '-' . substr($signature, 0, 21),
        ] as $guess) {
            $guest->get('/invite/' . $guess)->assertStatus(404)->assertSee('This invitation link is not valid.');
        }
        $guest->get('/register')->assertDontSee('data-invitation');

        // Part of what is signed is a secret of each invitation: a new one with an old number has another link.
        static::$db->update('invitations', ['secret' => str_repeat('0', 32)], ['id' => (int) $id]);
        $guest->get($link)->assertStatus(404);
    }

    public function testInvitationsEndAndSaySo(): void
    {
        $this->settings(['registration_mode' => 'invite']);
        $mira = $this->inviter('Mira');
        $id = $this->userId('Mira');
        $expiring = $this->invite($mira, ['days' => '1']);
        $withdrawn = $this->invite($mira, ['days' => '30']);
        $open = $this->invite($mira, ['days' => '30']);

        $mira->post('/account/invitations/' . $this->invitationId($withdrawn) . '/revoke')->assertRedirect('/account/invitations');
        $this->assertLapsed($withdrawn, 'This invitation was withdrawn.');
        $this->clock->advance(Duration::fromHours(25));
        $this->assertLapsed($expiring, 'This invitation has expired.');

        // It speaks for its inviter: with a ban or without the right to invite, it rests.
        $holds = 'This invitation does not work at the moment.';
        static::$db->update('users', ['is_banned' => true], ['id' => $id]);
        $this->assertLapsed($open, $holds);
        static::$db->update('users', ['is_banned' => false], ['id' => $id]);
        $permissions = $this->app()->container->get(PermissionService::class);
        $entries = $permissions->entries(SystemGroup::Registered->value);
        $permissions->saveEntries(SystemGroup::Registered->value, 0, [...$entries, Permission::InvitePeople->value => null]);
        $this->assertLapsed($open, $holds);
        $this->login($mira, 'Mira');
        $mira->get('/account/invitations')->assertOk()->assertSee('Your group may not invite people any more.')->assertSee('On hold')->assertDontSee('name="people"');
        $mira->post('/account/invitations', ['people' => '1', 'days' => '7'])->assertStatus(403);
        $permissions->saveEntries(SystemGroup::Registered->value, 0, $entries);
        $this->newClient()->get($open)->assertRedirect('/register');

        // Where everyone can register, an invitation that ended keeps nobody out.
        $this->settings(['registration_mode' => 'open']);
        $guest = $this->newClient();
        $guest->get($withdrawn)->assertRedirect('/register');
        $guest->get('/register')->assertSee('This invitation was withdrawn.')->assertSee('You can register without one.')->assertSee('name="username"');
        $this->join($guest, 'Lena')->assertRedirect('/');
        self::assertNull($this->row('SELECT user_id FROM invited_members'));
    }

    public function testMembersInviteWithinALimit(): void
    {
        $this->settings(['invitation_limit' => 3]);
        $mira = $this->inviter('Mira');
        $mira->get('/account/invitations')->assertOk()->assertSee('You can invite 3 more people at the moment (3 within 30 days).')->assertSee('max="3"');
        $first = $this->invite($mira, ['people' => '2']);

        $back = ['Referer' => 'http://localhost/account/invitations'];
        $mira->post('/account/invitations', ['people' => '2', 'days' => '7', 'note' => 'kept text'], $back)->assertRedirect('/account/invitations');
        $mira->get('/account/invitations')->assertSee('You can invite one more person at the moment.')->assertSee('kept text');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM invitations'));

        // Someone joins with the first one, which then ends: only the used place still counts.
        $guest = $this->newClient();
        $guest->get($first);
        $this->join($guest, 'Lena')->assertRedirect('/');
        $mira->post('/account/invitations/' . $this->invitationId($first) . '/revoke')->assertRedirect();
        $mira->get('/account/invitations')->assertSee('You can invite 2 more people at the moment');
        $this->invite($mira, ['people' => '2']);
        $mira->get('/account/invitations')->assertSee('Withdraw an open invitation to have its places back')->assertDontSee('name="people"');
        $mira->post('/account/invitations', ['people' => '1', 'days' => '7'], $back)->assertRedirect('/account/invitations');
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM invitations'));

        // A month later nothing counts any more.
        $this->clock->advance(Duration::fromHours(24 * 31));
        $this->login($mira, 'Mira');
        $mira->get('/account/invitations')->assertSee('You can invite 3 more people at the moment');

        // Those who manage members have no limit, and nobody has one at 0.
        $admin = $this->adminClient();
        $admin->get('/account/invitations')->assertOk()->assertSee('All of them use the same link.')->assertSee('max="50"');
        $this->settings(['invitation_limit' => 0]);
        $mira->get('/account/invitations')->assertSee('All of them use the same link.');
    }

    public function testInvitationsBelongToTheirInviter(): void
    {
        $link = $this->invite($this->inviter('Mira'));
        $id = $this->invitationId($link);
        $jonas = $this->memberClient('Jonas');
        $jonas->post("/account/invitations/{$id}/revoke")->assertStatus(404);
        $jonas->get("/account/invitations/{$id}/qr")->assertStatus(404);
        self::assertSame(0, (int) $this->scalar('SELECT revoked_at FROM invitations WHERE id = ?', [$id]));

        // Administrators can withdraw it, but the link stays Mira's to pass on.
        $admin = $this->adminClient();
        $admin->get('/admin/invitations?show=members')->assertOk()->assertSee('Mira')->assertDontSee($link);
        $admin->get("/admin/invitations/{$id}/qr")->assertStatus(404);
        $admin->post("/admin/invitations/{$id}/revoke")->assertRedirect('/admin/invitations?show=members');
        self::assertGreaterThan(0, (int) $this->scalar('SELECT revoked_at FROM invitations WHERE id = ?', [$id]));
        $admin->get('/admin/log')->assertSee('Withdrew invitation')->assertSee('Mira');
        $jonas->get('/admin/invitations')->assertStatus(403);
        $jonas->post('/admin/invitations', ['title' => 'Mine'])->assertStatus(403);

        // By default the right is the team's: other members have neither the page nor its entry in the menu.
        static::$db->execute("DELETE FROM permission_entries WHERE permission = 'general.invite' AND group_id = ?", [SystemGroup::Registered->value]);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $jonas->get('/account')->assertOk()->assertDontSee('/account/invitations');
        $jonas->get('/account/invitations')->assertStatus(403);

        // An open link is for people who are not members yet.
        $response = $jonas->get($link)->assertRedirect('/');
        $jonas->follow($response)->assertSee('you already are one');
    }

    public function testTheSheetShowsTheLinkAsACode(): void
    {
        $mira = $this->inviter('Mira');
        $link = $this->invite($mira, ['note' => 'Scan me']);
        $mira->get('/account/invitations/' . $this->invitationId($link) . '/qr')->assertOk()
            ->assertSee('Join Test Board')->assertSee('<svg')->assertSee('Scan me')->assertSee('http://localhost' . $link);
    }

    public function testLinksOfTheBoardLeadIntoAGroupAndPastTheTeam(): void
    {
        $this->settings(['approve_registrations' => true, 'email_verification' => true]);
        $group = $this->group('Class 7b');
        $admin = $this->adminClient();
        $admin->post('/admin/invitations', [
            'title' => 'School start', 'note' => 'For class 7b', 'days' => '0', 'people' => '0', 'group_id' => (string) $group, 'skips_approval' => '1',
        ])->assertRedirect('/admin/invitations');
        $link = $this->linkOn($admin->get('/admin/invitations')->assertOk()->assertSee('School start')->assertSee('Class 7b')->assertSee('No end date')->assertSee('without approval'));
        self::assertSame('School start', $this->scalar("SELECT target_label FROM admin_log WHERE action = 'invitation_create'"));
        $admin->get('/admin/log')->assertSee('Created invitation link')->assertSee('Class 7b');

        $guest = $this->newClient();
        $guest->get($link)->assertRedirect('/register');
        $guest->get('/register')->assertSee('You are invited to Test Board')->assertSee('For class 7b')
            ->assertSee('You will be in the group Class 7b.')->assertSee('The team does not have to approve your account first.')->assertDontSee('name="note"');
        $this->join($guest, 'Pupil')->assertRedirect('/');
        $id = $this->userId('Pupil');
        self::assertSame('email_pending', $this->scalar('SELECT state FROM users WHERE id = ?', [$id]));
        $admin->get('/admin/invitations')->assertSee('used once')->assertSee('1 account made with it is not active yet');

        $guest->get($this->confirmationLink('pupil@example.test'))->assertRedirect('/');
        self::assertSame('valid', $this->scalar('SELECT state FROM users WHERE id = ?', [$id]));
        self::assertNull($this->row('SELECT user_id FROM registration_requests'));
        self::assertContains($group, $this->app()->container->get(UserRepository::class)->find($id)->groupIds ?? []);
        // The board invited, no member: nobody is alerted.
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM alerts WHERE alert_type = ?', [AlertType::Invited->value]));
        $admin->get('/admin/invitations')->assertSee('Joined:')->assertSee('/pupil"');
        $admin->get('/mod/members/' . $id)->assertOk()->assertSee('came by the link “School start”');

        // Others still wait for the team.
        $other = $this->newClient();
        $this->join($other, 'Walkin')->assertRedirect('/');
        $other->get($this->confirmationLink('walkin@example.test'))->assertRedirect('/');
        self::assertSame('moderated', $this->scalar("SELECT state FROM users WHERE username = 'Walkin'"));
    }

    public function testNoLinkLeadsToStaffRights(): void
    {
        $admin = $this->adminClient();
        $back = ['Referer' => 'http://localhost/admin/invitations'];
        foreach ([SystemGroup::Administrator->value, SystemGroup::Moderator->value, SystemGroup::Registered->value, 999] as $staff) {
            $admin->post('/admin/invitations', ['title' => 'Trick', 'days' => '30', 'group_id' => (string) $staff], $back)->assertRedirect('/admin/invitations');
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM invitations'));

        // A group that was given a staff right after the link was made takes nobody in any more.
        $group = $this->group('Helpers');
        $admin->post('/admin/invitations', ['title' => 'Helpers', 'days' => '30', 'group_id' => (string) $group])->assertRedirect('/admin/invitations');
        $link = $this->linkOn($admin->get('/admin/invitations'));
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries($group, 0, [Permission::ModWarnMembers->value => PermissionValue::Allow]);
        $permissions->rebuildAll();
        $guest = $this->newClient();
        $guest->get($link);
        $guest->get('/register')->assertSee('You are invited to Test Board')->assertDontSee('You will be in the group');
        $this->join($guest, 'Helper')->assertRedirect('/');
        self::assertNotContains($group, $this->app()->container->get(UserRepository::class)->find($this->userId('Helper'))->groupIds ?? []);

        // A deleted group leaves the link working.
        $admin->post("/admin/groups/{$group}/delete")->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT group_id FROM invitations'));
    }

    public function testTheTeamSeesWhoInvitedAnApplicant(): void
    {
        $this->settings(['approve_registrations' => true]);
        $mira = $this->inviter('Mira');
        $guest = $this->newClient();
        $guest->get($this->invite($mira));
        $guest->get('/register')->assertSee('name="note"')->assertDontSee('does not have to approve');
        $this->join($guest, 'Lena')->assertRedirect('/');
        $lena = $this->userId('Lena');
        self::assertSame('moderated', $this->scalar('SELECT state FROM users WHERE id = ?', [$lena]));
        // Not a member yet, so there is nothing to tell the inviter.
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM alerts WHERE user_id = ?', [$this->userId('Mira')]));

        $admin = $this->adminClient();
        $admin->get('/mod/registrations')->assertOk()->assertSee('invited by <a')->assertSee('/mira"');
        $admin->post("/mod/registrations/{$lena}/approve")->assertRedirect();
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM alerts WHERE user_id = ? AND alert_type = ?', [$this->userId('Mira'), AlertType::Invited->value]));
        $admin->get("/mod/members/{$lena}")->assertSee('invited by <a');
        $admin->get('/mod/members/' . $this->userId('Mira'))->assertSee('Members they invited')->assertSee('/mod/members/' . $lena . '"');
    }

    public function testTheLastPlaceIsGivenOnce(): void
    {
        $this->settings(['registration_mode' => 'invite']);
        $link = $this->invite($this->inviter('Mira'));
        $guest = $this->newClient();
        $guest->get($link);
        $page = $guest->get('/register');
        $invitations = $this->app()->container->get(Invitations::class);
        $invitation = $invitations->byCode(substr($link, strlen('/invite/')));
        self::assertNotNull($invitation);
        self::assertTrue($invitations->redeem($invitation, $this->createMember('Quick')));
        self::assertFalse($invitations->redeem($invitation, $this->createMember('Second')), 'only one place');
        self::assertSame(1, (int) $this->scalar('SELECT uses FROM invitations'));

        $this->clock->advance(Duration::fromSeconds(10));
        $guest->post('/register', [...$this->registrationFields($page), ...$this->fields('Slow')], ['Referer' => 'http://localhost/register'])->assertRedirect('/register');
        self::assertNull($this->row("SELECT id FROM users WHERE username = 'Slow'"));
    }

    public function testAPlaceComesBackWhenAnAddressWasNeverConfirmed(): void
    {
        $this->settings(['registration_mode' => 'invite', 'email_verification' => true]);
        $mira = $this->inviter('Mira');
        $link = $this->invite($mira);
        $typo = $this->newClient();
        $typo->get($link);
        $this->join($typo, 'Lena', ['email' => 'lena@exmaple.test'])->assertRedirect('/');
        self::assertSame(1, (int) $this->scalar('SELECT uses FROM invitations'));
        $mira->get('/account/invitations')->assertSee('1 account made with it is not active yet')->assertDontSee('Members you invited');

        $eraser = $this->app()->container->get(AccountEraser::class);
        $eraser->erase($this->user($this->userId('Lena')), true);
        self::assertSame(0, (int) $this->scalar('SELECT uses FROM invitations'));
        self::assertNull($this->row('SELECT user_id FROM invited_members'));

        $again = $this->newClient();
        $again->get($link);
        $this->join($again, 'Lena')->assertRedirect('/');
        $again->get($this->confirmationLink('lena@example.test'))->assertRedirect('/');
        // Someone who was a member used the place, whatever happens to the account later.
        $eraser->erase($this->user($this->userId('Lena')), true);
        self::assertSame(1, (int) $this->scalar('SELECT uses FROM invitations'));
    }

    public function testWhatStaysAndWhatGoesWithTheInvitersAccount(): void
    {
        $mira = $this->inviter('Mira');
        $id = $this->userId('Mira');
        $link = $this->invite($mira, ['note' => 'Private words', 'people' => '2']);
        $guest = $this->newClient();
        $guest->get($link);
        $this->join($guest, 'Lena')->assertRedirect('/');

        $path = $this->app()->container->get(DataExporter::class)->export($this->user($id));
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path));
        self::assertStringContainsString('Private words', (string) $zip->getFromName('invitations.json'));
        self::assertStringNotContainsString(substr($link, strlen('/invite/')), (string) $zip->getFromName('invitations.json'));
        self::assertStringContainsString('Lena', (string) $zip->getFromName('invited_members.json'));
        $zip->close();
        unlink($path);

        $this->app()->container->get(AccountEraser::class)->erase($this->user($id));
        self::assertNull($this->row('SELECT id FROM invitations'));
        self::assertSame(0, (int) $this->scalar('SELECT inviter_user_id FROM invited_members WHERE user_id = ?', [$this->userId('Lena')]));
        $this->newClient()->get($link)->assertStatus(404);
        $this->adminClient()->get('/mod/members/' . $this->userId('Lena'))->assertSee('came by an invitation');
    }

    public function testEndedInvitationsAreForgottenAfterAWhile(): void
    {
        $mira = $this->inviter('Mira');
        $this->invite($mira, ['days' => '1']);
        $this->adminClient()->post('/admin/invitations', ['title' => 'Old party', 'days' => '7'])->assertRedirect();
        $tasks = $this->app()->container->get(BackgroundTasks::class);
        $this->clock->advance(Duration::fromHours(24 * 60));
        $tasks->run('invitations');
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM invitations'));
        $this->clock->advance(Duration::fromHours(24 * 60));
        $tasks->run('invitations');
        self::assertSame(['Old party'], static::$db->column('SELECT title FROM invitations'), 'links of the board stay');
    }

    /** A member of a group that may invite people. */
    private function inviter(string $name): TestClient
    {
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(SystemGroup::Registered->value, 0, [...$permissions->entries(SystemGroup::Registered->value), Permission::InvitePeople->value => PermissionValue::Allow]);
        return $this->memberClient($name);
    }

    /**
     * Makes an invitation through the form.
     *
     * @param array<string, string> $input
     * @return string the link, without the host
     */
    private function invite(TestClient $client, array $input = []): string
    {
        $before = (int) $this->scalar('SELECT COALESCE(MAX(id), 0) FROM invitations');
        $client->post('/account/invitations', ['note' => '', 'people' => '1', 'days' => '14', ...$input])->assertRedirect('/account/invitations#invitation-');
        $id = (int) $this->scalar('SELECT MAX(id) FROM invitations');
        self::assertGreaterThan($before, $id);
        return $this->linkOn($client->get('/account/invitations')->assertOk(), $id);
    }

    private function linkOn(TestResponse $page, ?int $id = null): string
    {
        self::assertSame(1, preg_match('~id="link-' . ($id ?? '\d+') . '">http://localhost(/invite/[A-Za-z0-9_-]+)<~', $page->body(), $match));
        return $match[1];
    }

    private function invitationId(string $link): int
    {
        return (int) substr($link, strlen('/invite/'));
    }

    private function assertLapsed(string $link, string $reason): void
    {
        $guest = $this->newClient();
        $guest->get($link)->assertRedirect('/register');
        $guest->get('/register')->assertOk()->assertSee($reason)->assertSee('Ask whoever sent you the link for a new one.')->assertDontSee('name="username"');
        $guest->get('/')->assertOk();
    }

    /**
     * @param array<string, string> $extra
     */
    private function join(TestClient $client, string $name, array $extra = []): TestResponse
    {
        $page = $client->get('/register');
        $this->clock->advance(Duration::fromSeconds(10));
        return $client->post('/register', [...$this->registrationFields($page), ...$this->fields($name), ...$extra], ['Referer' => 'http://localhost/register']);
    }

    /**
     * @return array<string, string>
     */
    private function fields(string $name): array
    {
        return [
            'username' => $name, 'email' => strtolower($name) . '@example.test',
            'password' => 'A-good-passphrase-7', 'password_confirmation' => 'A-good-passphrase-7', 'website' => '',
        ];
    }

    private function confirmationLink(string $address): string
    {
        $this->app()->container->get(JobRunner::class)->run(100, 5.0);
        foreach (array_reverse($this->mail->messages) as $message) {
            if ($message->to === $address && preg_match('~/account/verify-email/[A-Za-z0-9_-]{43}~', $message->html, $link) === 1) {
                return $link[0];
            }
        }
        self::fail('No confirmation e-mail went to ' . $address);
    }

    private function group(string $title): int
    {
        return static::$db->insert('user_groups', [
            'title' => $title, 'user_title' => '', 'style' => '', 'display_priority' => 0, 'is_system' => false, 'is_staff' => false, 'created_at' => $this->clock->timestamp(),
        ]);
    }

    private function login(TestClient $client, string $name): void
    {
        $client->login($name, 'Member-pass-' . strlen($name) . '-x');
    }

    /**
     * @param array<string, scalar> $values
     */
    private function settings(array $values): void
    {
        $this->app()->container->get(Settings::class)->save($values);
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
