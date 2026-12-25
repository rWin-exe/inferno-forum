<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Http\UploadedFile;
use Inferno\Kernel\Application;
use Inferno\Permission\PermissionService;
use Inferno\Privacy\AccountEraser;
use Inferno\Profile\ProfileFieldService;
use Inferno\Storage\Stores;
use Inferno\Tests\Support\MemoryStore;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;
use Override;

/**
 * Reporting a member for their name, avatar, signature or profile, and
 * moderators tidying up what does not belong in a profile.
 */
final class MemberReportTest extends ForumTestCase
{
    private MemoryStore $avatars;

    /** @var list<string> upload files this test wrote */
    private array $temporary = [];

    #[Override]
    protected function setUp(): void
    {
        $this->avatars = new MemoryStore();
        parent::setUp();
    }

    #[Override]
    protected function tearDown(): void
    {
        // Only the upload files this test wrote itself.
        array_map(unlink(...), array_filter($this->temporary, is_file(...)));
        parent::tearDown();
    }

    #[Override]
    protected function prepare(Application $app): Application
    {
        // Avatars stay in memory, away from the board's own data directory.
        $app->container->instance(Stores::class, new Stores(new MemoryStore(), $this->avatars, new MemoryStore()));
        return $app;
    }

    public function testMembersReportWhatIsWrongWithAProfile(): void
    {
        $mira = $this->memberClient('Mira');
        $miraId = $this->userId('Mira');
        static::$db->update('users', ['signature' => 'Cheap pills at pills.example', 'signature_html' => '<p>Cheap pills at pills.example</p>', 'location' => 'Spamtown', 'about' => 'Buy now'], ['id' => $miraId]);
        $jonas = $this->memberClient('Jonas');
        $profile = "/members/{$miraId}/mira";
        $form = "/members/{$miraId}/report";

        $jonas->get($profile)->assertOk()->assertSee('data-report-member')->assertSee('href="' . $form . '"');
        $mira->get($profile)->assertOk()->assertDontSee('data-report-member');
        $this->newClient()->get($profile)->assertOk()->assertDontSee('data-report-member');

        $page = $jonas->get($form)->assertOk()->assertSee('Report member')->assertSee('Tell the moderators what is wrong with Mira’s profile.');
        foreach (['name', 'signature', 'profile', 'other'] as $subject) {
            $page->assertSee('name="subject" value="' . $subject . '"');
        }
        // Mira has no avatar to report.
        $page->assertDontSee('value="avatar"');

        $back = ['Referer' => "http://localhost{$form}"];
        $jonas->post($form, ['subject' => 'avatar', 'reason' => 'The avatar is rude'], $back)->assertRedirect($form);
        $jonas->post($form, ['subject' => 'signature', 'reason' => 'Bad'], $back)->assertRedirect($form);
        $jonas->post($form, ['reason' => 'No subject given'], $back)->assertRedirect($form);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM reports'));

        $sent = $jonas->post($form, ['subject' => 'signature', 'reason' => 'Spam links in the signature'])->assertRedirect($profile);
        $jonas->follow($sent)->assertSee('Thank you. The moderators have been notified.');
        $report = $this->row("SELECT * FROM reports WHERE content_type = 'user'");
        self::assertNotNull($report);
        self::assertSame(
            [$miraId, $miraId, 'Mira', 'Mira', 0, 'open', 1],
            [(int) $report['content_id'], (int) $report['content_user_id'], $report['content_username'], $report['content_title'], (int) $report['node_id'], $report['state'], (int) $report['report_count']],
        );
        $comment = $this->row('SELECT * FROM report_comments WHERE report_id = ?', [$report['id']]);
        self::assertNotNull($comment);
        self::assertSame(
            ['signature', ['signature' => 'Cheap pills at pills.example'], 'Spam links in the signature', $this->userId('Jonas')],
            [$comment['subject'], json_decode((string) $comment['snapshot'], true), $comment['message'], (int) $comment['user_id']],
        );

        // More reports about the same member join the open report, each with what it was about.
        $this->memberClient('Lena')->post($form, ['subject' => 'profile', 'reason' => 'The about text is an advert'])->assertRedirect($profile);
        $this->memberClient('Olga')->post($form, ['subject' => 'name', 'reason' => 'The name pretends to be staff'])->assertRedirect($profile);
        $this->memberClient('Pia')->post($form, ['subject' => 'other', 'reason' => 'Sends everyone adverts'])->assertRedirect($profile);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM reports WHERE content_type = 'user'"));
        self::assertSame(4, (int) $this->scalar('SELECT report_count FROM reports WHERE id = ?', [$report['id']]));
        self::assertSame(
            [
                ['signature', ['signature' => 'Cheap pills at pills.example']],
                ['profile', ['location' => 'Spamtown', 'about' => 'Buy now']],
                ['name', ['username' => 'Mira']],
                ['other', null],
            ],
            array_map(static fn (array $row): array => [$row['subject'], $row['snapshot'] === null ? null : json_decode((string) $row['snapshot'], true)], static::$db->select('SELECT subject, snapshot FROM report_comments WHERE report_id = ? ORDER BY id', [$report['id']])),
        );

        // Reports about posts have no subject; they keep the post's text as it was.
        $thread = $this->startThread($mira, 'Pills for sale');
        $post = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$thread]);
        $jonas->post("/posts/{$post}/report", ['reason' => 'An advert'])->assertRedirect();
        self::assertSame(['', '{"message":"First post body"}'], array_values($this->row("SELECT c.subject, c.snapshot FROM report_comments c JOIN reports r ON r.id = c.report_id WHERE r.content_type = 'post'") ?? []));
    }

    public function testModeratorsSeeTheReportedProfileAndTidyItUp(): void
    {
        $mira = $this->memberClient('Mira');
        $miraId = $this->userId('Mira');
        $mira->post('/account/avatar', [], [], ['avatar' => $this->file($this->png([220, 90, 40]))])->assertRedirect();
        self::assertSame(1, (int) $this->scalar('SELECT avatar_version FROM users WHERE id = ?', [$miraId]));
        static::$db->update('users', [
            'signature' => 'Visit pills.example', 'signature_html' => '<p>Visit pills.example</p>', 'about' => 'Cheap pills every day',
            'location' => 'Pill hill', 'website' => 'https://pills.example', 'custom_title' => 'Pill seller',
        ], ['id' => $miraId]);
        $jonas = $this->memberClient('Jonas');
        $jonas->post("/members/{$miraId}/report", ['subject' => 'avatar', 'reason' => 'The avatar is an advert'])->assertRedirect();
        $jonas->post("/members/{$miraId}/report", ['subject' => 'signature', 'reason' => 'The signature is an advert'])->assertRedirect();
        $report = (int) $this->scalar("SELECT id FROM reports WHERE content_type = 'user'");
        $page = "/mod/reports/{$report}";

        $moder = $this->moderator('Moder');
        $moder->get('/mod/reports')->assertOk()->assertSee('Member: Mira');
        $view = $moder->get($page)->assertOk()->assertSee('Member: Mira')->assertSee('data-reported-member')
            ->assertSee('<a class="btn" href="/members/' . $miraId . '/mira">')->assertSee('View profile')->assertDontSee('View in thread')
            ->assertSee('Pill seller')->assertSee('Pill hill')->assertSee('https://pills.example')->assertSee('Cheap pills every day')->assertSee('<p>Visit pills.example</p>')
            ->assertSee('data-report-subject>Avatar<')->assertSee('data-report-subject>Signature<')
            ->assertSee('The avatar is still the one that was reported.')->assertSee('Unchanged since the report.');
        self::assertSame(6, substr_count($view->body(), 'name="part"'));
        self::assertStringNotContainsString('href="https://pills.example"', $view->body(), 'The reported website is shown, not linked.');

        // Replacing the avatar shows: even when removing it first starts its version number again.
        $mira->post('/account/avatar', ['delete' => '1'])->assertRedirect();
        $moder->get($page)->assertSee('The avatar has changed since this report.');
        $mira->post('/account/avatar', [], [], ['avatar' => $this->file($this->png([30, 160, 90]))])->assertRedirect();
        self::assertSame(1, (int) $this->scalar('SELECT avatar_version FROM users WHERE id = ?', [$miraId]));
        $moder->get($page)->assertSee('The avatar has changed since this report.')->assertDontSee('The avatar is still the one that was reported.');

        $moder->post("/mod/members/{$miraId}/profile", ['part' => 'signature', 'return' => $page])->assertRedirect($page);
        $after = $moder->get($page)->assertSee('Removed from Mira’s profile: Signature.')->assertDontSee('<p>Visit pills.example</p>');
        // What was reported is still there to see.
        $after->assertSee('<span class="report-snapshot__text" dir="auto">Visit pills.example</span>');
        self::assertSame(['', ''], array_values($this->row('SELECT signature, signature_html FROM users WHERE id = ?', [$miraId]) ?? []));
        $log = $this->row("SELECT * FROM moderation_log WHERE action = 'member_profile_cleanup'");
        self::assertNotNull($log);
        self::assertSame(['Moder', 'user', $miraId, 'Mira', $miraId, '{"part":"signature"}'], [$log['username'], $log['content_type'], (int) $log['content_id'], $log['content_title'], (int) $log['content_user_id'], $log['details']]);
        $alert = $this->row("SELECT * FROM alerts WHERE alert_type = 'profile_cleaned'");
        self::assertNotNull($alert);
        self::assertSame([$miraId, $this->userId('Moder'), 'user', $miraId], [(int) $alert['user_id'], (int) $alert['actor_id'], $alert['content_type'], (int) $alert['content_id']]);
        $mira->get('/alerts')->assertSee('Moder removed your signature from your profile.');
        $this->adminClient()->get('/mod/log')->assertSee('Tidied up member profile')->assertSee('Removed: Signature');

        foreach (['avatar', 'about', 'custom_title', 'location', 'website'] as $part) {
            $moder->post("/mod/members/{$miraId}/profile", ['part' => $part, 'return' => $page])->assertRedirect($page);
        }
        self::assertSame([0, '', '', '', ''], array_values(array_map(static fn (mixed $value): mixed => is_numeric($value) ? (int) $value : $value, $this->row('SELECT avatar_version, about, custom_title, location, website FROM users WHERE id = ?', [$miraId]) ?? [])));
        self::assertSame([], $this->avatars->files, 'The avatar files are gone.');
        $moder->get($page)->assertSee('There is nothing in this profile to remove.')->assertDontSee('name="part"');
        self::assertSame(6, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'profile_cleaned'"));
        $mira->get('/alerts')->assertSee('Moder removed your avatar from your profile.')->assertSee('Moder removed the text about you from your profile.')->assertSee('Moder removed your website from your profile.');

        // Nothing left to remove, or a part that cannot be removed.
        $moder->post("/mod/members/{$miraId}/profile", ['part' => 'about', 'return' => $page])->assertRedirect($page);
        $moder->get($page)->assertSee('There is nothing in this profile to remove.');
        self::assertSame(6, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'member_profile_cleanup'"));
        $moder->post("/mod/members/{$miraId}/profile", ['part' => 'email'])->assertStatus(404);
        $moder->post('/mod/members/9999/profile', ['part' => 'about'])->assertStatus(404);

        // In German.
        static::$db->update('users', ['locale' => 'de'], ['id' => $miraId]);
        $mira->get('/alerts')->assertSee('Moder hat deine Signatur aus deinem Profil entfernt.');
        static::$db->update('users', ['locale' => 'de'], ['id' => $this->userId('Moder')]);
        $moder->get($page)->assertSee('Mitglied: Mira')->assertSee('In diesem Profil gibt es nichts zu entfernen.');
    }

    public function testOnlyThoseAllowedMayReportOrTidyUp(): void
    {
        $miraId = $this->createMember('Mira')->id;
        static::$db->update('users', ['signature' => 'Hello', 'signature_html' => '<p>Hello</p>'], ['id' => $miraId]);
        $form = "/members/{$miraId}/report";
        $this->newClient()->get($form)->assertRedirect();
        $this->newClient()->post($form, ['subject' => 'name', 'reason' => 'A guest trying'])->assertRedirect();

        $jonas = $this->memberClient('Jonas');
        $jonasId = $this->userId('Jonas');
        $jonas->get("/members/{$jonasId}/report")->assertStatus(403);
        $jonas->post("/members/{$jonasId}/report", ['subject' => 'name', 'reason' => 'Reporting myself'])->assertStatus(403);
        $jonas->get('/members/9999/report')->assertStatus(404);
        static::$db->update('users', ['state' => 'disabled'], ['id' => $miraId]);
        $jonas->get($form)->assertStatus(404);
        static::$db->update('users', ['state' => 'valid'], ['id' => $miraId]);

        // Ten reports an hour, as for posts.
        for ($i = 1; $i <= 10; $i++) {
            $jonas->post($form, ['subject' => 'other', 'reason' => "Report number {$i}"])->assertRedirect();
        }
        $jonas->post($form, ['subject' => 'other', 'reason' => 'One report too many'])->assertStatus(429);

        // Members who may not report are not offered it.
        $lena = $this->memberClient('Lena');
        static::$db->execute("DELETE FROM permission_entries WHERE permission = 'general.report'");
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $lena->get("/members/{$miraId}/mira")->assertOk()->assertDontSee('data-report-member');
        $lena->get($form)->assertStatus(403);

        // Tidying up profiles takes its own right.
        $jonas->post("/mod/members/{$miraId}/profile", ['part' => 'signature'])->assertStatus(403);
        $handler = $this->withGroupRight('Handler', 'moderation.reports');
        $report = (int) $this->scalar("SELECT id FROM reports WHERE content_type = 'user'");
        $handler->get("/mod/reports/{$report}")->assertOk()->assertSee('data-reported-member')->assertSee('<p>Hello</p>')->assertDontSee('name="part"');
        $handler->post("/mod/members/{$miraId}/profile", ['part' => 'signature'])->assertStatus(403);
        self::assertSame('Hello', $this->scalar('SELECT signature FROM users WHERE id = ?', [$miraId]));

        // A team member's profile is for administrators; moderators may tidy up their own.
        $moder = $this->moderator('Moder');
        $moderId = $this->userId('Moder');
        static::$db->update('users', ['signature' => 'Admin says hi', 'signature_html' => '<p>Admin says hi</p>'], ['id' => 1]);
        static::$db->update('users', ['location' => 'Moderator island'], ['id' => $moderId]);
        $moder->post('/mod/members/1/profile', ['part' => 'signature'])->assertStatus(403)->assertSee('Only administrators can tidy up the profile of a team member.');
        self::assertSame('Admin says hi', $this->scalar('SELECT signature FROM users WHERE id = 1'));
        $moder->post("/mod/members/{$moderId}/profile", ['part' => 'location'])->assertRedirect();
        self::assertSame('', $this->scalar('SELECT location FROM users WHERE id = ?', [$moderId]));
        static::$db->update('users', ['location' => 'Moderator island'], ['id' => $moderId]);
        $this->adminClient()->post("/mod/members/{$moderId}/profile", ['part' => 'location'])->assertRedirect();
        self::assertSame('', $this->scalar('SELECT location FROM users WHERE id = ?', [$moderId]));

        // The case file offers the same, while there is something to remove.
        $moder->get("/mod/members/{$miraId}")->assertOk()->assertSee('id="profile"')->assertSee('name="part" value="signature"')->assertSee('value="/mod/members/' . $miraId . '#profile"');
        $moder->post("/mod/members/{$miraId}/profile", ['part' => 'signature', 'return' => "/mod/members/{$miraId}#profile"])->assertRedirect("/mod/members/{$miraId}#profile");
        $moder->get("/mod/members/{$miraId}")->assertOk()->assertDontSee('id="profile"');
        $moder->post("/mod/members/{$miraId}/profile", ['part' => 'about', 'return' => 'https://elsewhere.example/'])->assertRedirect("/members/{$miraId}/mira");
    }

    public function testCustomProfileFieldsAreReportedAndTidiedUpToo(): void
    {
        $fields = $this->app()->container->get(ProfileFieldService::class);
        $field = static fn (string $title, string $audience): array => ['title' => $title, 'description' => '', 'type' => 'text', 'choices' => '', 'maxLength' => 100, 'isRequired' => false, 'audience' => $audience, 'showInPosts' => false, 'displayOrder' => 10];
        $hobbies = $fields->save(null, $field('Hobbies', 'everyone'));
        $phone = $fields->save(null, $field('Phone', 'staff'));
        $miraId = $this->createMember('Mira')->id;
        $fields->store($miraId, [$hobbies => 'Selling pills', $phone => '555-0100']);
        $jonas = $this->memberClient('Jonas');
        $form = "/members/{$miraId}/report";

        // Mira's profile is only her fields; Jonas cannot see the one for staff, and the report keeps only what he could.
        $jonas->get($form)->assertOk()->assertSee('value="profile"')->assertSee('other profile fields');
        $jonas->post($form, ['subject' => 'profile', 'reason' => 'Her hobby is an advert'])->assertRedirect();
        $report = (int) $this->scalar("SELECT id FROM reports WHERE content_type = 'user'");
        self::assertSame(['field_' . $hobbies => 'Selling pills'], json_decode((string) $this->scalar('SELECT snapshot FROM report_comments WHERE report_id = ?', [$report]), true));

        $moder = $this->moderator('Moder');
        $page = "/mod/reports/{$report}";
        $view = $moder->get($page)->assertOk()->assertSee('<dt>Hobbies</dt>')->assertSee('<dt>Phone</dt>')->assertSee('555-0100')
            ->assertSee('name="part" value="field_' . $hobbies . '"')->assertSee('name="part" value="field_' . $phone . '"')->assertSee('Unchanged since the report.');
        self::assertSame(2, substr_count($view->body(), 'data-reported-field'));

        $moder->post("/mod/members/{$miraId}/profile", ['part' => 'field_' . $hobbies, 'return' => $page])->assertRedirect($page);
        $moder->get($page)->assertSee('Removed from Mira’s profile: Hobbies.')->assertDontSee('name="part" value="field_' . $hobbies . '"')
            ->assertSee('<span class="report-snapshot__text" dir="auto">Selling pills</span>')->assertDontSee('Unchanged since the report.');
        self::assertSame([$phone => '555-0100'], $fields->valuesOf($miraId));
        self::assertSame('{"profile_field":"Hobbies"}', $this->scalar("SELECT details FROM moderation_log WHERE action = 'member_profile_cleanup'"));
        $this->adminClient()->get('/mod/log')->assertSee('Profile field: Hobbies');
        $mira = $this->newClient();
        $mira->login('Mira', 'Member-password-1')->assertRedirect('/');
        $mira->get('/alerts')->assertSee('Moder removed your entry in “Hobbies” from your profile.');
        static::$db->update('users', ['locale' => 'de'], ['id' => $miraId]);
        $mira->get('/alerts')->assertSee('Moder hat deinen Eintrag in „Hobbies“ aus deinem Profil entfernt.');

        // A field that is gone, or a part that is no field.
        $fields->delete($fields->find($hobbies) ?? throw new \LogicException('No field'));
        $moder->get($page)->assertOk()->assertSee('<dt>Profile field</dt>');
        $moder->post("/mod/members/{$miraId}/profile", ['part' => 'field_' . $hobbies, 'return' => $page])->assertRedirect($page);
        $moder->get($page)->assertSee('There is nothing in this profile to remove.');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'member_profile_cleanup'"));
        $moder->post("/mod/members/{$miraId}/profile", ['part' => 'field_x'])->assertStatus(404);
        $moder->post("/mod/members/{$miraId}/profile", ['part' => 'field_0'])->assertStatus(404);
    }

    public function testErasingAnAccountTakesItsProfileOutOfReportsAboutIt(): void
    {
        $miraId = $this->createMember('Mira')->id;
        static::$db->update('users', ['signature' => 'Mira’s secret hobby', 'signature_html' => '<p>Mira’s secret hobby</p>', 'about' => 'Lives on Elm Street'], ['id' => $miraId]);
        $jonas = $this->memberClient('Jonas');
        $jonas->post("/members/{$miraId}/report", ['subject' => 'signature', 'reason' => 'Look at this signature'])->assertRedirect();
        $jonas->post("/members/{$miraId}/report", ['subject' => 'profile', 'reason' => 'And this profile'])->assertRedirect();
        $report = (int) $this->scalar("SELECT id FROM reports WHERE content_type = 'user'");

        $this->app()->container->get(AccountEraser::class)->erase($this->user($miraId));
        $row = $this->row('SELECT content_title, content_username, content_user_id FROM reports WHERE id = ?', [$report]);
        self::assertNotNull($row);
        self::assertNotSame('Mira', $row['content_title']);
        self::assertNotSame('Mira', $row['content_username']);
        self::assertSame(0, (int) $row['content_user_id']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM report_comments WHERE report_id = ? AND snapshot IS NOT NULL', [$report]));
        self::assertSame(['signature', 'profile'], array_map(strval(...), static::$db->column('SELECT subject FROM report_comments WHERE report_id = ? ORDER BY id', [$report])), 'What the reports were about stays.');

        $page = $this->moderator('Moder')->get("/mod/reports/{$report}")->assertOk()->assertDontSee('Mira')->assertDontSee('secret hobby')->assertDontSee('Elm Street');
        $page->assertSee('data-report-subject>Signature<')->assertDontSee('data-report-snapshot');
    }

    private function moderator(string $name): TestClient
    {
        $password = 'Member-pass-' . strlen($name) . '-x';
        $this->createMember($name, $password, SystemGroup::Moderator->value);
        $client = $this->newClient();
        $client->login($name, $password)->assertRedirect('/');
        return $client;
    }

    /** A registered member who also belongs to a group with one more right. */
    private function withGroupRight(string $name, string $permission): TestClient
    {
        $password = 'Member-pass-' . strlen($name) . '-x';
        $member = $this->createMember($name, $password);
        $group = static::$db->insert('user_groups', ['title' => "{$name} group", 'user_title' => '', 'style' => '', 'display_priority' => 0, 'is_system' => false, 'is_staff' => false, 'created_at' => $this->clock->timestamp()]);
        static::$db->insert('permission_entries', ['group_id' => $group, 'node_id' => 0, 'permission' => $permission, 'value' => 1], idColumn: null);
        static::$db->insert('user_group_members', ['user_id' => $member->id, 'group_id' => $group], idColumn: null);
        $combination = $this->app()->container->get(PermissionService::class)->combinationIdFor([SystemGroup::Registered->value, $group]);
        static::$db->update('users', ['permission_combination_id' => $combination], ['id' => $member->id]);
        $client = $this->newClient();
        $client->login($name, $password)->assertRedirect('/');
        return $client;
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }

    private function file(string $contents): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'inferno-upload-');
        file_put_contents($path, $contents);
        $this->temporary[] = $path;
        return new UploadedFile($path, 'me.png', strlen($contents), UPLOAD_ERR_OK);
    }

    /** @param array{int, int, int} $colour */
    private function png(array $colour): string
    {
        $image = imagecreatetruecolor(200, 200);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, ...$colour));
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }
}
