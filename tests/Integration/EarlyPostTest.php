<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Alert\AlertType;
use Inferno\Auth\Totp;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Privacy\AccountEraser;
use Inferno\Privacy\DataExporter;
use Inferno\Privacy\IpRetention;
use Inferno\Queue\JobRunner;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\System\BackgroundTasks;
use Inferno\System\RunBy;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestResponse;
use Inferno\User\SystemGroup;
use Time\Duration;
use ZipArchive;

/**
 * Writing before registering: guests write a reply or a thread, sign up or
 * in, and it is posted; or it waits for their account, or comes back to them
 * with the reason.
 */
final class EarlyPostTest extends ForumTestCase
{
    public function testAGuestsReplyIsPostedOnceTheyHaveSignedUp(): void
    {
        $thread = $this->startThread($this->memberClient('Mira'), 'Which rope for beginners?');
        $guest = $this->newClient();
        $page = $guest->follow($guest->get("/threads/{$thread}"))->assertOk()
            ->assertSee('data-early-reply')->assertSee('To post it you need an account')
            ->assertSee('Sign up and post')->assertSee('Log in and post');
        // Nothing in it is for members only: no drafts, uploads or sending in the background.
        $page->assertDontSee('data-quick-reply')->assertDontSee('data-draft-key="thread')->assertDontSee('data-upload');

        $guest->post("/threads/{$thread}/reply", ['early' => '1', 'message' => 'A **soft** one, I think.', 'next' => 'register'])->assertRedirect('/register');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM posts WHERE thread_id = ?', [$thread]), 'nothing is posted yet');
        $this->newClient()->follow($this->newClient()->get("/threads/{$thread}"))->assertDontSee('I think.');

        // Every page that leads to an account says what waits, and for what.
        $guest->get('/register')->assertOk()->assertSee('Your text is waiting')->assertSee('Which rope for beginners?')->assertSee('A soft one, I think.')
            ->assertSee('It appears under your name as soon as you are signed in.')->assertSee('nobody else sees it. If you do not sign in, it is deleted after 24 hours.')
            ->assertDontSee('data-early-waiting');
        $guest->get('/login')->assertSee('data-early-kept')->assertDontSee('data-early-waiting');
        $guest->get('/members')->assertSee('What you wrote has not been posted yet.')->assertSee('data-early-waiting');
        $this->newClient()->get('/register')->assertDontSee('data-early-kept');

        $landed = $this->signUp($guest, 'Lena')->assertRedirect('/posts/');
        $lena = $this->userId('Lena');
        $post = $this->row('SELECT * FROM posts WHERE thread_id = ? AND position = 1', [$thread]);
        self::assertNotNull($post);
        self::assertSame([$lena, 'A **soft** one, I think.', 'visible', '127.0.0.1'], [(int) $post['user_id'], $post['message'], $post['state'], $post['ip']]);
        self::assertSame('/posts/' . $post['id'], $landed->location());
        $guest->follow($landed)->assertOk()->assertSee('Welcome to the community, Lena!')->assertSee('Your reply has been posted.')->assertSee('<strong>soft</strong>');
        $this->assertNothingKept();
        // It is gone from the session as well.
        $guest->get('/early-posts')->assertOk()->assertSee('Nothing is waiting');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE user_id = ? AND alert_type = 'reply'", [$this->userId('Mira')]));
    }

    public function testAGuestsThreadIsPostedOnceTheyHaveLoggedIn(): void
    {
        $this->createMember('Jonas', 'Member-pass-5-x');
        static::$db->update('nodes', ['forum_mode' => 'mixed', 'thread_template' => 'What I tried so far:'], ['id' => self::GENERAL]);
        $prefix = static::$db->insert('thread_prefixes', ['title' => 'Help wanted', 'style' => '', 'display_order' => 1, 'created_at' => $this->clock->timestamp()]);
        static::$db->insert('node_prefixes', ['node_id' => self::GENERAL, 'prefix_id' => $prefix], idColumn: null);
        $form = '/forums/' . self::GENERAL . '/post-thread';

        $guest = $this->newClient();
        $guest->follow($guest->get('/forums/' . self::GENERAL))->assertOk()->assertSee('href="' . $form . '"');
        $guest->get($form)->assertOk()->assertSee('name="robots" content="noindex')->assertSee('What I tried so far:')->assertSee('name="thread_type"')
            ->assertSee('Help wanted')->assertDontSee('name="poll_question"')->assertDontSee('data-upload')->assertDontSee('name="publish_at"');
        $guest->post($form, [
            'early' => '1', 'title' => 'Knots that hold', 'message' => 'Which ones do you use?', 'prefix_id' => (string) $prefix, 'thread_type' => 'question', 'next' => 'login',
        ])->assertRedirect('/login');

        // Going back shows what they wrote; sending again replaces it.
        $guest->get($form)->assertOk()->assertSee('value="Knots that hold"')->assertSee('Which ones do you use?');
        $guest->post($form, [
            'early' => '1', 'title' => 'Knots that really hold', 'message' => 'Which ones do you trust?', 'prefix_id' => (string) $prefix, 'thread_type' => 'question', 'next' => 'login',
        ])->assertRedirect('/login');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM early_posts'));
        $guest->get('/login')->assertSee('New thread “Knots that really hold” in <a href="/forums/' . self::GENERAL . '">General Discussion</a>')->assertDontSee('Knots that hold');

        $landed = $guest->login('Jonas', 'Member-pass-5-x')->assertRedirect('/posts/');
        $thread = $this->row("SELECT * FROM threads WHERE title = 'Knots that really hold'");
        self::assertNotNull($thread);
        self::assertSame(
            [$this->userId('Jonas'), $prefix, 'question', '/posts/' . $thread['first_post_id']],
            [(int) $thread['user_id'], (int) $thread['prefix_id'], $thread['thread_type'], $landed->location()],
        );
        $guest->follow($landed)->assertSee('Your thread has been posted.')->assertSee('Which ones do you trust?');
        $this->assertNothingKept();
    }

    public function testTheExcerptReadsLikeThePostWill(): void
    {
        $first = $this->startThread($this->memberClient('Mira'), 'Long walks');
        $second = $this->startThread($this->memberClient('Jonas'), 'Short walks');
        $guest = $this->newClient();
        $this->write($guest, $first, "> Someone else's words\n\nI prefer **short** stages, see [this map](https://maps.example/a), ||or not||.\n\n- Bring <water>");
        $this->write($guest, $second, '> Nothing but a quote');
        $guest->get('/login')
            ->assertSee('<blockquote class="registration__note">I prefer short stages, see this map, …. Bring &lt;water&gt;</blockquote>')
            ->assertSee('<blockquote class="registration__note">&gt; Nothing but a quote</blockquote>');
    }

    public function testATextWaitsUntilTheAddressIsConfirmed(): void
    {
        $this->settings(['email_verification' => true]);
        $thread = $this->startThread($this->memberClient('Mira'), 'Climbing shoes');
        $guest = $this->newClient();
        $this->write($guest, $thread, 'Half a size smaller.');
        $guest->get('/register')->assertSee('as soon as you have confirmed your e-mail address');
        // The account cannot post yet, so the text waits with it, and its owner can look at it.
        $guest->follow($this->signUp($guest, 'Lena')->assertRedirect("/threads/{$thread}"))->assertSee('What you wrote appears as soon as your account is active.')
            ->assertDontSee('Half a size smaller.');
        $guest->get('/members')->assertSee('What you wrote appears after that.')->assertSee('href="/early-posts"');
        $guest->get('/early-posts')->assertOk()->assertSee('Half a size smaller.')->assertSee('Climbing shoes')->assertDontSee('Not posted.')->assertDontSee('Open in the editor');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM posts WHERE thread_id = ?', [$thread]));

        // The link in the e-mail opens in another browser: the reply is posted all the same, and shown there.
        $phone = $this->newClient();
        $post = $phone->get($this->mailedLink('lena@example.test', '~/account/verify-email/[A-Za-z0-9_-]{43}~'))->assertRedirect('/posts/');
        $phone->follow($post)->assertOk()->assertSee('Your reply has been posted.')->assertSee('Half a size smaller.')->assertSee('data-early-reply');
        self::assertSame($this->userId('Lena'), (int) $this->scalar('SELECT user_id FROM posts WHERE thread_id = ? AND position = 1', [$thread]));
        $guest->get('/early-posts')->assertSee('Nothing is waiting');
        $this->assertNothingKept();
    }

    public function testWhereThePostIsNotOpenToAnyoneTheOtherBrowserLearnsNothing(): void
    {
        $this->settings(['email_verification' => true]);
        $thread = $this->startThread($this->memberClient('Mira'), 'Climbing shoes');
        $guest = $this->newClient();
        $this->write($guest, $thread, 'Half a size smaller.');
        $this->signUp($guest, 'Lena');
        // The forum closes to guests before Lena opens the link.
        $this->permit(SystemGroup::Guest, Permission::ViewThreads, PermissionValue::Never);
        $link = $this->mailedLink('lena@example.test', '~/account/verify-email/[A-Za-z0-9_-]{43}~');
        $phone = $this->newClient();
        $phone->get($link)->assertRedirect('/');
        self::assertSame(1, (int) $this->scalar('SELECT position FROM posts WHERE user_id = ?', [$this->userId('Lena')]));

        // And one that cannot be posted is explained to its author alone.
        $this->permit(SystemGroup::Guest, Permission::ViewThreads, PermissionValue::Allow);
        $other = $this->newClient();
        $this->write($other, $thread, 'Buy them in the evening.');
        $this->signUp($other, 'Pia');
        static::$db->update('threads', ['is_locked' => true], ['id' => $thread]);
        $phone = $this->newClient();
        $phone->get($this->mailedLink('pia@example.test', '~/account/verify-email/[A-Za-z0-9_-]{43}~'))->assertRedirect('/login');
        $phone->get('/login')->assertSee('One text was not posted.')->assertDontSee('Buy them in the evening.');
        $phone->login('Pia', 'A-good-passphrase-7')->assertRedirect('/early-posts');
        $phone->get('/early-posts')->assertSee('Buy them in the evening.')->assertSee('No new posts were accepted there.');
    }

    public function testTheTeamReadsWhatWaitsBeforeItApprovesTheAccount(): void
    {
        $this->settings(['approve_registrations' => true]);
        $thread = $this->startThread($this->memberClient('Mira'), 'Boulder hall opening');
        $guest = $this->newClient();
        $this->write($guest, $thread, 'I would <b>love</b> to come.');
        $guest->get('/register')->assertSee('as soon as the team has approved your account')->assertSee('The team reads it together with your registration');
        $this->signUp($guest, 'Lena')->assertRedirect("/threads/{$thread}");

        $admin = $this->adminClient();
        $admin->get('/mod/registrations')->assertOk()->assertSee('Posted when you approve the account:')
            ->assertSee('Boulder hall opening')->assertSee('I would &lt;b&gt;love&lt;/b&gt; to come.');
        $admin->post('/mod/registrations/' . $this->userId('Lena') . '/approve')->assertRedirect();
        $post = $this->row('SELECT * FROM posts WHERE thread_id = ? AND position = 1', [$thread]);
        self::assertNotNull($post);
        // Lena's own address, not the moderator's.
        self::assertSame([$this->userId('Lena'), 'visible', '127.0.0.1'], [(int) $post['user_id'], $post['state'], $post['ip']]);
        $mail = $this->mailTo('lena@example.test');
        self::assertStringContainsString('What you wrote in “Boulder hall opening” before signing up has now been posted.', $mail);
        self::assertStringContainsString('/posts/' . $post['id'], $mail);

        // A rejected applicant's text goes with the account.
        $other = $this->newClient();
        $this->write($other, $thread, 'Buy cheap shoes!');
        $this->signUp($other, 'Spammy');
        $admin->post('/mod/registrations/' . $this->userId('Spammy') . '/reject')->assertRedirect();
        $this->assertNothingKept();
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM posts WHERE thread_id = ?', [$thread]));

        // An administrator can approve an account in the admin area as well.
        $third = $this->newClient();
        $this->write($third, $thread, 'Me too.');
        $this->signUp($third, 'Ole');
        $ole = $this->userId('Ole');
        $this->confirmAgain($admin);
        $admin->post("/admin/members/{$ole}", ['username' => 'Ole', 'email' => 'ole@example.test', 'state' => 'valid', 'primary_group_id' => '2'])->assertRedirect("/admin/members/{$ole}");
        self::assertSame('Me too.', $this->scalar('SELECT message FROM posts WHERE user_id = ?', [$ole]));
        $this->assertNothingKept();
    }

    public function testNewMembersWhosePostsAreCheckedLearnThatItWaitsForAModerator(): void
    {
        $thread = $this->startThread($this->adminClient(), 'Checked first');
        $this->settings(['new_member_moderated_posts' => 1]);
        $guest = $this->newClient();
        $this->write($guest, $thread, 'Hello from a newcomer.');
        $guest->follow($this->signUp($guest, 'Lena')->assertRedirect('/posts/'))
            ->assertSee('Your reply has been submitted and will appear once a moderator approves it.')->assertSee('Hello from a newcomer.');
        self::assertSame('moderated', $this->scalar('SELECT state FROM posts WHERE user_id = ?', [$this->userId('Lena')]));
    }

    public function testATextThatCannotBePostedComesBackWithTheReason(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->createMember('Jonas', 'Member-pass-5-x');
        $locked = $this->startThread($mira, 'Locked meanwhile');
        $gone = $this->startThread($mira, 'Deleted meanwhile');
        $banned = $this->startThread($mira, 'Banned from here');
        $guest = $this->newClient();
        $this->write($guest, $locked, 'Too late for this one.');
        $this->write($guest, $gone, 'And for that one.');
        $this->write($guest, $banned, 'And here.');
        $guest->get('/login')->assertSee('Your 3 texts are waiting');
        static::$db->update('threads', ['is_locked' => true], ['id' => $locked]);
        $admin = $this->adminClient();
        $admin->post("/threads/{$gone}/moderate", ['action' => 'delete', 'reason' => 'Off topic'])->assertRedirect();
        static::$db->insert('thread_reply_bans', [
            'thread_id' => $banned, 'user_id' => $jonas->id, 'banned_by_user_id' => 1, 'reason' => '', 'created_at' => $this->clock->timestamp(), 'expires_at' => 0,
        ], idColumn: null);

        $guest->login('Jonas', 'Member-pass-5-x')->assertRedirect('/early-posts');
        self::assertSame(
            ['closed', 'gone', 'permission'],
            static::$db->column('SELECT failure FROM early_posts WHERE user_id = ? ORDER BY id', [$jonas->id]),
        );
        self::assertSame(3, $this->user($jonas->id)->alertsUnread);
        // The page shows each with its reason; reading it is what the alerts were for.
        $page = $guest->get('/early-posts')->assertOk()->assertSee('3 texts were not posted.')
            ->assertSee('Too late for this one.')->assertSee('No new posts were accepted there.')
            ->assertSee('And for that one.')->assertSee('no longer exists, or you cannot see it')
            ->assertSee('And here.')->assertSee('Your account was not allowed to write there.')
            ->assertSee('Copy the text if you still need it.')->assertDontSee('Open in the editor');
        self::assertStringNotContainsString("href=\"/threads/{$gone}\"", $page->body(), 'no link to what they cannot see');
        self::assertSame(0, $this->user($jonas->id)->alertsUnread);
        $alerts = $guest->get('/alerts')->assertSee('Your reply in “Locked meanwhile”, written before you signed in, was not posted.');
        preg_match('~class="alert-item__link" href="([^"]+)"~', $alerts->body(), $link);
        $guest->get($link[1] ?? '')->assertRedirect('/early-posts');

        // Once the thread is open again, the text goes into its editor, below the draft that is there.
        static::$db->update('threads', ['is_locked' => false], ['id' => $locked]);
        $first = (int) $this->scalar('SELECT MIN(id) FROM early_posts');
        $guest->postJson('/api/drafts', ['key' => "thread:{$locked}", 'message' => 'Started on my phone.'])->assertOk();
        $guest->get('/early-posts')->assertSee('Open in the editor');
        $editor = $guest->post("/early-posts/{$first}/edit")->assertRedirect("/threads/{$locked}/locked-meanwhile");
        self::assertStringEndsWith('#reply', $editor->location());
        $guest->follow($editor)->assertSee('Your text is in the editor.')->assertSee("Started on my phone.\n\nToo late for this one.");
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM early_posts'));

        // The others cannot be opened, only copied or deleted; and nobody touches them but their author.
        $second = $first + 1;
        $guest->post("/early-posts/{$second}/edit")->assertRedirect('/early-posts');
        $mira->post("/early-posts/{$second}/edit")->assertStatus(404);
        $mira->post("/early-posts/{$second}/delete")->assertRedirect('/early-posts');
        $this->newClient()->post("/early-posts/{$second}/delete")->assertRedirect('/login');
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM early_posts'));
        $guest->post("/early-posts/{$second}/delete")->assertRedirect('/early-posts');
        $guest->get('/early-posts')->assertSee('The text was deleted.');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM early_posts'));
        $this->newClient()->get('/early-posts')->assertRedirect('/login');
    }

    /**
     * @param array<string, scalar> $settings what changes after the guest has written
     */
    private function failureAfter(\Closure $change, string $message = 'Written in good faith.', array $settings = []): string
    {
        $name = 'Kai' . bin2hex(random_bytes(3));
        $member = $this->createMember($name, 'Member-password-1');
        $thread = $this->startThread($this->adminClient(), 'Thread for ' . $name);
        $guest = $this->newClient();
        $this->write($guest, $thread, $message);
        $change($member->id, $thread);
        $this->settings($settings);
        $guest->login($name, 'Member-password-1');
        return (string) $this->scalar('SELECT failure FROM early_posts WHERE user_id = ?', [$member->id]);
    }

    public function testEveryOtherReasonIsNamedToo(): void
    {
        // The forum no longer lets members reply.
        self::assertSame('permission', $this->failureAfter(fn () => $this->permit(SystemGroup::Registered, Permission::PostReply, PermissionValue::Never)));
        $this->permit(SystemGroup::Registered, Permission::PostReply, PermissionValue::Allow);
        // The forum was closed for new posts.
        self::assertSame('closed', $this->failureAfter(static fn () => static::$db->update('nodes', ['allow_posting' => false], ['id' => self::GENERAL])));
        static::$db->update('nodes', ['allow_posting' => true], ['id' => self::GENERAL]);
        // A member who is banned signs in, but does not post.
        self::assertSame('author', $this->failureAfter(function (int $userId): void {
            static::$db->insert('bans', ['user_id' => $userId, 'banned_by_user_id' => 1, 'reason' => 'Spam', 'created_at' => $this->clock->timestamp(), 'expires_at' => 0], idColumn: null);
            static::$db->update('users', ['is_banned' => true], ['id' => $userId]);
        }));
        // Messages must be shorter now.
        self::assertSame('invalid', $this->failureAfter(static fn () => null, str_repeat('long text ', 150), ['max_message_length' => 1000]));
        $this->settings(['max_message_length' => 50000]);
        // The forum got rules since.
        self::assertSame('rules', $this->failureAfter(fn () => $this->rules('Be kind.', 1)));
    }

    public function testTheRulesAcceptedWithATextCountForTheirVersion(): void
    {
        $jonas = $this->createMember('Jonas', 'Member-pass-5-x');
        $thread = $this->startThread($this->adminClient(), 'Rules first');
        $this->rules('Be kind.', 1);
        $guest = $this->newClient();
        $path = $guest->get("/threads/{$thread}")->location();
        $guest->get($path)->assertSee('Be kind.')->assertSee('name="accept_rules"');
        // Without consent the form comes back where it is on the page, with the text.
        $refused = $guest->post("/threads/{$thread}/reply", ['early' => '1', 'message' => 'Kindly.', 'next' => 'login'], ['Referer' => 'http://localhost' . $path]);
        self::assertSame($path . '#reply', $refused->location());
        $guest->get($path)->assertSee('Please accept the rules of General Discussion')->assertSee('Kindly.');
        $guest->post("/threads/{$thread}/reply", ['early' => '1', 'message' => 'Kindly.', 'next' => 'login', 'accept_rules' => '1'])->assertRedirect('/login');
        $guest->login('Jonas', 'Member-pass-5-x')->assertRedirect('/posts/');
        self::assertSame(1, (int) $this->scalar('SELECT version FROM node_rule_acceptances WHERE user_id = ? AND node_id = ?', [$jonas->id, self::GENERAL]));

        // A new version in between has to be read first.
        $pia = $this->createMember('Pia', 'Member-pass-3-x');
        $other = $this->newClient();
        $other->post("/threads/{$thread}/reply", ['early' => '1', 'message' => 'Old rules.', 'next' => 'login', 'accept_rules' => '1'])->assertRedirect('/login');
        $this->rules('Be kind, and brief.', 2);
        $other->login('Pia', 'Member-pass-3-x')->assertRedirect('/early-posts');
        $other->get('/early-posts')->assertSee('The forum has rules that you have not accepted yet')->assertSee('Open in the editor');
        self::assertNull($this->scalar('SELECT version FROM node_rule_acceptances WHERE user_id = ?', [$pia->id]));
    }

    public function testAPasswordResetDoesNotPublishWhatSomeoneElseMayHaveWritten(): void
    {
        $this->settings(['email_verification' => true]);
        $thread = $this->startThread($this->memberClient('Mira'), 'Whose text?');
        // Someone signs up with an address that is not theirs and writes in its owner's name.
        $stranger = $this->newClient();
        $this->write($stranger, $thread, 'I hate you all.');
        $this->signUp($stranger, 'Lena');
        $this->clock->advance(Duration::fromMinutes(5));
        // Its owner notices, and takes the account over with a reset link.
        $owner = $this->newClient();
        $owner->post('/password/forgot', ['email' => 'lena@example.test'])->assertRedirect();
        $link = $this->mailedLink('lena@example.test', '~/password/reset/[A-Za-z0-9_-]{43}~');
        $owner->post($link, ['password' => 'Fresh-passphrase-42', 'password_confirmation' => 'Fresh-passphrase-42'])->assertRedirect('/early-posts');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM posts WHERE thread_id = ?', [$thread]));
        $owner->get('/early-posts')->assertSee('I hate you all.')->assertSee('Please check that it is really yours.');
        self::assertSame('reset', $this->scalar('SELECT failure FROM early_posts'));

        // A member who proved the address before gets what they wrote just now posted.
        $jonas = $this->newClient();
        $this->createMember('Jonas');
        $jonas->post('/password/forgot', ['email' => 'jonas@example.test'])->assertRedirect();
        $this->write($jonas, $thread, 'Forgot my password, but not this.');
        $link = $this->mailedLink('jonas@example.test', '~/password/reset/[A-Za-z0-9_-]{43}~');
        $jonas->get($link)->assertOk()->assertSee('Forgot my password, but not this.');
        $jonas->post($link, ['password' => 'Fresh-passphrase-42', 'password_confirmation' => 'Fresh-passphrase-42'])->assertRedirect('/posts/');
        self::assertSame('Forgot my password, but not this.', $this->scalar('SELECT message FROM posts WHERE user_id = ?', [$this->userId('Jonas')]));
    }

    public function testTheBoardsDocumentsAreAcceptedFirst(): void
    {
        $this->createMember('Jonas', 'Member-pass-5-x');
        $thread = $this->startThread($this->memberClient('Mira'), 'After the terms');
        $admin = $this->adminClient();
        $admin->post('/admin/legal/terms', ['terms_body' => 'Be kind to each other.', 'require_acceptance' => '1'])->assertRedirect('/admin/legal');
        $guest = $this->newClient();
        $this->write($guest, $thread, 'I accept them gladly.');
        $landed = $guest->login('Jonas', 'Member-pass-5-x')->assertRedirect("/threads/{$thread}");
        $accept = $guest->get($landed->location())->assertRedirect('/legal/accept')->location();
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM posts WHERE thread_id = ?', [$thread]));
        $html = $guest->get($accept)->assertOk()->assertSee('What you wrote appears as soon as you have accepted the current terms.')->body();
        preg_match('/name="legal_version\[terms\]" value="(\d+)"/', $html, $version);
        $guest->post('/legal/accept', ['accept' => '1', 'legal_version' => ['terms' => $version[1] ?? ''], 'return' => "/threads/{$thread}"])->assertRedirect('/posts/');
        self::assertSame('I accept them gladly.', $this->scalar('SELECT message FROM posts WHERE user_id = ?', [$this->userId('Jonas')]));
        $this->assertNothingKept();
    }

    public function testTheSecondStepOfASignInKeepsTheText(): void
    {
        $jonas = $this->memberClient('Jonas');
        preg_match('/class="secret-code">([A-Z2-7 ]+)</', $jonas->get('/account/two-factor')->body(), $m);
        $secret = str_replace(' ', '', $m[1] ?? '');
        $totp = new Totp();
        $jonas->post('/account/two-factor', ['action' => 'enable', 'code' => $totp->code($secret, Totp::step($this->clock->timestamp()))])->assertRedirect('/account/two-factor');
        $thread = $this->startThread($this->memberClient('Mira'), 'Two steps');
        $guest = $this->newClient();
        $this->write($guest, $thread, 'Only after the code.');
        $guest->login('Jonas', 'Member-pass-5-x')->assertRedirect('/login/two-factor');
        $guest->get('/login/two-factor')->assertOk()->assertDontSee('data-early-waiting');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM posts WHERE thread_id = ?', [$thread]));
        $this->clock->advance(Duration::fromSeconds(60));
        $guest->post('/login/two-factor', ['code' => $totp->code($secret, Totp::step($this->clock->timestamp()))])->assertRedirect('/posts/');
        self::assertSame($this->userId('Jonas'), (int) $this->scalar('SELECT user_id FROM posts WHERE thread_id = ? AND position = 1', [$thread]));
    }

    public function testWhatMembersSendAfterTheirSessionEndedIsNotLost(): void
    {
        $this->settings(['registration_mode' => 'closed', 'filtered_words' => 'blockchain', 'filtered_words_action' => 'reject']);
        $this->createMember('Jonas', 'Member-pass-5-x');
        $thread = $this->startThread($this->memberClient('Mira'), 'Took me a while');
        // No reply box for guests where nobody can sign up…
        $browser = $this->newClient();
        $browser->follow($browser->get("/threads/{$thread}"))->assertDontSee('data-early-reply')->assertSee('Log in');
        $browser->get('/forums/' . self::GENERAL . '/post-thread')->assertRedirect('/login');
        // …but a member's own form, open since before the session ended, still gets through.
        $answer = $browser->postJson("/threads/{$thread}/reply", ['message' => 'A long answer I spent an hour on.', 'attachment_key' => 'abc-123'])->assertOk()->json();
        self::assertSame(['redirect' => '/login'], $answer);
        $browser->get('/login')->assertSee('A long answer I spent an hour on.')->assertDontSee('href="/threads/' . $thread . '#reply"');
        $browser->login('Jonas', 'Member-pass-5-x')->assertRedirect('/posts/');
        self::assertSame('A long answer I spent an hour on.', $this->scalar('SELECT message FROM posts WHERE user_id = ?', [$this->userId('Jonas')]));

        // The browser's draft of the same text goes; another one stays.
        $browser->post('/logout');
        static::$db->insert('drafts', ['user_id' => $this->userId('Jonas'), 'draft_key' => 'node:' . self::GENERAL, 'message' => 'A thread, typed', 'extra' => '{}', 'updated_at' => $this->clock->timestamp()], idColumn: null);
        $this->clock->advance(Duration::fromMinutes(1));
        $browser->post('/forums/' . self::GENERAL . '/post-thread', ['title' => 'Without JavaScript', 'message' => 'A thread, typed with care.'])->assertRedirect('/login');
        $browser->login('Jonas', 'Member-pass-5-x')->assertRedirect('/posts/');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM drafts WHERE user_id = ?', [$this->userId('Jonas')]));

        // What the word filter refuses is kept for them to change, not thrown away.
        $browser->post('/logout');
        $this->clock->advance(Duration::fromMinutes(1));
        $browser->postJson("/threads/{$thread}/reply", ['message' => 'Put it on the blockchain, all of it.'])->assertOk();
        $browser->login('Jonas', 'Member-pass-5-x')->assertRedirect('/early-posts');
        $browser->get('/early-posts')->assertSee('Something in it is not accepted')->assertSee('Put it on the blockchain, all of it.');

        // A poll or a time to publish cannot be kept: those go on as before.
        $browser->post('/logout');
        foreach ([['poll_question' => 'Yes?', 'poll_options' => ['Yes', 'No']], ['publish_at' => '2027-01-01T10:00'], ['reply_to' => '1']] as $extra) {
            $browser->post('/forums/' . self::GENERAL . '/post-thread', ['title' => 'With extras', 'message' => 'For members.', ...$extra])->assertRedirect('/login');
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM early_posts WHERE user_id = 0'));
    }

    public function testNothingIsOfferedOrKeptWhereANewMemberCouldNotWrite(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Open for all');
        $form = '/forums/' . self::GENERAL . '/post-thread';
        $refused = function (int $threadId, string $why) use ($form): void {
            $guest = $this->newClient();
            $page = $guest->get("/threads/{$threadId}");
            if ($page->status() !== 404) {
                $guest->follow($page)->assertDontSee('data-early-reply');
            }
            $guest->post("/threads/{$threadId}/reply", ['early' => '1', 'message' => 'Not here.', 'next' => 'register'])->assertRedirect('/login');
            self::assertSame(['login', 'code', 'error'], array_values(array_intersect(['login', 'code', 'error'], array_keys(
                $this->newClient()->postJson("/threads/{$threadId}/reply", ['early' => '1', 'message' => 'Not here.'])->assertStatus(401)->json(),
            ))), $why);
            $this->assertNothingKept($why);
        };

        // Switched off by the administrators: guests are asked to log in, as before.
        $this->settings(['write_first' => false]);
        $refused($thread, 'switched off');
        $this->newClient()->get($form)->assertRedirect('/login');
        $this->settings(['write_first' => true]);

        static::$db->update('threads', ['is_locked' => true], ['id' => $thread]);
        $refused($thread, 'a locked thread');
        static::$db->update('threads', ['is_locked' => false], ['id' => $thread]);

        static::$db->update('nodes', ['allow_posting' => false], ['id' => self::GENERAL]);
        $refused($thread, 'a forum that takes no posts');
        $this->newClient()->get($form)->assertRedirect('/login');
        static::$db->update('nodes', ['allow_posting' => true], ['id' => self::GENERAL]);

        $this->permit(SystemGroup::Registered, Permission::PostReply, null);
        $refused($thread, 'members may not reply');
        $this->permit(SystemGroup::Registered, Permission::PostReply, PermissionValue::Allow);

        // A thread guests may not see answers exactly like one that does not exist.
        $this->permit(SystemGroup::Guest, Permission::ViewThreads, PermissionValue::Never);
        $refused($thread, 'a hidden thread');
        $refused(999_999, 'no thread at all');
        $hidden = $this->newClient()->postJson("/threads/{$thread}/reply", ['early' => '1', 'message' => 'Hm.'])->json();
        $missing = $this->newClient()->postJson('/threads/999999/reply', ['early' => '1', 'message' => 'Hm.'])->json();
        self::assertSame($missing, $hidden);
    }

    public function testWhereOnlyTheInvitedJoinOnlyTheyWriteFirst(): void
    {
        $this->settings(['registration_mode' => 'invite']);
        $thread = $this->startThread($this->memberClient('Mira'), 'By invitation');
        $guest = $this->newClient();
        $guest->follow($guest->get("/threads/{$thread}"))->assertDontSee('data-early-reply');
        $admin = $this->adminClient();
        $this->confirmAgain($admin);
        $admin->post('/admin/invitations', ['title' => 'Spring course', 'note' => '', 'people' => '10', 'days' => '30', 'group_id' => '0'])->assertRedirect('/admin/invitations');
        preg_match('~/invite/[A-Za-z0-9_-]+~', $admin->get('/admin/invitations')->body(), $link);
        $guest->get($link[0] ?? '')->assertRedirect('/register');
        $guest->follow($guest->get("/threads/{$thread}"))->assertSee('data-early-reply');
        $this->write($guest, $thread, 'Glad to be here.');
        $this->signUp($guest, 'Lena')->assertRedirect('/posts/');
    }

    public function testMistakesAreShownAtOnceWithTheTextStillThere(): void
    {
        $this->settings(['filtered_words' => 'blockchain', 'filtered_words_action' => 'reject', 'max_message_length' => 1000]);
        $thread = $this->startThread($this->memberClient('Mira'), 'Mistakes');
        $guest = $this->newClient();
        $path = $guest->get("/threads/{$thread}")->location();
        $back = ['Referer' => 'http://localhost' . $path];
        foreach (['' => 'This field is required.', 'My blockchain is great' => 'contains “blockchain”', str_repeat('word ', 300) => 'Please use at most 1,000 characters.'] as $message => $error) {
            $answer = $guest->post("/threads/{$thread}/reply", ['early' => '1', 'message' => $message, 'next' => 'register'], $back);
            self::assertSame($path . '#reply', $answer->location());
            $guest->get($path)->assertSee('id="message-error"')->assertSee($error)->assertSee(trim(substr($message, 0, 20)));
        }
        // All mistakes in a thread at once.
        $form = '/forums/' . self::GENERAL . '/post-thread';
        $errors = $guest->postJson($form, ['early' => '1', 'title' => '', 'message' => '', 'prefix_id' => '999'])->assertStatus(422)->json()['errors'];
        self::assertSame(['title', 'message', 'prefix_id'], array_keys($errors));
        // Only a program fills in the field nobody sees.
        $guest->postJson("/threads/{$thread}/reply", ['early' => '1', 'message' => 'Buy my pills', 'website' => 'https://spam.example'])->assertStatus(422);
        $this->assertNothingKept();
    }

    public function testAGuestKeepsAFewTextsAndANetworkAFewAnHour(): void
    {
        $mira = $this->memberClient('Mira');
        $threads = [];
        for ($i = 1; $i <= 6; $i++) {
            $threads[] = $this->startThread($mira, "Thread number {$i}");
        }
        $guest = $this->newClient();
        foreach (array_slice($threads, 0, 5) as $thread) {
            $this->write($guest, $thread, "Text for {$thread}");
        }
        $sixth = $guest->postJson("/threads/{$threads[5]}/reply", ['early' => '1', 'message' => 'One too many'])->assertStatus(422)->json();
        self::assertStringContainsString('You already have 5 texts waiting.', $sixth['errors']['message']);
        $guest->get('/login')->assertSee('Your 5 texts are waiting')->assertSee('They appear under your name');

        // Discarding one makes room; nobody else can discard it.
        $id = (int) $this->scalar('SELECT MIN(id) FROM early_posts');
        $this->newClient()->post("/early-posts/{$id}/delete")->assertRedirect('/login');
        self::assertSame(5, (int) $this->scalar('SELECT COUNT(*) FROM early_posts'));
        $guest->post("/early-posts/{$id}/delete", ['return' => '//evil.example/'])->assertRedirect('/login');
        self::assertSame(4, (int) $this->scalar('SELECT COUNT(*) FROM early_posts'));
        $guest->post('/early-posts/' . ($id + 1) . '/delete', ['return' => '/register'])->assertRedirect('/register');
        $guest->get('/register')->assertSee('Your 3 texts are waiting')->assertSee('The text was deleted.');
        $this->write($guest, $threads[5], 'Now there is room');

        // Six are taken in; fourteen more within the hour, from whichever browser.
        for ($i = 0; $i < 14; $i++) {
            $this->write($this->newClient(), $threads[0], "Somebody else, {$i}");
        }
        $refused = $this->newClient()->postJson("/threads/{$threads[0]}/reply", ['early' => '1', 'message' => 'The twenty-first'])->assertStatus(422)->json();
        self::assertStringContainsString('cannot keep your text at the moment', $refused['errors']['message']);
        $this->clock->advance(Duration::fromMinutes(61));
        $this->write($this->newClient(), $threads[0], 'An hour later');
    }

    public function testWithoutAChoiceTheBoardGuessesWhetherTheyHaveAnAccount(): void
    {
        $thread = $this->startThread($this->memberClient('Mira'), 'Sent with the keyboard');
        // A browser no account was used with goes on to signing up.
        $this->newClient()->post("/threads/{$thread}/reply", ['early' => '1', 'message' => 'Hello'])->assertRedirect('/register');
        // One that a member used before goes on to logging in.
        $known = $this->memberClient('Jonas');
        $known->post('/logout')->assertRedirect();
        $known->post("/threads/{$thread}/reply", ['early' => '1', 'message' => 'Hello'])->assertRedirect('/login');
    }

    public function testGuestsPreviewWithoutImagesFromElsewhere(): void
    {
        $guest = $this->newClient();
        $html = $guest->postJson('/api/preview', ['message' => "**Bold** ![cat](https://images.example/cat.png) @Admin"])->assertOk()->json()['html'];
        self::assertStringContainsString('<strong>Bold</strong>', $html);
        self::assertStringNotContainsString('<img', $html, 'the board fetches no picture for someone it does not know');
        self::assertSame('', $guest->postJson('/api/preview', ['message' => '  '])->assertOk()->json()['html']);
        for ($i = 0; $i < 28; $i++) {
            $this->newClient()->postJson('/api/preview', ['message' => "Text {$i}"])->assertOk();
        }
        $this->newClient()->postJson('/api/preview', ['message' => 'One more'])->assertStatus(429);
        $this->settings(['write_first' => false]);
        $this->newClient()->postJson('/api/preview', ['message' => 'Hello'])->assertStatus(401);
    }

    public function testTextsAreDeletedWhenNobodyComesForThem(): void
    {
        $thread = $this->startThread($this->memberClient('Mira'), 'Forgotten');
        $jonas = $this->createMember('Jonas', 'Member-pass-5-x');
        $guest = $this->newClient();
        $this->write($guest, $thread, 'I will be right back.');
        // The guest's session lasts as long as the text: the next morning it is still theirs.
        $this->clock->advance(Duration::fromHours(23));
        $guest->get('/login')->assertSee('I will be right back.');
        self::assertSame(0, $this->prune());
        $this->clock->advance(Duration::fromMinutes(61));
        // A day later nobody gets it any more, even before the clean-up runs.
        $guest->get('/login')->assertDontSee('I will be right back.');
        $guest->login('Jonas', 'Member-pass-5-x')->assertRedirect("/threads/{$thread}");
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM posts WHERE thread_id = ?', [$thread]));
        self::assertSame(1, $this->prune());

        // One that failed stays for thirty days.
        $other = $this->newClient();
        $this->write($other, $thread, 'Kept for a month.');
        static::$db->update('threads', ['is_locked' => true], ['id' => $thread]);
        $other->login('Jonas', 'Member-pass-5-x')->assertRedirect('/early-posts');
        $this->clock->advance(Duration::fromHours(29 * 24));
        self::assertSame(0, $this->prune());
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM early_posts WHERE user_id = ?', [$jonas->id]));
        $this->clock->advance(Duration::fromHours(2 * 24));
        self::assertSame(1, $this->prune());
    }

    public function testTheTextBelongsToItsAuthorsData(): void
    {
        $thread = $this->startThread($this->memberClient('Mira'), 'My data');
        $jonas = $this->createMember('Jonas', 'Member-pass-5-x');
        $guest = $this->newClient();
        $this->write($guest, $thread, 'Mine, although it was never posted.');
        static::$db->update('threads', ['is_locked' => true], ['id' => $thread]);
        $guest->login('Jonas', 'Member-pass-5-x')->assertRedirect('/early-posts');

        $file = $this->app()->container->get(DataExporter::class)->export($jonas);
        try {
            $zip = new ZipArchive();
            self::assertTrue($zip->open($file));
            $texts = json_decode((string) $zip->getFromName('early_posts.json'), true, 32, JSON_THROW_ON_ERROR);
            $zip->close();
        } finally {
            unlink($file);
        }
        self::assertIsArray($texts);
        self::assertSame([['reply_to_thread_id' => $thread, 'title' => 'My data', 'message' => 'Mine, although it was never posted.', 'failed' => 'closed']], array_map(
            static fn (array $text): array => array_intersect_key($text, ['reply_to_thread_id' => 1, 'title' => 1, 'message' => 1, 'failed' => 1]),
            $texts,
        ));

        // Addresses go when the board's period is over, the text with the account.
        self::assertSame('127.0.0.1', $this->scalar('SELECT ip FROM early_posts'));
        $this->settings(['ip_retention_days' => 7]);
        $this->clock->advance(Duration::fromHours(8 * 24));
        $this->app()->container->get(IpRetention::class)->prune();
        self::assertSame('', $this->scalar('SELECT ip FROM early_posts'));
        $this->app()->container->get(AccountEraser::class)->erase($jonas);
        $this->assertNothingKept();
    }

    public function testAnAdministratorSwitchesItOff(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/settings?group=registration')->assertOk()->assertSee('name="write_first"')->assertSee('Write first, register after');
        self::assertTrue($this->app()->container->get(Settings::class)->bool(Setting::WriteFirst), 'on unless switched off');
        self::assertFalse(AlertType::EarlyPostFailed->isOptional());
    }

    private function write(TestClient $guest, int $thread, string $message): TestResponse
    {
        return $guest->post("/threads/{$thread}/reply", ['early' => '1', 'message' => $message, 'next' => 'login'])->assertRedirect('/login');
    }

    private function signUp(TestClient $guest, string $name): TestResponse
    {
        $page = $guest->get('/register')->assertOk();
        $this->clock->advance(Duration::fromSeconds(10));
        return $guest->post('/register', [
            ...$this->registrationFields($page),
            'username' => $name,
            'email' => strtolower($name) . '@example.test',
            'password' => 'A-good-passphrase-7',
            'password_confirmation' => 'A-good-passphrase-7',
            'website' => '',
        ], ['Referer' => 'http://localhost/register']);
    }

    private function permit(SystemGroup $group, Permission $permission, ?PermissionValue $value): void
    {
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries($group->value, 0, [...$permissions->entries($group->value), $permission->value => $value]);
        $permissions->rebuildAll();
    }

    private function rules(string $rules, int $version): void
    {
        static::$db->update('nodes', ['rules' => $rules, 'rules_html' => "<p>{$rules}</p>", 'rules_ack' => true, 'rules_version' => $version], ['id' => self::GENERAL]);
    }

    /**
     * @param array<string, scalar> $values
     */
    private function settings(array $values): void
    {
        $this->app()->container->get(Settings::class)->save($values);
    }

    private function prune(): int
    {
        $before = (int) $this->scalar('SELECT COUNT(*) FROM early_posts');
        $this->app()->container->get(BackgroundTasks::class)->run('early_posts', RunBy::Hand);
        return $before - (int) $this->scalar('SELECT COUNT(*) FROM early_posts');
    }

    private function assertNothingKept(string $message = ''): void
    {
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM early_posts'), $message);
    }

    private function mailTo(string $address): string
    {
        $this->app()->container->get(JobRunner::class)->run(100, 5.0);
        foreach (array_reverse($this->mail->messages) as $message) {
            if ($message->to === $address) {
                return $message->html;
            }
        }
        self::fail('No e-mail went to ' . $address);
    }

    /** The path of the latest link of this form that went to an address. */
    private function mailedLink(string $address, string $pattern): string
    {
        $this->app()->container->get(JobRunner::class)->run(100, 5.0);
        foreach (array_reverse($this->mail->messages) as $message) {
            if ($message->to === $address && preg_match($pattern, $message->html, $link) === 1) {
                return $link[0];
            }
        }
        self::fail('No such link went to ' . $address);
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
