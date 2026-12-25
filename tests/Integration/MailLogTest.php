<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Api\ApiKeys;
use Inferno\Api\ApiScope;
use Inferno\Console\Command;
use Inferno\Console\Commands\MailBounceCommand;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Kernel\Application;
use Inferno\Kernel\Clock;
use Inferno\Mail\ArrayTransport;
use Inferno\Mail\BounceCollector;
use Inferno\Mail\MailException;
use Inferno\Mail\MailLog;
use Inferno\Mail\MailStatus;
use Inferno\Mail\Message;
use Inferno\Mail\RecipientRefused;
use Inferno\Mail\Transport;
use Inferno\Notification\DigestService;
use Inferno\Privacy\AccountEraser;
use Inferno\Privacy\DataExporter;
use Inferno\Queue\JobRunner;
use Inferno\Settings\Settings;
use Inferno\System\BackgroundTasks;
use Inferno\System\SystemState;
use Inferno\Tests\Support\ArrayMailbox;
use Inferno\Tests\Support\Reports;
use Inferno\Tests\Support\TestClient;
use Override;
use Time\Duration;
use ZipArchive;

/**
 * The e-mail log, e-mails that come back, and members whose address does
 * not work.
 */
final class MailLogTest extends ForumTestCase
{
    /** @var array<string, MailException> the mail server's answers to addresses it does not take */
    private array $refused = [];
    private ArrayMailbox $mailbox;

    protected function setUp(): void
    {
        $this->mailbox = new ArrayMailbox();
        parent::setUp();
    }

    #[Override]
    protected function prepare(Application $app): Application
    {
        $app->container->instance(Transport::class, new class ($this->mail, $this->refused) implements Transport {
            /** @param array<string, MailException> $refused */
            public function __construct(private readonly ArrayTransport $mail, private readonly array $refused)
            {
            }

            #[Override]
            public function send(Message $message): void
            {
                if (isset($this->refused[$message->to])) {
                    throw $this->refused[$message->to];
                }
                $this->mail->send($message);
            }
        });
        $app->container->instance(BounceCollector::class, new BounceCollector(
            $this->mailbox,
            $app->container->get(MailLog::class),
            $app->container->get(SystemState::class),
            $app->container->get(Clock::class),
        ));
        return $app;
    }

    public function testKeepsWhatWasSentToWhomButNotWhatItSaid(): void
    {
        $this->createMember('Mira');
        $this->client->get('/password/forgot');
        $this->client->post('/password/forgot', ['email' => 'mira@example.test']);

        $message = $this->mail->last();
        self::assertNotNull($message);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $message->token);
        $row = $this->row('SELECT * FROM mail_log WHERE address = ?', ['mira@example.test']);
        self::assertNotNull($row);
        self::assertSame(
            [$message->token, $this->memberId('Mira'), 'password_reset', 'sent', 1, '', ''],
            [$row['token'], (int) $row['user_id'], $row['template'], $row['status'], (int) $row['attempts'], $row['code'], $row['detail']],
        );
        self::assertStringNotContainsString($message->subject, implode(' ', array_map(strval(...), $row)));
    }

    public function testAnAddressThatDoesNotExistGetsNoMoreNotifications(): void
    {
        [$mira, $jonas, $thread] = $this->watchedThread();
        $this->reply($jonas, $thread, 'First reply');
        $token = $this->mail->last()->token ?? '';
        self::assertTrue($this->collector()->take(Reports::report($token)));

        $row = $this->row('SELECT status, code, detail FROM mail_log WHERE token = ?', [$token]);
        self::assertSame(['status' => 'bounced', 'code' => '5.1.1', 'detail' => '550 5.1.1 <mira@example.test>: Recipient address rejected: User unknown'], $row);
        self::assertSame('unknown', $this->scalar("SELECT email_bounce FROM users WHERE username = 'Mira'"));

        // Neither single e-mails nor summaries nor what was queued before.
        $before = count($this->mail->messages);
        $mira->get("/threads/{$thread}/mail-me")->assertOk()->assertSee('there is no such mailbox')->assertSee('Check your address');
        $this->reply($jonas, $thread, 'Second reply');
        static::$db->update('users', ['email_frequency' => 'daily', 'digest_sent_at' => 1], ['username' => 'Mira']);
        self::assertSame(0, $this->app()->container->get(DigestService::class)->run());
        self::assertCount($before, $this->mail->messages);

        // The member asks for a link, and opening it proves that the address works again.
        $mira->get('/account/security')->assertOk()->assertSee('Not reachable')->assertSee('there is no such mailbox');
        $mira->post('/account/resend-verification')->assertRedirect();
        self::assertCount($before + 1, $this->mail->messages);
        self::assertSame(1, preg_match('~/account/verify-email/[\w-]+~', $this->mail->last()->text ?? '', $link));
        $mira->get($link[0])->assertRedirect();
        self::assertSame(['email_unreachable_at' => 0, 'email_bounce' => ''], $this->state('Mira'));
        $mira->get('/account/security')->assertDontSee('Not reachable');
        static::$db->update('users', ['email_frequency' => 'instant'], ['username' => 'Mira']);
        $mira->get("/threads/{$thread}/mail-me");
        $this->reply($jonas, $thread, 'Third reply');
        self::assertSame('thread_reply', $this->scalar('SELECT template FROM mail_log ORDER BY id DESC LIMIT 1'));
        self::assertCount($before + 2, $this->mail->messages);
    }

    public function testAFullMailboxIsGivenTime(): void
    {
        $this->createMember('Mira');
        foreach ([1, 1, 2, 3] as $i => $day) {
            $this->clock->set(1_800_000_000 + $day * 86_400 + $i);
            $this->entry($token = bin2hex(random_bytes(16)));
            $this->collector()->take(Reports::report($token, '5.2.2', '552 5.2.2 Mailbox full'));
            self::assertSame($day === 3, $this->state('Mira')['email_unreachable_at'] > 0, "On day {$day}");
        }
        self::assertSame('full', $this->state('Mira')['email_bounce']);

        // Long ago does not count.
        MailLog::reachable(static::$db, $this->memberId('Mira'));
        $this->clock->advance(Duration::fromSeconds(40 * 86_400));
        $this->entry($token = bin2hex(random_bytes(16)));
        $this->collector()->take(Reports::report($token, '5.2.2', '552 5.2.2 Mailbox full'));
        self::assertSame(0, $this->state('Mira')['email_unreachable_at']);
    }

    public function testNobodyCanSwitchOffSomebodyElsesAddress(): void
    {
        $this->createMember('Mira');
        $this->entry($token = bin2hex(random_bytes(16)));
        self::assertFalse($this->collector()->take(Reports::report(str_repeat('0', 32))), 'The mark is not one of the board’s.');
        self::assertFalse($this->collector()->take(Reports::outOfOffice($token)));
        self::assertSame(0, $this->state('Mira')['email_unreachable_at']);

        // Nor does an e-mail to the old address say anything about the new one.
        static::$db->update('users', ['email' => 'mira@new.example.test'], ['username' => 'Mira']);
        self::assertTrue($this->collector()->take(Reports::report($token)));
        self::assertSame(0, $this->state('Mira')['email_unreachable_at']);
    }

    public function testChangingTheAddressStartsAfresh(): void
    {
        $mira = $this->memberClient('Mira');
        $this->unreachable('Mira');
        $mira->post('/account/security/email', ['email' => 'mira@new.example.test'])->assertRedirect();
        self::assertSame(['email_unreachable_at' => 0, 'email_bounce' => ''], $this->state('Mira'));

        $this->unreachable('Mira');
        $admin = $this->adminClient();
        $id = $this->memberId('Mira');
        $fields = ['username' => 'Mira', 'state' => 'valid', 'primary_group_id' => '2', 'custom_title' => ''];
        $admin->post("/admin/members/{$id}", [...$fields, 'email' => 'mira@new.example.test'])->assertRedirect();
        self::assertGreaterThan(0, $this->state('Mira')['email_unreachable_at'], 'Saving something else changes nothing.');
        $admin->post("/admin/members/{$id}", [...$fields, 'email' => 'mira@third.example.test'])->assertRedirect();
        self::assertSame(0, $this->state('Mira')['email_unreachable_at']);
    }

    public function testAnAddressRefusedAtOnceIsNotTriedAgain(): void
    {
        [, , $thread] = $this->watchedThread();
        $this->refused['mira@example.test'] = new RecipientRefused('550 5.1.1 User unknown');
        $this->reply($this->login('Jonas'), $thread, 'A reply');
        self::assertSame(['status' => 'bounced', 'code' => '5.1.1', 'attempts' => 1], $this->lastEntry());
        self::assertSame('unknown', $this->state('Mira')['email_bounce']);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM jobs WHERE job_type = 'mail'"));
    }

    public function testAFailureOfTheBoardsOwnMailServerIsTriedAgainAsTheSameEmail(): void
    {
        [, , $thread] = $this->watchedThread();
        $this->refused['mira@example.test'] = new RecipientRefused('554 5.7.1 Relay access denied');
        $this->reply($this->login('Jonas'), $thread, 'A reply');
        self::assertSame(['status' => 'failed', 'code' => '5.7.1', 'attempts' => 1], $this->lastEntry());
        self::assertSame(0, $this->state('Mira')['email_unreachable_at'], 'Not the member’s fault.');

        $this->adminClient()->get('/admin/system')->assertOk()->assertSee('1 failed, ');
        $this->refused = [];
        $this->clock->advance(Duration::fromSeconds(120));
        $this->app()->container->get(JobRunner::class)->run(10, 5.0);
        self::assertSame(['status' => 'sent', 'code' => '', 'attempts' => 2], $this->lastEntry());
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM mail_log WHERE address = 'mira@example.test'"));
    }

    public function testEmptiesItsMailboxOfWhatIsItsOwn(): void
    {
        $this->createMember('Mira');
        $this->entry($token = bin2hex(random_bytes(16)));
        $this->mailbox->messages = ['1' => 'Subject: Private', 'x2' => Reports::report($token), 'x3' => Reports::report(str_repeat('0', 32))];
        self::assertSame(1, $this->collector()->collect());
        self::assertSame(['1', 'x3'], array_map(strval(...), array_keys($this->mailbox->messages)));
        self::assertGreaterThan(0, $this->state('Mira')['email_unreachable_at']);

        // Every ten minutes, and only what is new.
        $this->mailbox->read = [];
        $this->mailbox->messages['x4'] = 'Subject: Another';
        self::assertSame(0, $this->collector()->collect());
        self::assertSame([], $this->mailbox->read);
        $this->clock->advance(Duration::fromSeconds(660));
        $this->collector()->collect();
        self::assertSame(['x4'], $this->mailbox->read);

        $admin = $this->adminClient();
        $admin->get('/admin/system')->assertOk()->assertSee('The mailbox for returned e-mails was last read');
        $this->mailbox->error = 'The mailbox answered PASS with: -ERR';
        $this->clock->advance(Duration::fromSeconds(660));
        $results = $this->app()->container->get(BackgroundTasks::class)->run('returned_mail');
        self::assertTrue($results['returned_mail']['failed'] ?? false);
        $admin->get('/admin/system')->assertOk()->assertSee('The mailbox answered PASS with: -ERR');
        $admin->get('/admin/mail')->assertOk()->assertSee('The mailbox answered PASS with: -ERR');
        $this->mailbox->error = null;
        $this->mailbox->read = [];
        $this->collector()->collect(now: true);
        self::assertSame([], $this->mailbox->read, 'What was seen before the failure is still known.');
    }

    public function testTheMailServerCanHandThemOver(): void
    {
        $this->createMember('Mira');
        $this->entry($token = bin2hex(random_bytes(16)));
        $file = (string) tempnam(sys_get_temp_dir(), 'inferno-bounce-');
        try {
            foreach ([Reports::letter($token) => 'came back', 'Subject: Hello' => 'none of the board’s'] as $raw => $said) {
                file_put_contents($file, $raw);
                $stream = fopen('php://memory', 'w+b');
                self::assertIsResource($stream);
                self::assertSame(Command::SUCCESS, $this->app()->container->get(MailBounceCommand::class)->run(new Input(["--file={$file}"], false), new Output($stream)));
                rewind($stream);
                self::assertStringContainsString($said, (string) stream_get_contents($stream));
            }
        } finally {
            unlink($file);
        }
        self::assertSame('bounced', $this->scalar('SELECT status FROM mail_log WHERE token = ?', [$token]));
    }

    public function testFullAdministratorsReadTheLog(): void
    {
        $mira = $this->memberClient('Mira');
        $this->entry($token = bin2hex(random_bytes(16)));
        $this->entry(bin2hex(random_bytes(16)), 'visitor@example.test', 'contact_reply');
        $this->entry(bin2hex(random_bytes(16)), 'visitor@example.test', 'acme_newsletter');
        $this->collector()->take(Reports::report($token));
        $admin = $this->adminClient();
        $admin->get('/admin/mail')->assertOk()->assertSee('Reply in a watched thread')->assertSee('Recipient address rejected')
            ->assertSee('Reply to a contact message')->assertSee('acme newsletter')->assertSee('Members who cannot be reached');
        $admin->get('/admin/mail?status=bounced')->assertOk()->assertSee('mira@example.test')->assertDontSee('visitor@example.test');
        $admin->get('/admin/mail?q=visitor@')->assertOk()->assertSee('visitor@example.test')->assertDontSee('mira@example.test');
        $admin->get('/admin/mail?q=mir')->assertOk()->assertSee('mira@example.test');
        $admin->get('/admin/mail?q=100%25')->assertOk()->assertSee('No e-mails to show.');

        // The member is found, and an administrator may say that the address works.
        $id = $this->memberId('Mira');
        $admin->get('/admin/members?state=unreachable')->assertOk()->assertSee('mira@example.test')->assertSee('1 member');
        $admin->get("/admin/members/{$id}")->assertOk()->assertSee('The address works again');
        $admin->post("/admin/members/{$id}/reachable")->assertRedirect("/admin/members/{$id}");
        self::assertSame(0, $this->state('Mira')['email_unreachable_at']);
        $admin->get('/admin/log')->assertSee('Marked the address as working again');

        $mira->get('/admin/mail')->assertStatus(403);
        $mira->post("/admin/members/{$id}/reachable")->assertStatus(403);
    }

    public function testTheApiTellsAdministrators(): void
    {
        $this->createMember('Mira');
        $this->unreachable('Mira');
        $token = $this->app()->container->get(ApiKeys::class)->create('Test key', 1, [ApiScope::Read, ApiScope::Admin], 0, 1)[0];
        $this->newClient()->json('GET', '/api/v1/admin/members?state=unreachable', headers: ['Authorization' => "Bearer {$token}"])->assertOk()
            ->assertSee('"email_unreachable":true')->assertSee('mira@example.test');
    }

    public function testEntriesGoInTimeAndWithTheAccount(): void
    {
        $mira = $this->createMember('Mira');
        $this->entry(bin2hex(random_bytes(16)));
        $path = $this->app()->container->get(DataExporter::class)->export($mira);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path));
        $emails = json_decode((string) $zip->getFromName('emails.json'), true);
        $zip->close();
        unlink($path);
        self::assertSame([['at' => '2027-01-15T08:00:00Z', 'to' => 'mira@example.test', 'kind' => 'thread_reply', 'status' => 'sent']], $emails);

        $this->entry(bin2hex(random_bytes(16)), 'visitor@example.test', 'contact_reply');
        $this->app()->container->get(AccountEraser::class)->erase($mira);
        self::assertSame(['visitor@example.test'], static::$db->strings('SELECT address FROM mail_log'));

        $this->settings(['mail_log_days' => 10]);
        $this->clock->advance(Duration::fromSeconds(9 * 86_400));
        $this->app()->container->get(BackgroundTasks::class)->run('mail_log');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM mail_log'));
        $this->clock->advance(Duration::fromSeconds(2 * 86_400));
        $this->app()->container->get(BackgroundTasks::class)->run('mail_log');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM mail_log'));
    }

    /** @return array{TestClient, TestClient, int} */
    private function watchedThread(): array
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Mail me');
        static::$db->update('thread_watches', ['notify_email' => true], ['thread_id' => $thread]);
        return [$mira, $jonas, $thread];
    }

    /** Another session of a member made by memberClient(). */
    private function login(string $name): TestClient
    {
        $client = $this->newClient();
        $client->login($name, 'Member-pass-' . strlen($name) . '-x')->assertRedirect('/');
        return $client;
    }

    /** @param array<string, scalar> $values */
    private function settings(array $values): void
    {
        $this->app()->container->get(Settings::class)->save($values);
    }

    private function collector(): BounceCollector
    {
        return $this->app()->container->get(BounceCollector::class);
    }

    private function entry(string $token, string $address = 'mira@example.test', string $template = 'thread_reply'): void
    {
        $this->app()->container->get(MailLog::class)->record($token, $address, $template, MailStatus::Sent);
    }

    /** @return array{status: string, code: string, attempts: int} */
    private function lastEntry(): array
    {
        $row = $this->row('SELECT status, code, attempts FROM mail_log ORDER BY id DESC LIMIT 1');
        self::assertNotNull($row);
        return ['status' => (string) $row['status'], 'code' => (string) $row['code'], 'attempts' => (int) $row['attempts']];
    }

    private function unreachable(string $name): void
    {
        static::$db->update('users', ['email_unreachable_at' => $this->clock->timestamp(), 'email_bounce' => 'unknown'], ['username' => $name]);
    }

    /** @return array{email_unreachable_at: int, email_bounce: string} */
    private function state(string $name): array
    {
        $row = $this->row('SELECT email_unreachable_at, email_bounce FROM users WHERE username = ?', [$name]);
        self::assertNotNull($row);
        return ['email_unreachable_at' => (int) $row['email_unreachable_at'], 'email_bounce' => (string) $row['email_bounce']];
    }

    private function memberId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
