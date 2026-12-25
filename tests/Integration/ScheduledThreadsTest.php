<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Attachment\AttachmentService;
use Inferno\Console\ConsoleApplication;
use Inferno\Console\Output;
use Inferno\Forum\ScheduledThreads;
use Inferno\Http\UploadedFile;
use Inferno\Permission\PermissionService;
use Inferno\Privacy\AccountEraser;
use Inferno\Privacy\IpRetention;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;
use Time\Duration;

/**
 * Threads written now that appear later, as their author: scheduled from
 * the new-thread form, kept on a list that their author and the forum's
 * moderators manage, and published by the background tasks or by whoever
 * opens the forum first.
 */
final class ScheduledThreadsTest extends ForumTestCase
{
    private const string FORM = '/forums/' . self::GENERAL . '/post-thread';
    private const string FORUM = '/forums/' . self::GENERAL . '/general-discussion';
    private const string LIST = '/scheduled-threads';

    /** @var list<string> */
    private array $temporary = [];

    protected function tearDown(): void
    {
        $storage = dirname(__DIR__, 2) . '/storage/attachments/';
        foreach (static::$db->column('SELECT storage_key FROM attachments') as $key) {
            if (is_string($key) && $key !== '' && !str_contains($key, '..')) {
                @unlink($storage . $key);
                @unlink($storage . $key . '.thumb.webp');
            }
        }
        array_map(unlink(...), array_filter($this->temporary, is_file(...)));
        parent::tearDown();
    }

    public function testAModeratorSchedulesAThreadThatAppearsAtItsTime(): void
    {
        $mira = $this->memberClient('Mira');
        $mira->post('/forums/' . self::GENERAL . '/watch', ['notify_on' => 'thread'])->assertRedirect();
        $vera = $this->moderatorClient('Vera');
        $threadsBefore = (int) $this->node(self::GENERAL)['thread_count'];

        // Only those who may schedule threads are offered it.
        $vera->get(self::FORM)->assertOk()
            ->assertSee('Publish later')
            ->assertSee('name="publish_at"')
            ->assertSee('data-label-later="Schedule thread"');
        $mira->get(self::FORM)->assertOk()->assertDontSee('name="publish_at"');
        $vera->get('/account')->assertOk()->assertSee('href="/scheduled-threads"');
        $mira->get('/account')->assertOk()->assertDontSee('href="/scheduled-threads"');

        $vera->post(self::FORM, [
            'title' => 'Board meeting on Friday',
            'message' => 'The agenda follows on the day.',
            'attachment_key' => 'n2-5-meeting',
            'tags' => 'meetings, agenda',
            'poll_question' => 'Which room suits you?',
            'poll_options' => ['Hall', 'Library'],
            'publish_at' => $this->local(2 * 3600),
        ])->assertRedirect(self::LIST);
        $row = $this->row('SELECT * FROM scheduled_threads') ?? [];
        self::assertSame('Board meeting on Friday', $row['title']);
        self::assertSame(self::GENERAL, (int) $row['node_id']);
        self::assertSame($this->id('Vera'), (int) $row['user_id']);
        self::assertSame($this->clock->timestamp() + 2 * 3600, (int) $row['publish_at']);
        self::assertSame(['meetings', 'agenda'], json_decode((string) $row['tags'], true));
        self::assertSame('Which room suits you?', json_decode((string) $row['poll'], true)['question']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM threads WHERE title = ?', ['Board meeting on Friday']));

        $vera->get(self::LIST)->assertOk()
            ->assertSee('Your thread is scheduled for')
            ->assertSee('Board meeting on Friday')
            ->assertSee('in General Discussion')
            ->assertSee('With a poll');
        // The forum tells those who manage it; nobody else learns of it.
        $vera->get(self::FORUM)->assertOk()
            ->assertSee('data-scheduled-notice')
            ->assertSee('1 thread is scheduled for this forum.')
            ->assertSee('href="/scheduled-threads?forum=' . self::GENERAL . '"');
        $mira->get(self::FORUM)->assertOk()->assertDontSee('data-scheduled-notice')->assertDontSee('Board meeting on Friday');
        $this->newClient()->get(self::FORUM)->assertOk()->assertDontSee('data-scheduled-notice');

        self::assertSame(0, $this->app()->container->get(ScheduledThreads::class)->runDue());

        // The background tasks publish it once its time has come, with what a new thread sends.
        $this->clock->advance(Duration::fromSeconds(2 * 3600));
        [$code, $output] = $this->console(['bin/inferno', 'cron']);
        self::assertSame(0, $code, $output);
        self::assertMatchesRegularExpression('/Scheduled threads\s+1\n/', $output);
        $thread = $this->row('SELECT * FROM threads WHERE title = ?', ['Board meeting on Friday']) ?? [];
        self::assertSame($this->id('Vera'), (int) $thread['user_id']);
        self::assertSame($this->clock->timestamp(), (int) $thread['created_at']);
        self::assertSame('Which room suits you?', $this->scalar('SELECT question FROM polls WHERE thread_id = ?', [$thread['id']]));
        self::assertSame(['agenda', 'meetings'], static::$db->column(
            'SELECT t.name FROM thread_tags tt JOIN tags t ON t.id = tt.tag_id WHERE tt.thread_id = ? ORDER BY t.name',
            [$thread['id']],
        ));
        self::assertSame($threadsBefore + 1, (int) $this->node(self::GENERAL)['thread_count']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM scheduled_threads'));
        self::assertSame(['forum_thread'], static::$db->column('SELECT alert_type FROM alerts WHERE user_id = ?', [$this->id('Mira')]));

        $vera->get(self::FORUM)->assertOk()->assertDontSee('data-scheduled-notice')->assertSee('Board meeting on Friday');
        $vera->get(self::LIST)->assertOk()->assertSee('No scheduled threads');
    }

    public function testTimesAreReadInTheAuthorsTimeZoneAndChecked(): void
    {
        $vera = $this->moderatorClient('Vera');
        $referer = ['Referer' => 'http://localhost' . self::FORM];
        $thread = ['title' => 'Quarterly report', 'message' => 'Numbers follow.'];
        $cases = [
            [$this->local(30), 'Choose a time at least a minute from now.'],
            [$this->local(-3600), 'Choose a time at least a minute from now.'],
            ['2027-02-30T10:00', 'Enter a date and time.'],
            ['next friday', 'Enter a date and time.'],
            [$this->local(366 * 86_400), 'Choose a time within the next 365 days.'],
        ];
        foreach ($cases as [$when, $error]) {
            $vera->post(self::FORM, [...$thread, 'publish_at' => $when], $referer)->assertRedirect(self::FORM);
            $vera->get(self::FORM)->assertSee($error)->assertSee('value="' . $when . '"');
        }
        // Problems with the time and the thread are reported together.
        $vera->post(self::FORM, ['title' => 'No', 'message' => 'Short title.', 'publish_at' => 'soon'], $referer)->assertRedirect(self::FORM);
        $vera->get(self::FORM)->assertSee('Please enter at least 3 characters.')->assertSee('Enter a date and time.');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM scheduled_threads'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM threads WHERE title = ?', ['Quarterly report']));

        // Members without the right are refused instead of posting the thread at once.
        $mira = $this->memberClient('Mira');
        $mira->post(self::FORM, [...$thread, 'publish_at' => $this->local(3600)])->assertStatus(403);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM threads WHERE title = ?', ['Quarterly report']));

        // 12:00 in Berlin is 11:00 UTC in January.
        static::$db->update('users', ['timezone' => 'Europe/Berlin'], ['username' => 'Vera']);
        $vera->get(self::FORM)->assertSee('In your time zone (Europe/Berlin).')->assertSee('min="2027-01-15T09:01"');
        $form = [...$thread, 'attachment_key' => 'n2-5-report', 'publish_at' => '2027-01-15T12:00'];
        $vera->post(self::FORM, $form)->assertRedirect(self::LIST);
        self::assertSame(1_800_000_000 + 3 * 3600, (int) $this->scalar('SELECT publish_at FROM scheduled_threads'));
        $id = (int) $this->scalar('SELECT id FROM scheduled_threads');
        $vera->get(self::LIST . "/{$id}/edit")->assertOk()->assertSee('value="2027-01-15T12:00"');

        // The same form sent twice schedules one thread.
        $vera->post(self::FORM, $form)->assertRedirect(self::LIST);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM scheduled_threads'));

        for ($i = 2; $i <= ScheduledThreads::PER_MEMBER; $i++) {
            static::$db->insert('scheduled_threads', [
                'node_id' => self::GENERAL,
                'user_id' => $this->id('Vera'),
                'title' => "Report {$i}",
                'message' => 'Later.',
                'publish_at' => $this->clock->timestamp() + $i * 86_400,
                'created_at' => $this->clock->timestamp(),
            ]);
        }
        $vera->post(self::FORM, [...$form, 'attachment_key' => 'n2-5-more'], $referer)->assertRedirect(self::FORM);
        $vera->get(self::FORM)->assertSee('You can have up to 25 scheduled threads at once.');
        self::assertSame(ScheduledThreads::PER_MEMBER, (int) $this->scalar('SELECT COUNT(*) FROM scheduled_threads'));
    }

    public function testAuthorsAndTheForumsModeratorsManageScheduledThreads(): void
    {
        $this->allowMembersToSchedule();
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $mira->post(self::FORM, ['title' => 'Mira plans ahead', 'message' => 'Text by Mira.', 'publish_at' => $this->local(3600)])->assertRedirect(self::LIST);
        $jonas->post(self::FORM, ['title' => 'Jonas plans ahead', 'message' => 'Text by Jonas.', 'publish_at' => $this->local(7200)])->assertRedirect(self::LIST);
        $jonas->post(self::FORM, ['title' => 'Jonas plans more', 'message' => 'More by Jonas.', 'publish_at' => $this->local(10_800)])->assertRedirect(self::LIST);
        [$miras, $jonass, $jonasMore] = array_map(intval(...), static::$db->column('SELECT id FROM scheduled_threads ORDER BY id'));

        // Members see and manage only their own.
        $mira->get(self::LIST)->assertOk()->assertSee('Mira plans ahead')->assertDontSee('Jonas plans');
        $mira->get(self::LIST . "/{$jonass}/edit")->assertStatus(404);
        $mira->post(self::LIST . "/{$jonass}/edit", ['title' => 'Taken over', 'message' => 'Mine now.', 'publish_at' => $this->local(3600)])->assertStatus(404);
        $mira->post(self::LIST . "/{$jonass}/publish")->assertStatus(404);
        $mira->post(self::LIST . "/{$jonass}/delete")->assertStatus(404);
        $mira->get(self::FORUM)->assertSee('You have 1 thread scheduled for this forum.');
        $this->newClient()->get(self::LIST)->assertRedirect('/login');

        // The author edits it in a form that starts with what was scheduled.
        $mira->get(self::LIST . "/{$miras}/edit")->assertOk()
            ->assertSee('value="Mira plans ahead"')
            ->assertSee('Text by Mira.')
            ->assertSee('value="' . $this->local(3600) . '"');
        $mira->post(self::LIST . "/{$miras}/edit", ['title' => 'Mira plans further ahead', 'message' => 'Text by Mira, revised.', 'publish_at' => $this->local(5 * 3600)])
            ->assertRedirect(self::LIST);
        $mira->get(self::LIST)->assertSee('The scheduled thread was saved.')->assertSee('Mira plans further ahead');
        self::assertSame($this->clock->timestamp() + 5 * 3600, (int) $this->scalar('SELECT publish_at FROM scheduled_threads WHERE id = ?', [$miras]));

        // Moderators see every thread scheduled for their forums, and what they change is logged.
        $vera = $this->moderatorClient('Vera');
        $vera->get(self::LIST)->assertOk()->assertSee('Mira plans further ahead')->assertSee('Jonas plans ahead')->assertSee('Jonas plans more');
        $vera->get(self::FORUM)->assertSee('3 threads are scheduled for this forum.');
        $vera->get(self::LIST . '?forum=' . self::GENERAL)->assertOk()->assertSee('Only threads scheduled for General Discussion.');
        $vera->get(self::LIST . "/{$jonass}/edit")->assertOk()->assertSee('by <a');
        $vera->post(self::LIST . "/{$jonass}/edit", ['title' => 'Jonas plans ahead, tidied', 'message' => 'Text by Jonas.', 'publish_at' => $this->local(7200), 'forum' => (string) self::GENERAL])
            ->assertRedirect(self::LIST . '?forum=' . self::GENERAL);
        $log = $this->row("SELECT * FROM moderation_log WHERE action = 'scheduled_thread_edit'") ?? [];
        self::assertSame($this->id('Jonas'), (int) $log['content_user_id']);
        self::assertSame('Jonas plans ahead, tidied', $log['content_title']);

        $vera->post(self::LIST . "/{$jonasMore}/delete")->assertRedirect(self::LIST);
        self::assertNull($this->row('SELECT id FROM scheduled_threads WHERE id = ?', [$jonasMore]));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'scheduled_thread_delete'"));
        $vera->post(self::LIST . "/{$jonasMore}/delete")->assertStatus(404);

        $vera->post(self::LIST . "/{$jonass}/publish")->assertRedirect('/threads/');
        self::assertSame($this->id('Jonas'), (int) $this->scalar('SELECT user_id FROM threads WHERE title = ?', ['Jonas plans ahead, tidied']));
        self::assertSame('thread', $this->scalar("SELECT content_type FROM moderation_log WHERE action = 'scheduled_thread_publish'"));

        // What authors do to their own is not logged.
        $mira->post(self::LIST . "/{$miras}/publish")->assertRedirect('/threads/');
        self::assertSame($this->id('Mira'), (int) $this->scalar('SELECT user_id FROM threads WHERE title = ?', ['Mira plans further ahead']));
        self::assertSame(3, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action LIKE 'scheduled_thread%'"));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM scheduled_threads'));
        $mira->get(self::LIST)->assertSee('No scheduled threads');
    }

    public function testAThreadThatCannotBePublishedWaitsWithTheReasonAndItsAuthorIsTold(): void
    {
        $vera = $this->moderatorClient('Vera');
        $vera->post(self::FORM, ['title' => 'A long announcement', 'message' => str_repeat('Long text. ', 20), 'publish_at' => $this->local(3600)])->assertRedirect(self::LIST);
        $id = (int) $this->scalar('SELECT id FROM scheduled_threads');
        $scheduled = $this->app()->container->get(ScheduledThreads::class);

        // By the time it is due, the board takes shorter messages.
        $this->app()->container->get(Settings::class)->save(['max_message_length' => 100]);
        $this->clock->advance(Duration::fromSeconds(3600));
        self::assertSame(0, $scheduled->runDue());
        $row = $this->row('SELECT failure, failed_at FROM scheduled_threads WHERE id = ?', [$id]) ?? [];
        self::assertSame('invalid', $row['failure']);
        self::assertSame($this->clock->timestamp(), (int) $row['failed_at']);
        self::assertSame(['scheduled_failed'], static::$db->column('SELECT alert_type FROM alerts WHERE user_id = ?', [$this->id('Vera')]));

        // It is not tried again until it is changed, and its author is told once.
        $this->clock->advance(Duration::fromSeconds(600));
        self::assertSame(0, $scheduled->runDue());
        $this->newClient()->get(self::FORUM)->assertOk()->assertDontSee('A long announcement');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM alerts WHERE user_id = ?', [$this->id('Vera')]));
        $vera->get('/alerts')->assertOk()->assertSee('Your scheduled thread “A long announcement” could not be published.');
        $vera->get(self::LIST)->assertOk()
            ->assertSee('data-scheduled-failed')
            ->assertSee('Could not be published')
            ->assertSee('Something in it is no longer accepted');
        // Publishing it by hand says what is wrong and keeps it.
        $vera->post(self::LIST . "/{$id}/publish")->assertRedirect(self::LIST);
        $vera->get(self::LIST)->assertSee('Please use at most 100 characters.');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM scheduled_threads'));

        // Edited, it waits for its new time like any other.
        $vera->post(self::LIST . "/{$id}/edit", ['title' => 'A short announcement', 'message' => 'Short now.', 'publish_at' => $this->local(3600)])->assertRedirect(self::LIST);
        $row = $this->row('SELECT failure, failed_at FROM scheduled_threads WHERE id = ?', [$id]) ?? [];
        self::assertSame(['', 0], [$row['failure'], (int) $row['failed_at']]);
        $this->clock->advance(Duration::fromSeconds(3600));
        self::assertSame(1, $scheduled->runDue());
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM threads WHERE title = ?', ['A short announcement']));

        // A member who may no longer start threads there.
        $this->allowMembersToSchedule();
        $mira = $this->memberClient('Mira');
        $mira->post(self::FORM, ['title' => 'Before the forum closed', 'message' => 'Too late.', 'publish_at' => $this->local(3600)])->assertRedirect(self::LIST);
        static::$db->upsert('permission_entries', ['group_id' => 2, 'node_id' => self::GENERAL, 'permission' => 'forum.post_thread', 'value' => 2], ['group_id', 'node_id', 'permission']);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $this->clock->advance(Duration::fromSeconds(3600));
        self::assertSame(0, $scheduled->runDue());
        self::assertSame('permission', $this->scalar('SELECT failure FROM scheduled_threads WHERE user_id = ?', [$this->id('Mira')]));

        // An author who is banned meanwhile: the thread can only be deleted.
        $vera->post(self::FORM, ['title' => 'Banned before it appears', 'message' => 'Never shown.', 'publish_at' => $this->local(3600)])->assertRedirect(self::LIST);
        $banned = (int) $this->scalar('SELECT id FROM scheduled_threads WHERE user_id = ?', [$this->id('Vera')]);
        static::$db->update('users', ['is_banned' => true], ['username' => 'Vera']);
        $this->clock->advance(Duration::fromSeconds(3600));
        self::assertSame(0, $scheduled->runDue());
        self::assertSame('author', $this->scalar('SELECT failure FROM scheduled_threads WHERE id = ?', [$banned]));
        $admin = $this->adminClient();
        $admin->get(self::LIST)->assertOk()->assertSee('Banned before it appears')->assertSee('Its author could not post at that time');
        $admin->get(self::LIST . "/{$banned}/edit")->assertRedirect(self::LIST);
        $admin->get(self::LIST)->assertSee('Its author can no longer post, so it can only be deleted.');
        $admin->post(self::LIST . "/{$banned}/publish")->assertRedirect(self::LIST);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM threads WHERE title = ?', ['Banned before it appears']));
        $admin->post(self::LIST . "/{$banned}/delete")->assertRedirect(self::LIST);
        self::assertNull($this->row('SELECT id FROM scheduled_threads WHERE id = ?', [$banned]));
    }

    public function testDueThreadsAppearWhenTheirForumOrTheListIsOpenedFirst(): void
    {
        $vera = $this->moderatorClient('Vera');
        $vera->post(self::FORM, ['title' => 'Opened by a guest', 'message' => 'Due first.', 'publish_at' => $this->local(3600)])->assertRedirect(self::LIST);
        $vera->post(self::FORM, ['title' => 'Opened from the list', 'message' => 'Due next.', 'publish_at' => $this->local(7200)])->assertRedirect(self::LIST);

        $this->clock->advance(Duration::fromSeconds(3600));
        $this->newClient()->get(self::FORUM)->assertOk()->assertSee('Opened by a guest')->assertDontSee('Opened from the list');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM scheduled_threads'));

        $this->clock->advance(Duration::fromSeconds(3600));
        $vera->get(self::LIST)->assertOk()->assertSee('No scheduled threads');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM threads WHERE title = ?', ['Opened from the list']));
    }

    public function testUploadsWaitWithTheScheduledThreadAndGoWithIt(): void
    {
        $vera = $this->moderatorClient('Vera');
        $upload = $vera->postJson('/attachments/upload', ['attachment_key' => 'n2-5-photos'], ['file' => $this->file('photo.png')])->assertOk()->json();
        $vera->post(self::FORM, [
            'title' => 'Photos from the trip',
            'message' => "Here they are:\n\n" . $upload['markdown'],
            'attachment_key' => 'n2-5-photos',
            'publish_at' => $this->local(3 * 86_400),
        ])->assertRedirect(self::LIST);
        $stray = $vera->postJson('/attachments/upload', ['attachment_key' => 'n2-5-stray'], ['file' => $this->file('stray.png')])->assertOk()->json();
        $vera->get('/account/attachments')->assertOk()->assertSee('In a thread scheduled for later:')->assertSee('photo.png');

        // Files for a scheduled thread outlast the day that unused uploads get.
        $this->clock->advance(Duration::fromSeconds(2 * 86_400));
        self::assertSame(1, $this->app()->container->get(AttachmentService::class)->pruneOrphans());
        self::assertNull($this->row('SELECT id FROM attachments WHERE id = ?', [$stray['id']]));
        self::assertNotNull($this->row('SELECT id FROM attachments WHERE id = ?', [$upload['id']]));

        $this->clock->advance(Duration::fromSeconds(86_400));
        self::assertSame(1, $this->app()->container->get(ScheduledThreads::class)->runDue());
        $post = (int) $this->scalar('SELECT first_post_id FROM threads WHERE title = ?', ['Photos from the trip']);
        self::assertSame($post, (int) $this->scalar('SELECT content_id FROM attachments WHERE id = ?', [$upload['id']]));

        // Deleting a scheduled thread deletes its files.
        $vera = $this->newClient();
        $vera->login('Vera', 'Member-pass-4-x')->assertRedirect('/');
        $later = $vera->postJson('/attachments/upload', ['attachment_key' => 'n2-5-later'], ['file' => $this->file('later.png')])->assertOk()->json();
        $vera->post(self::FORM, ['title' => 'Never mind', 'message' => $later['markdown'], 'attachment_key' => 'n2-5-later', 'publish_at' => $this->local(3600)])->assertRedirect(self::LIST);
        $id = (int) $this->scalar('SELECT id FROM scheduled_threads');
        $vera->post(self::LIST . "/{$id}/delete")->assertRedirect(self::LIST);
        self::assertNull($this->row('SELECT id FROM attachments WHERE id = ?', [$later['id']]));
    }

    public function testScheduledThreadsAreExportedAndErasedAndTheirAddressesExpire(): void
    {
        $vera = $this->moderatorClient('Vera');
        $vera->post(self::FORM, ['title' => 'Plans for the summer', 'message' => 'Mostly hiking.', 'publish_at' => $this->local(200 * 86_400)])->assertRedirect(self::LIST);
        self::assertNotSame('', $this->scalar('SELECT ip FROM scheduled_threads'));

        $export = json_decode($this->exportOf('Vera', 'Member-pass-4-x')['scheduled_threads.json'] ?? '', true);
        self::assertSame('Plans for the summer', $export[0]['title']);
        self::assertSame('General Discussion', $export[0]['forum']);
        self::assertSame('Mostly hiking.', $export[0]['message']);

        // Addresses are kept no longer than the board keeps them anywhere else.
        $this->app()->container->get(Settings::class)->save(['ip_retention_days' => 30]);
        $this->clock->advance(Duration::fromSeconds(31 * 86_400));
        $this->app()->container->get(IpRetention::class)->prune();
        self::assertSame('', $this->scalar('SELECT ip FROM scheduled_threads'));

        $this->app()->container->get(AccountEraser::class)->erase($this->user($this->id('Vera')));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM scheduled_threads'));
    }

    public function testSchedulingSpeaksGerman(): void
    {
        $vera = $this->moderatorClient('Vera');
        $vera->post('/language', ['locale' => 'de'])->assertRedirect();
        $vera->get(self::FORM)->assertOk()->assertSee('Später veröffentlichen')->assertSee('data-label-later="Thema planen"');
        $vera->post(self::FORM, ['title' => 'Sommerfest', 'message' => 'Kommt alle.', 'publish_at' => $this->local(3600)])->assertRedirect(self::LIST);
        $vera->get(self::LIST)->assertOk()->assertSee('Geplante Themen')->assertSee('Dein Thema ist für')->assertSee('Sommerfest');
    }

    private function moderatorClient(string $name): TestClient
    {
        $password = 'Member-pass-' . strlen($name) . '-x';
        $this->createMember($name, $password, 4);
        $client = $this->newClient();
        $client->login($name, $password)->assertRedirect('/');
        return $client;
    }

    private function allowMembersToSchedule(): void
    {
        static::$db->upsert('permission_entries', ['group_id' => 2, 'node_id' => 0, 'permission' => 'forum.schedule_threads', 'value' => 1], ['group_id', 'node_id', 'permission']);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
    }

    private function id(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }

    /** A date and time field's value, in UTC, $offset seconds from now. */
    private function local(int $offset): string
    {
        return gmdate('Y-m-d\TH:i', $this->clock->timestamp() + $offset);
    }

    private function file(string $name): UploadedFile
    {
        $image = imagecreatetruecolor(40, 30);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 80, 30));
        ob_start();
        imagepng($image);
        $contents = (string) ob_get_clean();
        $path = (string) tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, $contents);
        $this->temporary[] = $path;
        return new UploadedFile($path, $name, strlen($contents), UPLOAD_ERR_OK);
    }

    /**
     * @param list<string> $argv
     * @return array{int, string}
     */
    private function console(array $argv): array
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $code = new ConsoleApplication($this->app())->run($argv, new Output($stream));
        rewind($stream);
        return [$code, (string) stream_get_contents($stream)];
    }

    /**
     * @return array<string, string> the files of the member's data export
     */
    private function exportOf(string $name, string $password): array
    {
        $client = $this->newClient();
        $client->login($name, $password)->assertRedirect('/');
        $archive = $client->post('/account/privacy/export', ['export_password' => $password])->assertOk()->body();
        $path = (string) tempnam(sys_get_temp_dir(), 'export');
        $this->temporary[] = $path;
        file_put_contents($path, $archive);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path) === true);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        return $files;
    }
}
