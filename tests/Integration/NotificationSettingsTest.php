<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Notification\DigestService;
use Inferno\Notification\EmailUnsubscribe;
use Time\Duration;

/**
 * Alert preferences, e-mail frequency, summaries and unsubscribing.
 */
final class NotificationSettingsTest extends ForumTestCase
{
    public function testMembersTurnOffAlertTypesButNotWarnings(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $mira->get('/account/preferences')->assertOk()->assertSee('someone reacts to my post')->assertDontSee('value="warning"');
        $mira->post('/account/notifications', ['email_frequency' => 'instant', 'alerts' => ['reply', 'mention', 'quote']])
            ->assertRedirect('/account/preferences#notifications');
        self::assertSame('group_mention,reaction,thread_moved,thread_featured,suggestion_status,approved,solution,forum_thread,tag_thread,trophy,follow,followed_thread,profile_post,expert,group_request,group_invite,invited', $this->scalar("SELECT alerts_off FROM users WHERE username = 'Mira'"));

        $thread = $this->startThread($mira, 'Turned off');
        $jonas->postJson('/posts/' . $this->thread($thread)['first_post_id'] . '/react', ['reaction_id' => 1])->assertOk();
        $this->reply($jonas, $thread, 'Hello @Mira');
        self::assertSame(['mention'], static::$db->column('SELECT alert_type FROM alerts WHERE user_id = ?', [$this->userId('Mira')]));

        // Warnings always arrive.
        $this->adminClient()->post('/mod/warn/' . $this->userId('Mira'), ['reason' => 'Be nice', 'points' => '1', 'days' => '30']);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'warning'"));
    }

    public function testInstantEmailsComeOncePerThreadUntilTheMemberVisits(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $mira->post('/account/notifications', ['email_frequency' => 'instant', 'alerts' => []]); // alerts off, e-mail still on
        $thread = $this->startThread($mira, 'Mail me once');
        static::$db->update('thread_watches', ['notify_email' => true], ['thread_id' => $thread]);

        $this->reply($jonas, $thread, 'First reply');
        $this->reply($jonas, $thread, 'Second reply');
        self::assertCount(1, $this->mailsTo('mira@example.test'), 'No second e-mail before Mira has looked.');
        $message = $this->mail->last();
        self::assertNotNull($message);
        self::assertSame('<http://localhost/email/unsubscribe/' . $this->app()->container->get(EmailUnsubscribe::class)->token($this->userId('Mira')) . '>', $message->headers['List-Unsubscribe'] ?? null);
        self::assertSame('List-Unsubscribe=One-Click', $message->headers['List-Unsubscribe-Post'] ?? null);

        $mira->get("/threads/{$thread}/mail-me-once")->assertOk();
        $this->reply($jonas, $thread, 'Third reply');
        self::assertCount(2, $this->mailsTo('mira@example.test'));
    }

    public function testSummariesReplaceSingleEmails(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $mira->post('/account/notifications', ['email_frequency' => 'daily', 'alerts' => ['reply']]);
        $thread = $this->startThread($mira, 'Summarise me');
        static::$db->update('thread_watches', ['notify_email' => true], ['thread_id' => $thread]);
        $mira->post('/forums/' . self::GENERAL . '/watch', ['notify_on' => 'thread', 'email' => '1']);

        $this->reply($jonas, $thread, 'One');
        $this->reply($jonas, $thread, 'Two');
        $this->startThread($jonas, 'A brand new topic');
        self::assertSame([], $this->mailsTo('mira@example.test'));

        $digests = $this->app()->container->get(DigestService::class);
        self::assertSame(0, $digests->run(), 'Not due before a day has passed.');
        $this->clock->advance(Duration::fromSeconds(86_400));
        self::assertSame(1, $digests->run());
        $this->app()->container->get(\Inferno\Queue\JobRunner::class)->run(10, 5.0);

        $mails = $this->mailsTo('mira@example.test');
        self::assertCount(1, $mails);
        self::assertSame('Your daily summary from Test Board', $mails[0]->subject);
        self::assertStringContainsString('Summarise me', $mails[0]->text);
        self::assertStringContainsString('2 new replies, the latest by Jonas', $mails[0]->text);
        self::assertStringContainsString('A brand new topic', $mails[0]->text);
        self::assertArrayHasKey('List-Unsubscribe', $mails[0]->headers);

        // Nothing new the next day: no e-mail.
        $this->clock->advance(Duration::fromSeconds(86_400));
        self::assertSame(1, $digests->run());
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM jobs'));
    }

    public function testSummariesCoverWhatOneFollowsAndLeaveIgnoredMembersOut(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $troll = $this->memberClient('Troll');
        $lea = $this->memberClient('Lea');
        $mira->post('/account/notifications', ['email_frequency' => 'daily', 'alerts' => ['reply']]);
        $mira->post('/members/' . $this->userId('Lea') . '/follow', ['follow' => '1'])->assertRedirect();
        $mira->post('/members/' . $this->userId('Troll') . '/ignore', ['ignore' => '1'])->assertRedirect();
        $watched = $this->startThread($mira, 'A watched thread');
        $quiet = $this->startThread($mira, 'Only the troll answers');
        static::$db->update('thread_watches', ['notify_email' => true], ['user_id' => $this->userId('Mira')]);
        $mira->post('/forums/' . self::GENERAL . '/watch', ['notify_on' => 'thread', 'email' => '1'])->assertRedirect();

        // Two replies count: neither the one she has read, nor the ignored member's, though it is the latest.
        $this->reply($jonas, $watched, 'Zero');
        $mira->follow($mira->get("/threads/{$watched}"))->assertOk();
        $this->pass();
        $this->reply($jonas, $watched, 'One');
        $this->reply($jonas, $watched, 'Two');
        $this->reply($troll, $watched, 'Three');
        $this->reply($troll, $quiet, 'Nobody will read this');
        $this->startThread($troll, 'Bait of the day');
        // By a member she follows, and with a tag she follows, both in a forum she does not watch.
        $this->startThread($lea, 'News from Lea', 'Hello', self::QUESTIONS);
        $jonas->post('/forums/' . self::QUESTIONS . '/post-thread', ['title' => 'About kettles', 'message' => 'Which one?', 'tags' => 'kettles'])->assertRedirect('/threads/');
        $mira->post('/tags/' . $this->scalar("SELECT id FROM tags WHERE name = 'kettles'") . '/follow', ['follow' => '1'])->assertRedirect();
        $this->pass();
        $this->startThread($jonas, 'Not for her', 'Nothing she follows', self::QUESTIONS);

        $this->clock->advance(Duration::fromSeconds(86_400));
        self::assertSame(1, $this->app()->container->get(DigestService::class)->run());
        $this->app()->container->get(\Inferno\Queue\JobRunner::class)->run(10, 5.0);
        $mails = $this->mailsTo('mira@example.test');
        self::assertCount(1, $mails);
        $text = $mails[0]->text;
        self::assertStringContainsString('2 new replies, the latest by Jonas', $text);
        self::assertSame(1, substr_count($text, 'News from Lea'));
        self::assertSame(1, substr_count($text, 'About kettles'));
        foreach (['Only the troll answers', 'Bait of the day', 'Troll', 'Not for her'] as $unwanted) {
            self::assertStringNotContainsString($unwanted, $text);
        }
    }

    public function testEmailsQuoteHowAMessageBegins(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $mira->post('/account/notifications', ['email_frequency' => 'instant', 'alerts' => ['reply']]);
        $mira->post('/forums/' . self::GENERAL . '/watch', ['notify_on' => 'thread', 'email' => '1'])->assertRedirect();
        $this->startThread($jonas, 'Tea & biscuits', "[quote=Mira]\nNever mind\n[/quote]\nWhich **tea** goes with <ginger> biscuits?\n\n[spoiler]\nEarl Grey\n[/spoiler]");
        $mail = $this->mailsTo('mira@example.test')[0];
        self::assertStringContainsString('Which tea goes with &lt;ginger&gt; biscuits?', $mail->html);
        self::assertStringContainsString('Which tea goes with <ginger> biscuits?', $mail->text);
        self::assertStringNotContainsString('Never mind', $mail->text);
        self::assertStringNotContainsString('Earl Grey', $mail->text);

        $this->app()->container->get(\Inferno\Settings\Settings::class)->save(['mail_excerpts' => false]);
        $mira->follow($mira->get('/forums/' . self::GENERAL))->assertOk(); // one e-mail until she has been back
        $this->startThread($jonas, 'Private matters', 'This stays on the board');
        $mails = $this->mailsTo('mira@example.test');
        self::assertCount(2, $mails);
        self::assertStringNotContainsString('This stays on the board', $mails[1]->text . $mails[1]->html);
    }

    public function testAnUnconfirmedAddressGetsNoNotificationEmails(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $mira->post('/account/notifications', ['email_frequency' => 'instant', 'alerts' => ['reply']]);
        $thread = $this->startThread($mira, 'Mail the right address');
        static::$db->update('thread_watches', ['notify_email' => true], ['thread_id' => $thread]);
        // A changed address waiting for its confirmation link.
        static::$db->update('users', ['email' => 'mira@new.example', 'email_verified_at' => 0], ['id' => $this->userId('Mira')]);

        $this->reply($jonas, $thread, 'While unconfirmed');
        self::assertSame([], $this->mailsTo('mira@new.example'));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'reply'"), 'The alert still arrives.');

        $mira->post('/account/notifications', ['email_frequency' => 'daily', 'alerts' => ['reply']]);
        $this->clock->advance(Duration::fromSeconds(86_400));
        $digests = $this->app()->container->get(DigestService::class);
        self::assertSame(0, $digests->run(), 'No summary for an unconfirmed address.');

        // Confirmed: the next reply is e-mailed, as nothing was sent while it waited.
        static::$db->update('users', ['email_verified_at' => $this->clock->timestamp(), 'email_frequency' => 'instant'], ['id' => $this->userId('Mira')]);
        $jonas = $this->newClient(); // a day later, the earlier session has ended
        $jonas->login('Jonas', 'Member-pass-5-x')->assertRedirect('/');
        $this->reply($jonas, $thread, 'After confirming');
        self::assertCount(1, $this->mailsTo('mira@new.example'));
    }

    public function testOneClickUnsubscribeWorksWithoutSigningIn(): void
    {
        $this->memberClient('Mira');
        $token = $this->app()->container->get(EmailUnsubscribe::class)->token($this->userId('Mira'));

        $this->newClient()->get("/email/unsubscribe/{$token}")->assertOk()->assertSee('Stop all notification e-mails for Mira?');
        $this->newClient()->get('/email/unsubscribe/' . $this->userId('Mira') . '-0123456789abcdef0123456789abcdef')->assertStatus(404);

        // What a mail program sends (RFC 8058): no session, no CSRF token.
        $this->newClient()->post("/email/unsubscribe/{$token}", ['List-Unsubscribe' => 'One-Click'], [], [], false)->assertOk();
        self::assertSame('never', $this->scalar("SELECT email_frequency FROM users WHERE username = 'Mira'"));
    }

    /**
     * @return list<\Inferno\Mail\Message>
     */
    private function mailsTo(string $address): array
    {
        return array_values(array_filter($this->mail->messages, static fn (\Inferno\Mail\Message $m): bool => $m->to === $address));
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }
}
