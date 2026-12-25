<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Mail\Message;
use Time\Duration;

final class ContactFormTest extends ForumTestCase
{
    public function testAGuestWritesAndTheTeamRepliesByEmail(): void
    {
        $guest = $this->newClient();
        $guest->get('/')->assertOk()->assertSee('href="/contact"');
        $form = $guest->get('/contact')->assertOk()->assertSee('name="email"')->assertSee('data-pow=');
        $fields = $this->registrationFields($form);
        $this->clock->advance(Duration::fromSeconds(10));

        // The proof of work is required of guests.
        $guest->post('/contact', ['pow' => ''] + $this->message() + $fields)->assertRedirect('/contact');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM contact_messages'));

        $guest->follow($guest->post('/contact', $this->message() + $fields))->assertOk()->assertSee('Your message has been sent. The team will reply to jo@example.org.');
        $row = $this->row('SELECT * FROM contact_messages');
        self::assertNotNull($row);
        self::assertSame(['Jo Guest', 'jo@example.org', 'Lost my account', 0, 'open'], [$row['name'], $row['email'], $row['subject'], (int) $row['user_id'], $row['state']]);
        self::assertNotSame('', $row['ip']);
        $id = (int) $row['id'];

        $admin = $this->adminClient();
        $admin->get('/mod')->assertOk()->assertSee('1 contact message waits');
        $admin->get('/mod/contact')->assertOk()->assertSee('Lost my account')->assertSee('Jo Guest');
        $page = $admin->get("/mod/contact/{$id}")->assertOk()->assertSee('jo@example.org')->assertSee("I cannot sign in any more.\nCan you help?");
        $page->assertSee('<dt>IP address</dt>');

        $admin->post("/mod/contact/{$id}/reply", ['reply' => "Hello Jo,\nuse the password reset.", 'close' => '1'])->assertRedirect('/mod/contact');
        $mails = $this->mailsTo('jo@example.org');
        self::assertCount(1, $mails);
        self::assertSame('Re: Lost my account', $mails[0]->subject);
        self::assertStringContainsString("Hello Jo,\nuse the password reset.", $mails[0]->html);
        self::assertStringContainsString("I cannot sign in any more.\nCan you help?", $mails[0]->html);
        // The reply does not say who on the team wrote it.
        self::assertStringNotContainsString('Admin', $mails[0]->html);
        self::assertSame('closed', $this->scalar('SELECT state FROM contact_messages WHERE id = ?', [$id]));
        self::assertSame(['reply', 'closed'], array_map(strval(...), static::$db->column('SELECT kind FROM contact_entries WHERE message_id = ? ORDER BY id', [$id])));
        $admin->get('/mod/contact?filter=closed')->assertOk()->assertSee('Lost my account');
    }

    public function testMembersWriteUnderTheirAccountAndGetRepliesInTheirLanguage(): void
    {
        $mira = $this->memberClient('Mira');
        static::$db->execute("UPDATE users SET locale = 'de' WHERE username = 'Mira'");
        $form = $mira->get('/contact')->assertOk()->assertDontSee('name="email"')->assertDontSee('data-pow=')->assertSee('mira@example.test');
        $this->clock->advance(Duration::fromSeconds(10));
        // A member cannot write under another name or address.
        $mira->post('/contact', ['name' => 'Someone', 'email' => 'other@example.org', 'subject' => 'Frage', 'message' => 'Wie geht das?', '_form' => $this->formToken($form)])->assertRedirect('/contact');
        $row = $this->row('SELECT * FROM contact_messages');
        self::assertNotNull($row);
        self::assertSame(['Mira', 'mira@example.test', 'de'], [$row['name'], $row['email'], $row['locale']]);

        $this->adminClient()->post("/mod/contact/{$row['id']}/reply", ['reply' => 'So geht das.'])->assertRedirect("/mod/contact/{$row['id']}");
        $mails = $this->mailsTo('mira@example.test');
        self::assertCount(1, $mails);
        self::assertSame('AW: Frage', $mails[0]->subject);
        self::assertSame('open', $this->scalar('SELECT state FROM contact_messages WHERE id = ?', [(int) $row['id']]));
    }

    public function testOnlyThoseWhoHandleContactMessagesSeeThem(): void
    {
        $id = $this->sendAsMember('Jonas');
        $this->createMember('Moder', 'Member-pass-5-x', group: 4);
        $moder = $this->newClient();
        $moder->login('Moder', 'Member-pass-5-x')->assertRedirect('/');
        // Moderators handle reports, not the board's mail.
        $moder->get('/mod/contact')->assertStatus(403);
        $moder->get("/mod/contact/{$id}")->assertStatus(403);
        $moder->post("/mod/contact/{$id}/reply", ['reply' => 'Hi'])->assertStatus(403);
        $this->memberClient('Mira')->get('/mod/contact')->assertStatus(403);
        $this->newClient()->get('/mod/contact')->assertRedirect('/login');
    }

    public function testTheTeamNotesHandsOnClosesAndDeletes(): void
    {
        $id = $this->sendAsMember('Jonas');
        $admin = $this->adminClient();
        $admin->post("/mod/contact/{$id}/note", ['note' => 'Looks like the same person as last week.'])->assertRedirect("/mod/contact/{$id}");
        $admin->post("/mod/contact/{$id}/assign", ['assignee' => 'me', 'from' => '0'])->assertRedirect("/mod/contact/{$id}");
        self::assertSame(1, (int) $this->scalar('SELECT assigned_user_id FROM contact_messages WHERE id = ?', [$id]));
        // Someone else changed it meanwhile: nothing happens.
        $admin->follow($admin->post("/mod/contact/{$id}/assign", ['assignee' => '0', 'from' => '0']))->assertSee('Someone else');
        self::assertSame(1, (int) $this->scalar('SELECT assigned_user_id FROM contact_messages WHERE id = ?', [$id]));
        $admin->get('/mod/contact?filter=mine')->assertOk()->assertSee('A question');
        $admin->get("/mod/contact/{$id}")->assertOk()->assertSee('Looks like the same person as last week.');
        // Notes stay with the team: none of them is mailed.
        self::assertSame([], $this->mailsTo('jonas@example.test'));

        $admin->post("/mod/contact/{$id}/state", ['state' => 'closed'])->assertRedirect('/mod/contact');
        $admin->post("/mod/contact/{$id}/state", ['state' => 'open'])->assertRedirect("/mod/contact/{$id}");
        self::assertSame(['note', 'assigned', 'closed', 'reopened'], array_map(strval(...), static::$db->column('SELECT kind FROM contact_entries WHERE message_id = ? ORDER BY id', [$id])));

        $admin->post("/mod/contact/{$id}/delete")->assertRedirect('/mod/contact');
        $entry = $this->row("SELECT content_title, details FROM moderation_log WHERE action = 'contact_delete'") ?? [];
        self::assertSame(['', null], [$entry['content_title'], $entry['details']], 'The log says that a message is gone, not whose or what about.');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM contact_messages'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM contact_entries'));
    }

    public function testTheBoardDecidesWhoMayWrite(): void
    {
        $this->settings(['contact_form' => 'members']);
        $this->newClient()->get('/contact')->assertRedirect('/login');
        $this->newClient()->get('/')->assertDontSee('href="/contact"');
        $this->memberClient('Mira')->get('/contact')->assertOk();

        $this->settings(['contact_form' => 'off']);
        $this->memberClient('Jonas')->get('/contact')->assertStatus(404);
        $this->newClient()->get('/')->assertDontSee('href="/contact"');
    }

    public function testBannedMembersCanStillWriteToTheTeam(): void
    {
        $this->createMember('Banned', 'Member-pass-6-x');
        $client = $this->newClient();
        $client->login('Banned', 'Member-pass-6-x')->assertRedirect('/');
        static::$db->execute("UPDATE users SET is_banned = 1 WHERE username = 'Banned'");
        $form = $client->get('/contact')->assertOk();
        $this->clock->advance(Duration::fromSeconds(10));
        $client->post('/contact', ['subject' => 'Why was I banned?', 'message' => 'Please explain.', '_form' => $this->formToken($form)])->assertRedirect('/contact');
        self::assertSame('Why was I banned?', $this->scalar('SELECT subject FROM contact_messages'));
    }

    public function testBotsAndFloodsAreTurnedAway(): void
    {
        $guest = $this->newClient();
        $fields = $this->registrationFields($guest->get('/contact'));
        // Sent the moment the form arrived.
        $guest->post('/contact', $this->message() + $fields)->assertRedirect('/contact');
        $this->clock->advance(Duration::fromSeconds(10));
        // The hidden field filled in.
        $guest->post('/contact', ['website' => 'http://spam.example'] + $this->message() + $fields)->assertRedirect('/contact');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM contact_messages'));

        // Three messages an hour from one address.
        for ($i = 1; $i <= 4; $i++) {
            $client = $this->newClient();
            $more = $this->registrationFields($client->get('/contact'));
            $this->clock->advance(Duration::fromSeconds(10));
            $response = $client->post('/contact', ['subject' => "Message {$i}"] + $this->message() + $more, ['X-Forwarded-For' => "203.0.113.{$i}"]);
            $i <= 3 ? $response->assertRedirect('/contact') : $response->assertStatus(429);
        }
        self::assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM contact_messages'));
    }

    public function testStaffWhoAskForItHearOfNewMessages(): void
    {
        $admin = $this->adminClient();
        $admin->post('/account/staff-emails', ['staff_emails' => ['contact']])->assertRedirect();
        self::assertSame('contact', $this->scalar('SELECT staff_emails FROM users WHERE id = 1'));
        $id = $this->sendAsMember('Jonas');
        $mails = array_values(array_filter($this->mail->messages, static fn (Message $m): bool => str_contains($m->subject, 'contact message')));
        self::assertCount(1, $mails);
        self::assertSame('New contact message: A question', $mails[0]->subject);
        self::assertStringContainsString("/mod/contact/{$id}", $mails[0]->html);
    }

    public function testClosedMessagesAreRemovedAfterTheirTime(): void
    {
        $this->settings(['contact_retention_days' => 30]);
        $old = $this->sendAsMember('Jonas');
        $open = $this->sendAsMember('Mira');
        $admin = $this->adminClient();
        $admin->post("/mod/contact/{$old}/state", ['state' => 'closed']);
        $this->clock->advance(Duration::fromHours(31 * 24));
        $this->runTask('contact_messages');
        self::assertSame([$open], array_map(intval(...), static::$db->column('SELECT id FROM contact_messages')));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM contact_entries WHERE message_id = ?', [$old]));

        // IP addresses go with the others'.
        $this->settings(['ip_retention_days' => 10]);
        $this->runTask('ip_addresses');
        self::assertSame('', $this->scalar('SELECT ip FROM contact_messages WHERE id = ?', [$open]));
    }

    public function testMembersFindTheirMessagesInTheirDataAndTakeThemWhenTheyLeave(): void
    {
        $id = $this->sendAsMember('Jonas');
        $this->adminClient()->post("/mod/contact/{$id}/reply", ['reply' => 'Answered.']);
        $this->adminClient()->post("/mod/contact/{$id}/note", ['note' => 'Internal only.']);
        $user = $this->app()->container->get(\Inferno\User\UserRepository::class)->findByUsername('Jonas');
        self::assertNotNull($user);

        $path = $this->app()->container->get(\Inferno\Privacy\DataExporter::class)->export($user);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $json = (string) $zip->getFromName('contact_messages.json');
        $zip->close();
        unlink($path);
        self::assertStringContainsString('A question', $json);
        self::assertStringContainsString('Answered.', $json);
        self::assertStringNotContainsString('Internal only.', $json);

        $this->app()->container->get(\Inferno\Privacy\AccountEraser::class)->erase($user);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM contact_messages'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM contact_entries'));
    }

    /**
     * @return array<string, string>
     */
    private function message(): array
    {
        return ['name' => 'Jo Guest', 'email' => 'jo@example.org', 'subject' => 'Lost my account', 'message' => "I cannot sign in any more.\nCan you help?"];
    }

    private function sendAsMember(string $name): int
    {
        $client = $this->memberClient($name);
        $form = $client->get('/contact')->assertOk();
        $this->clock->advance(Duration::fromSeconds(10));
        $client->post('/contact', ['subject' => 'A question', 'message' => 'How does this work?', '_form' => $this->formToken($form)])->assertRedirect('/contact');
        return (int) $this->scalar('SELECT MAX(id) FROM contact_messages');
    }

    private function formToken(\Inferno\Tests\Support\TestResponse $page): string
    {
        return $this->registrationFields($page)['_form'];
    }

    /**
     * @return list<Message>
     */
    private function mailsTo(string $address): array
    {
        return array_values(array_filter($this->mail->messages, static fn (Message $m): bool => $m->to === $address));
    }

    private function runTask(string $task): void
    {
        $this->app()->container->get(\Inferno\System\BackgroundTasks::class)->run($task);
    }

    /**
     * @param array<string, scalar> $values
     */
    private function settings(array $values): void
    {
        $this->app()->container->get(\Inferno\Settings\Settings::class)->save($values);
    }
}
