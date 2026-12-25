<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Mail\Message;
use Inferno\Moderation\StaffAlerts;
use Inferno\Permission\PermissionService;
use Inferno\Queue\JobRunner;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;
use Time\Duration;

final class StaffAlertsTest extends ForumTestCase
{
    public function testStaffChooseTheEmailsTheyGetAmongTheWorkTheyMayDo(): void
    {
        $mira = $this->memberClient('Mira');
        $mira->get('/account/preferences')->assertOk()->assertDontSee('Staff e-mails');
        $mira->post('/account/staff-emails', ['staff_emails' => ['report', 'registration']])->assertRedirect('/account/preferences#staff-emails');
        self::assertSame('', $this->scalar("SELECT staff_emails FROM users WHERE username = 'Mira'"));

        $moder = $this->moderator('Moder');
        $moder->get('/account/preferences')->assertOk()->assertSee('value="registration"');
        // On this board, registrations are for administrators.
        static::$db->execute("DELETE FROM permission_entries WHERE permission = 'moderation.approve_registrations' AND group_id = ?", [SystemGroup::Moderator->value]);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $page = $moder->get('/account/preferences')->assertOk()->assertSee('Staff e-mails')->assertSee('value="report"')->assertSee('value="approval"');
        $page->assertDontSee('value="registration"');
        $moder->post('/account/staff-emails', ['staff_emails' => ['report', 'registration', 'nonsense']])->assertRedirect('/account/preferences#staff-emails');
        self::assertSame('report', $this->scalar("SELECT staff_emails FROM users WHERE username = 'Moder'"));
        $moder->get('/account/preferences')->assertSee('value="report" checked');

        $admin = $this->adminClient();
        $admin->get('/account/preferences')->assertSee('value="registration"');
        $admin->post('/account/staff-emails', ['staff_emails' => ['approval', 'registration']])->assertRedirect();
        self::assertSame('approval,registration', $this->scalar('SELECT staff_emails FROM users WHERE id = 1'));
        $admin->post('/account/staff-emails', [])->assertRedirect();
        self::assertSame('', $this->scalar('SELECT staff_emails FROM users WHERE id = 1'));
    }

    public function testTheFirstReportIsMailedAtOnceAndTheNextOnesInASummary(): void
    {
        $moder = $this->moderator('Moder');
        $moder->post('/account/staff-emails', ['staff_emails' => ['report']])->assertRedirect();
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $posts = [];
        foreach (['First thread', 'Second thread', 'Third thread', 'Fourth thread'] as $title) {
            $posts[$title] = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$this->startThread($mira, $title)]);
        }

        $jonas->post("/posts/{$posts['First thread']}/report", ['reason' => 'This looks like spam'])->assertRedirect();
        $mails = $this->mailsTo('moder@example.test');
        self::assertCount(1, $mails);
        self::assertSame('New report: First thread', $mails[0]->subject);
        $report = (int) $this->scalar('SELECT id FROM reports');
        self::assertStringContainsString('Jonas reported “First thread”.', $mails[0]->html);
        self::assertStringContainsString("/mod/reports/{$report}", $mails[0]->html);
        self::assertStringContainsString('/account/preferences#staff-emails', $mails[0]->html);

        // More within the quarter hour are counted, not mailed.
        $this->clock->advance(Duration::fromMinutes(5));
        $jonas->post("/posts/{$posts['Second thread']}/report", ['reason' => 'This looks like spam'])->assertRedirect();
        $jonas->post("/posts/{$posts['Third thread']}/report", ['reason' => 'This looks like spam'])->assertRedirect();
        self::assertCount(1, $this->mailsTo('moder@example.test'));
        $state = $this->row("SELECT * FROM staff_alert_state WHERE kind = 'report'");
        self::assertNotNull($state);
        self::assertSame([2, $this->clock->timestamp()], [(int) $state['pending'], (int) $state['pending_since']]);

        $alerts = $this->app()->container->get(StaffAlerts::class);
        self::assertSame(0, $alerts->sendSummaries(), 'The quarter hour is not over yet.');
        $this->clock->advance(Duration::fromMinutes(11));
        self::assertSame(1, $alerts->sendSummaries());
        $this->runJobs();
        $mails = $this->mailsTo('moder@example.test');
        self::assertCount(2, $mails);
        self::assertSame('2 new reports', $mails[1]->subject);
        self::assertStringContainsString('New reports since', $mails[1]->html);
        self::assertStringContainsString('http://localhost/mod/reports"', $mails[1]->html);
        self::assertSame(0, $alerts->sendSummaries(), 'Each summary goes out once.');

        // Within the next quarter hour the fourth is counted; after it, it comes with the next report.
        $jonas->post("/posts/{$posts['Fourth thread']}/report", ['reason' => 'This looks like spam'])->assertRedirect();
        self::assertCount(2, $this->mailsTo('moder@example.test'));
        $this->clock->advance(Duration::fromMinutes(16));
        $jonas->post("/posts/{$posts['First thread']}/report", ['reason' => 'This is still spam'])->assertRedirect();
        self::assertCount(2, $this->mailsTo('moder@example.test'), 'A second report on the same open report is not new work.');
        $this->memberClient('Jonas2')->post("/posts/{$posts['Fourth thread']}/report", ['reason' => 'Another report of it'])->assertRedirect();
        self::assertCount(2, $this->mailsTo('moder@example.test'));
        $fifth = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$this->startThread($mira, 'Fifth thread')]);
        $jonas->post("/posts/{$fifth}/report", ['reason' => 'This looks like spam'])->assertRedirect();
        $mails = $this->mailsTo('moder@example.test');
        self::assertCount(3, $mails);
        self::assertSame('2 new reports', $mails[2]->subject);
    }

    public function testOnlyThoseWhoMayActWithAConfirmedAddressAreMailed(): void
    {
        $this->moderator('Moder')->post('/account/staff-emails', ['staff_emails' => ['report']])->assertRedirect();
        $unconfirmed = $this->moderator('Unconfirmed');
        $unconfirmed->post('/account/staff-emails', ['staff_emails' => ['report']])->assertRedirect();
        static::$db->update('users', ['email_verified_at' => 0], ['username' => 'Unconfirmed']);
        $reporter = $this->moderator('Reporter');
        $reporter->post('/account/staff-emails', ['staff_emails' => ['report']])->assertRedirect();
        $this->moderator('Quiet');
        $mira = $this->memberClient('Mira');

        // A report from a forum the moderators cannot read goes to those who can.
        static::$db->insert('permission_entries', ['group_id' => SystemGroup::Moderator->value, 'node_id' => 10, 'permission' => 'forum.view', 'value' => 3], idColumn: null);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $hidden = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$this->startThread($mira, 'Feedback thread', node: 10)]);
        $this->memberClient('Jonas')->post("/posts/{$hidden}/report", ['reason' => 'This looks like spam'])->assertRedirect();
        self::assertSame([], $this->mail->messages);
        $this->adminClient()->post('/account/staff-emails', ['staff_emails' => ['report']])->assertRedirect();
        $this->memberClient('Jonas2')->post("/posts/{$hidden}/report", ['reason' => 'This looks like spam'])->assertRedirect();
        self::assertSame([], $this->mail->messages, 'The report was open already.');

        $post = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$this->startThread($mira, 'General thread')]);
        $reporter->post("/posts/{$post}/report", ['reason' => 'This looks like spam'])->assertRedirect();
        self::assertSame(['admin@example.test', 'moder@example.test'], $this->recipients(), 'Not the reporter, the unconfirmed address or who chose nothing.');

        // Who may no longer handle reports gets no summary.
        $this->clock->advance(Duration::fromMinutes(1));
        $other = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$this->startThread($mira, 'Another thread')]);
        $reporter->post("/posts/{$other}/report", ['reason' => 'This looks like spam'])->assertRedirect();
        static::$db->update('users', ['is_banned' => 1], ['username' => 'Moder']);
        $this->clock->advance(Duration::fromMinutes(15));
        self::assertSame(1, $this->app()->container->get(StaffAlerts::class)->sendSummaries());
        $this->runJobs();
        self::assertSame(['admin@example.test', 'moder@example.test', 'admin@example.test'], $this->recipients());
        self::assertSame(0, (int) $this->scalar('SELECT SUM(pending) FROM staff_alert_state'));
    }

    public function testHeldContentAndWaitingRegistrationsReachThoseWhoApproveThem(): void
    {
        $settings = $this->app()->container->get(Settings::class);
        $settings->save(['new_member_moderated_posts' => 3, 'approve_registrations' => true]);
        $admin = $this->adminClient();
        $admin->post('/account/staff-emails', ['staff_emails' => ['approval', 'registration']])->assertRedirect();
        $moder = $this->moderator('Moder');
        $moder->post('/account/staff-emails', ['staff_emails' => ['approval', 'report', 'registration']])->assertRedirect();
        $approves = in_array('approval', $this->app()->container->get(StaffAlerts::class)->choices($this->userId('Moder')), true);

        $this->startThread($this->memberClient('Mira'), 'Held thread');
        self::assertSame('moderated', $this->scalar("SELECT state FROM threads WHERE title = 'Held thread'"));
        $mails = $this->mailsTo('admin@example.test');
        self::assertCount(1, $mails);
        self::assertSame('Waiting for approval: Held thread', $mails[0]->subject);
        self::assertStringContainsString('Mira wrote in “Held thread”. It waits for approval.', $mails[0]->html);
        self::assertStringContainsString('http://localhost/mod/approvals"', $mails[0]->html);
        self::assertCount($approves ? 1 : 0, $this->mailsTo('moder@example.test'));

        $client = $this->newClient();
        $fields = $this->registrationFields($client->get('/register')->assertOk());
        $this->clock->advance(Duration::fromSeconds(10));
        $client->post('/register', [
            ...$fields,
            'username' => 'Newcomer',
            'email' => 'newcomer@example.test',
            'password' => 'A-good-passphrase-7',
            'password_confirmation' => 'A-good-passphrase-7',
            'website' => '',
        ], ['Referer' => 'http://localhost/register'])->assertRedirect('/');
        self::assertSame('moderated', $this->scalar("SELECT state FROM users WHERE username = 'Newcomer'"));
        $mails = $this->mailsTo('admin@example.test');
        self::assertCount(2, $mails);
        self::assertSame('New member waiting for approval: Newcomer', $mails[1]->subject);
        self::assertStringContainsString('http://localhost/mod/registrations"', $mails[1]->html);
        // Moderators approve registrations too, unless the board keeps them for administrators.
        $mails = $this->mailsTo('moder@example.test');
        self::assertCount($approves ? 2 : 1, $mails);
        self::assertSame('New member waiting for approval: Newcomer', end($mails)->subject);
    }

    public function testMailsAreInTheRecipientsLanguage(): void
    {
        $moder = $this->moderator('Moder');
        $moder->post('/account/staff-emails', ['staff_emails' => ['report']])->assertRedirect();
        static::$db->update('users', ['locale' => 'de'], ['username' => 'Moder']);
        $post = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$this->startThread($this->memberClient('Mira'), 'Ein Thema')]);
        $this->memberClient('Jonas')->post("/posts/{$post}/report", ['reason' => 'This looks like spam'])->assertRedirect();
        $mails = $this->mailsTo('moder@example.test');
        self::assertCount(1, $mails);
        self::assertSame('Neue Meldung: Ein Thema', $mails[0]->subject);
        $moder->get('/account/preferences', ['Accept-Language' => 'de'])->assertSee('Team-E-Mails');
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

    private function runJobs(): void
    {
        $this->app()->container->get(JobRunner::class)->run(100, 5.0);
    }

    /**
     * @return list<Message>
     */
    private function mailsTo(string $address): array
    {
        return array_values(array_filter($this->mail->messages, static fn (Message $message): bool => $message->to === $address));
    }

    /**
     * @return list<string>
     */
    private function recipients(): array
    {
        return array_map(static fn (Message $message): string => $message->to, $this->mail->messages);
    }
}
