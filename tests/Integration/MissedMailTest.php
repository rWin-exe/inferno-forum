<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Mail\MailLog;
use Inferno\Mail\Message;
use Inferno\Notification\MissedMail;
use Inferno\Permission\PermissionService;
use Inferno\Queue\JobRunner;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;
use Time\Duration;

/** The e-mail about what a member missed while they were away. */
final class MissedMailTest extends ForumTestCase
{
    public function testWritesOnceToThoseWhoAskedForIt(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $mira->get('/account/preferences')->assertOk()->assertSee('E-mail me what I missed')->assertDontSee('name="missed_email" value="1" checked');
        $mira->post('/account/notifications', ['email_frequency' => 'never', 'alerts' => ['mention'], 'missed_email' => '1'])->assertRedirect();
        $mira->get('/account/preferences')->assertSee('name="missed_email" value="1" checked');
        $old = $this->startThread($jonas, 'Before she left');
        $this->reply($jonas, $old, 'And a reply');
        $mira->get("/threads/{$old}");

        $this->clock->advance(Duration::fromSeconds(29 * 86_400));
        $jonas = $this->signedIn('Jonas');
        $kettles = $this->startThread($jonas, 'About kettles', 'What does @Mira think?');
        $this->reply($jonas, $kettles, 'Nobody?');
        $jonas->post('/conversations/add', ['recipients' => 'Mira', 'title' => 'Where are you?', 'message' => 'We miss you.']);
        self::assertSame(0, $this->send(), 'Not away for long enough.');
        $this->clock->advance(Duration::fromSeconds(2 * 86_400));
        self::assertSame(1, $this->send());
        $mails = $this->mailsTo('mira@example.test');
        self::assertCount(1, $mails);
        self::assertSame('What you missed on Test Board', $mails[0]->subject);
        foreach (['31 days ago', '1 alert', '1 conversation with new messages', 'About kettles', '1 reply'] as $expected) {
            self::assertStringContainsString($expected, $mails[0]->text);
        }
        self::assertStringNotContainsString('Before she left', $mails[0]->text, 'Nobody wrote there since.');
        self::assertStringNotContainsString('We miss you', $mails[0]->text, 'What is said in private stays on the board.');
        self::assertSame([], $this->mailsTo('jonas@example.test'), 'Jonas never asked for it.');
        self::assertContains('missed', MailLog::NOTIFICATIONS);

        // Once for each absence.
        $this->clock->advance(Duration::fromSeconds(5 * 86_400));
        self::assertSame(0, $this->send());
        $this->signedIn('Mira')->get('/')->assertOk();
        $this->clock->advance(Duration::fromSeconds(31 * 86_400));
        $this->startThread($this->signedIn('Jonas'), 'Another month');
        self::assertSame(1, $this->send());
    }

    public function testLeavesAloneWhoShouldNotBeWrittenTo(): void
    {
        $jonas = $this->memberClient('Jonas');
        foreach (['Gone', 'Banned', 'Unconfirmed', 'Bounced', 'Away'] as $name) {
            $this->createMember($name);
            static::$db->update('users', ['missed_email' => true, 'email_verified_at' => 1, 'last_activity_at' => $this->clock->timestamp()], ['username' => $name]);
        }
        // Left long before the board was asked to look.
        static::$db->update('users', ['last_activity_at' => $this->clock->timestamp() - 200 * 86_400], ['username' => 'Gone']);
        static::$db->update('users', ['is_banned' => true], ['username' => 'Banned']);
        static::$db->update('users', ['email_verified_at' => 0], ['username' => 'Unconfirmed']);
        static::$db->update('users', ['email_unreachable_at' => 5], ['username' => 'Bounced']);
        $this->clock->advance(Duration::fromSeconds(31 * 86_400));
        $jonas = $this->signedIn('Jonas');
        $this->startThread($jonas, 'News');
        $this->reply($jonas, (int) $this->scalar('SELECT MAX(id) FROM threads'), 'More news');

        $this->app()->container->get(Settings::class)->save(['missed_mail_days' => 0]);
        self::assertSame(0, $this->send(), 'Switched off.');
        $jonas->get('/account/preferences')->assertDontSee('E-mail me what I missed');
        $this->app()->container->get(Settings::class)->save(['missed_mail_days' => 30]);
        self::assertSame(1, $this->send());
        self::assertCount(1, $this->mailsTo('away@example.test'));
    }

    public function testNamesOnlyWhatTheMemberMayAndWantsToRead(): void
    {
        $mira = $this->memberClient('Mira');
        $this->memberClient('Troll');
        $mira->post('/account/notifications', ['email_frequency' => 'instant', 'alerts' => [], 'missed_email' => '1']);
        $mira->post('/members/' . $this->userId('Troll') . '/ignore', ['ignore' => '1'])->assertRedirect();
        $this->clock->advance(Duration::fromSeconds(31 * 86_400));
        $troll = $this->signedIn('Troll');
        $this->reply($troll, $this->startThread($troll, 'Bait of the day'), 'Bump');
        $admin = $this->adminClient();
        $this->reply($admin, $this->startThread($admin, 'Internal matters', 'Hello', self::QUESTIONS), 'Indeed');
        static::$db->upsert('permission_entries', ['group_id' => 2, 'node_id' => self::QUESTIONS, 'permission' => 'forum.view_threads', 'value' => 3], ['group_id', 'node_id', 'permission']);
        $this->app()->container->get(PermissionService::class)->rebuildAll();

        // Nothing is left to tell, so there is no e-mail, now or in an hour.
        self::assertSame(0, $this->send());
        self::assertSame([], $this->mailsTo('mira@example.test'));
        self::assertGreaterThan(0, (int) $this->scalar("SELECT missed_sent_at FROM users WHERE username = 'Mira'"));
    }

    public function testIsStoppedOnItsOwnOrWithAllOthers(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $mira->post('/account/notifications', ['email_frequency' => 'daily', 'alerts' => [], 'missed_email' => '1']);
        $this->clock->advance(Duration::fromSeconds(31 * 86_400));
        $jonas = $this->signedIn('Jonas');
        $this->reply($jonas, $this->startThread($jonas, 'News'), 'More');
        self::assertSame(1, $this->send());
        $header = $this->mailsTo('mira@example.test')[0]->headers['List-Unsubscribe'] ?? '';
        self::assertSame(1, preg_match('~<https?://[^/]+(/email/unsubscribe/\S+\?list=missed)>~', $header, $link));

        $guest = $this->newClient();
        $guest->get($link[1])->assertOk()->assertSee('Stop the e-mails about what Mira missed?');
        self::assertSame(1, (int) $this->scalar("SELECT missed_email FROM users WHERE username = 'Mira'"), 'Opening the link changes nothing.');
        $guest->post($link[1], ['List-Unsubscribe' => 'One-Click'])->assertOk();
        self::assertSame([0, 'daily'], $this->choices());
        $guest->get($link[1])->assertSee('Mira will not receive e-mails about what they missed any more.');

        static::$db->update('users', ['missed_email' => true], ['username' => 'Mira']);
        $all = strtok($link[1], '?');
        $guest->get((string) $all)->assertSee('Stop all notification e-mails for Mira?');
        $guest->post((string) $all)->assertOk();
        self::assertSame([0, 'never'], $this->choices());
    }

    /** @return array{int, string} */
    private function choices(): array
    {
        $row = $this->row("SELECT missed_email, email_frequency FROM users WHERE username = 'Mira'") ?? [];
        return [(int) ($row['missed_email'] ?? -1), (string) ($row['email_frequency'] ?? '')];
    }

    private function send(): int
    {
        // The list of popular threads is kept for a while.
        $this->cache->clear();
        $sent = $this->app()->container->get(MissedMail::class)->run();
        $this->app()->container->get(JobRunner::class)->run(20, 5.0);
        return $sent;
    }

    /** @return list<Message> */
    private function mailsTo(string $address): array
    {
        return array_values(array_filter($this->mail->messages, static fn (Message $mail): bool => $mail->to === $address && !str_starts_with($mail->subject, 'New sign-in')));
    }

    private function signedIn(string $name): TestClient
    {
        $client = $this->newClient();
        $client->get('/login');
        $client->post('/login', ['login' => $name, 'password' => 'Member-pass-' . strlen($name) . '-x'])->assertRedirect();
        return $client;
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
