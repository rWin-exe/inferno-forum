<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Privacy\AccountEraser;
use Inferno\Profile\ProfilePostService;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestResponse;
use Inferno\User\SystemGroup;

/**
 * Profile posts: writing on a member's profile, who may do so, alerts,
 * deleting, restoring, reporting and what happens when an account goes.
 */
final class ProfilePostTest extends ForumTestCase
{
    public function testMembersWriteOnProfilesAndTheOwnerHearsOfIt(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $lena = $this->memberClient('Lena');
        $jonasId = $this->userId('Jonas');
        $wall = "/members/{$jonasId}/jonas?tab=profile-posts";

        $mira->get($wall)->assertOk()->assertSee('Write something to Jonas')->assertSee('Nobody has written on Jonas’s profile yet');
        $this->write($mira, $jonasId, 'Welcome **Jonas**, say hi to @Lena')->assertRedirect($wall . '#profile-post-');
        $id = (int) $this->scalar('SELECT MAX(id) FROM profile_posts');
        $mira->get($wall)->assertSee('Your profile post is up.')->assertSee("id=\"profile-post-{$id}\"")->assertSee('<strong>Jonas</strong>');

        self::assertSame(['profile_post', $id], $this->alertOf('Jonas', 'profile_post'));
        self::assertSame(['profile_post', $id], $this->alertOf('Lena', 'mention'));
        $jonas->get('/alerts')->assertSee('Mira wrote on your profile.');
        $lena->get('/alerts')->assertSee('Mira mentioned you on the profile of Jonas.');
        $jonas->get("/profile-posts/{$id}")->assertRedirect("{$wall}#profile-post-{$id}");

        // Guests read along but get no form.
        $this->newClient()->get($wall)->assertOk()->assertSee('Welcome')->assertDontSee('name="message"');

        // On their own profile members write without alerting themselves.
        $this->write($jonas, $jonasId, 'Back from holiday')->assertRedirect($wall);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE user_id = ? AND alert_type = 'profile_post'", [$jonasId]));
        $jonas->get($wall)->assertSee('Write something on your profile');
    }

    public function testOlderPostsArePagedAndLinksLeadToTheirPage(): void
    {
        $mira = $this->memberClient('Mira');
        $jonasId = $this->createMember('Jonas')->id;
        $miraId = $this->userId('Mira');
        $ids = [];
        for ($i = 1; $i <= ProfilePostService::PER_PAGE + 1; $i++) {
            $ids[] = static::$db->insert('profile_posts', [
                'profile_user_id' => $jonasId, 'user_id' => $miraId, 'username' => 'Mira', 'message' => "Note {$i}",
                'message_html' => "<p>Note {$i}</p>", 'render_version' => 0, 'state' => 'visible', 'ip' => '', 'created_at' => 1_700_000_000 + $i,
            ]);
        }
        $wall = "/members/{$jonasId}/jonas?tab=profile-posts";
        $mira->get($wall)->assertSee('Note 21')->assertDontSee('Note 1<');
        $mira->get("/profile-posts/{$ids[0]}")->assertRedirect("{$wall}&page=2#profile-post-{$ids[0]}");
        $mira->get("{$wall}&page=2")->assertSee('Note 1<');
    }

    public function testOwnersDecideWhoMayWriteOnTheirProfile(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $jonasId = $this->userId('Jonas');
        $miraId = $this->userId('Mira');
        $wall = "/members/{$jonasId}/jonas?tab=profile-posts";

        $this->preferences($jonas, ['profile_posts_from' => 'nobody']);
        $mira->get($wall)->assertSee('data-posting-status="closed"')->assertSee('Jonas has limited who can write on their profile.')->assertDontSee('name="message"');
        $this->write($mira, $jonasId, 'Let me in')->assertRedirect($wall);
        $mira->get($wall)->assertSee('Jonas has limited who can write on their profile.');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM profile_posts'));

        // Only members Jonas follows.
        $this->preferences($jonas, ['profile_posts_from' => 'followed']);
        $this->write($mira, $jonasId, 'Not yet followed');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM profile_posts'));
        $jonas->post("/members/{$miraId}/follow", ['follow' => '1']);
        $this->write($mira, $jonasId, 'Now I may write')->assertRedirect($wall . '#profile-post-');

        // Everyone, except members Jonas ignores.
        $this->preferences($jonas, ['profile_posts_from' => 'members']);
        $jonas->post("/members/{$miraId}/ignore");
        $mira->get($wall)->assertSee('data-posting-status="closed"');
        // Jonas no longer sees what Mira wrote on his profile.
        $jonas->get($wall)->assertDontSee('Now I may write');

        // Moderators may always write, and members always on their own profile.
        $this->preferences($jonas, ['profile_posts_from' => 'nobody']);
        $this->createMember('Mod', 'Member-pass-3-x', SystemGroup::Moderator->value);
        $mod = $this->newClient();
        $mod->login('Mod', 'Member-pass-3-x')->assertRedirect('/');
        $this->write($mod, $jonasId, 'A word from the team')->assertRedirect($wall . '#profile-post-');
        $this->write($jonas, $jonasId, 'My own words')->assertRedirect($wall . '#profile-post-');
        self::assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM profile_posts'));
    }

    public function testNewMembersFilteredWordsAndLinksAreHeldBack(): void
    {
        $mira = $this->memberClient('Mira');
        $jonasId = $this->createMember('Jonas')->id;
        $wall = "/members/{$jonasId}/jonas?tab=profile-posts";
        $settings = $this->app()->container->get(Settings::class);

        // There is no approval queue for profile posts, so members whose posts would wait may not write yet.
        $settings->save(['new_member_moderated_posts' => 3]);
        $mira->get($wall)->assertSee('data-posting-status="not_yet"');
        $this->write($mira, $jonasId, 'Too early');
        $settings->save(['new_member_moderated_posts' => 0, 'filtered_words' => 'badword', 'new_member_max_links' => 0]);

        $this->write($mira, $jonasId, 'This has a badword in it')->assertRedirect($wall);
        $mira->get($wall)->assertSee('Your message contains “badword”')->assertSee('This has a badword in it');
        $this->write($mira, $jonasId, 'Visit https://spam.example for deals');
        $mira->get($wall)->assertSee('New members cannot post this many links in a profile post yet.');
        $this->write($mira, $jonasId, str_repeat('x', ProfilePostService::MAX_LENGTH + 1));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM profile_posts'));

        // Images are not shown in profile posts.
        $settings->save(['new_member_max_links' => 5]);
        $this->write($mira, $jonasId, 'Look ![cat](https://example.com/cat.png)')->assertRedirect($wall . '#profile-post-');
        $mira->get($wall)->assertDontSee('<img src="https://example.com/cat.png"');
    }

    public function testWritingIsRateLimited(): void
    {
        $mira = $this->memberClient('Mira');
        $jonasId = $this->createMember('Jonas')->id;
        for ($i = 1; $i <= 20; $i++) {
            $this->write($mira, $jonasId, "Message number {$i}")->assertRedirect('/members/');
        }
        $this->write($mira, $jonasId, 'One too many')->assertStatus(429);
        self::assertSame(20, (int) $this->scalar('SELECT COUNT(*) FROM profile_posts'));
    }

    public function testDeletingRestoringAndReporting(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $lena = $this->memberClient('Lena');
        $jonasId = $this->userId('Jonas');
        $wall = "/members/{$jonasId}/jonas?tab=profile-posts";
        $this->write($mira, $jonasId, 'Something rude about @Lena');
        $id = (int) $this->scalar('SELECT MAX(id) FROM profile_posts');

        // Reporting: not one's own post.
        $mira->get("/profile-posts/{$id}/report")->assertStatus(403);
        $lena->get("/profile-posts/{$id}/report")->assertOk()->assertSee('On Jonas’s profile')->assertSee('Something rude');
        $lena->post("/profile-posts/{$id}/report", ['reason' => 'This is rude'])->assertRedirect("/profile-posts/{$id}");
        $report = $this->row("SELECT id, content_user_id, content_title, node_id FROM reports WHERE content_type = 'profile_post' AND content_id = ?", [$id]) ?? [];
        self::assertSame([$this->userId('Mira'), 'Jonas', 0], [(int) $report['content_user_id'], $report['content_title'], (int) $report['node_id']]);
        $admin = $this->adminClient();
        $admin->get('/mod/reports')->assertSee('On Jonas’s profile');
        $admin->get("/mod/reports/{$report['id']}")->assertOk()->assertSee('Something rude')->assertSee("href=\"/profile-posts/{$id}\"")->assertSee('View on the profile')->assertDontSee('View in thread');

        // The owner deletes it: the alerts it caused go, and nobody but moderators sees it.
        $jonas->post("/profile-posts/{$id}/delete")->assertRedirect($wall);
        self::assertSame('deleted', $this->scalar('SELECT state FROM profile_posts WHERE id = ?', [$id]));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE content_type = 'profile_post'"));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action LIKE 'profile_post%'"));
        $lena->get("/profile-posts/{$id}")->assertStatus(404);
        $lena->get($wall)->assertDontSee('Something rude');
        $mira->post("/profile-posts/{$id}/restore")->assertStatus(404);

        // Moderators see it, restore it and delete it again, which the moderator log keeps.
        $admin->get($wall)->assertSee('Something rude')->assertSee('Deleted')->assertSee("/profile-posts/{$id}/restore");
        $admin->post("/profile-posts/{$id}/restore")->assertRedirect($wall);
        $lena->get($wall)->assertSee('Something rude');
        $admin->post("/profile-posts/{$id}/delete")->assertRedirect($wall);
        self::assertSame(
            ['profile_post_restore', 'profile_post_delete'],
            static::$db->column("SELECT action FROM moderation_log WHERE action LIKE 'profile_post%' ORDER BY id"),
        );
        $admin->get('/mod/log')->assertSee('Deleted profile post')->assertSee("<a href=\"/profile-posts/{$id}\">On Jonas’s profile</a>");
        $admin->get('/mod/members/' . $this->userId('Mira'))->assertOk()->assertSee('Deleted profile post')->assertSee("href=\"/profile-posts/{$id}\"");

        // Others may not delete it.
        $admin->post("/profile-posts/{$id}/restore");
        $lena->post("/profile-posts/{$id}/delete")->assertStatus(403);
    }

    public function testErasingAnAccountTakesItsProfileAlongAndAnonymizesWhatItWrote(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $lena = $this->memberClient('Lena');
        $miraId = $this->userId('Mira');
        $jonasId = $this->userId('Jonas');
        $this->write($mira, $jonasId, 'Mira on the profile of Jonas');
        $onJonas = (int) $this->scalar('SELECT MAX(id) FROM profile_posts');
        $this->write($jonas, $miraId, 'Jonas on the profile of Mira');
        $onMira = (int) $this->scalar('SELECT MAX(id) FROM profile_posts');
        $lena->post("/profile-posts/{$onMira}/report", ['reason' => 'Report this one'])->assertRedirect();
        $lena->post("/members/{$miraId}/follow", ['follow' => '1']);
        $mira->post("/members/{$jonasId}/follow", ['follow' => '1']);

        $this->app()->container->get(AccountEraser::class)->erase($this->user($miraId));

        self::assertNull($this->row('SELECT id FROM profile_posts WHERE id = ?', [$onMira]));
        self::assertSame(
            ['user_id' => 0, 'username' => 'Deleted member', 'ip' => ''],
            array_map(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v, $this->row('SELECT user_id, username, ip FROM profile_posts WHERE id = ?', [$onJonas]) ?? []),
        );
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM member_follows'));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE content_type = 'profile_post' AND content_id = ?", [$onMira]));
        self::assertSame('Deleted member', $this->scalar("SELECT content_title FROM reports WHERE content_type = 'profile_post'"));
        $jonas->get("/members/{$jonasId}/jonas?tab=profile-posts")->assertSee('Mira on the profile of Jonas')->assertSee('Deleted member');

        // Boards that remove a deleted member's content remove these posts too.
        $this->app()->container->get(Settings::class)->save(['deleted_member_content' => AccountEraser::REMOVE_CONTENT]);
        $this->write($lena, $jonasId, 'Lena on the profile of Jonas');
        $this->app()->container->get(AccountEraser::class)->erase($this->user($this->userId('Lena')));
        self::assertSame(['Mira on the profile of Jonas'], static::$db->column('SELECT message FROM profile_posts'));
    }

    private function write(TestClient $client, int $ownerId, string $message): TestResponse
    {
        $wall = "/members/{$ownerId}/" . strtolower((string) $this->scalar('SELECT username FROM users WHERE id = ?', [$ownerId])) . '?tab=profile-posts';
        return $client->post("/members/{$ownerId}/profile-posts", ['message' => $message], ['Referer' => "http://localhost{$wall}"]);
    }

    /**
     * @param array<string, string> $values
     */
    private function preferences(TestClient $client, array $values): void
    {
        $client->post('/account/preferences', $values + ['theme' => 'auto', 'locale' => 'en', 'timezone' => 'UTC'])->assertRedirect('/account/preferences');
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function alertOf(string $name, string $type): array
    {
        $row = $this->row('SELECT content_type, content_id FROM alerts WHERE user_id = ? AND alert_type = ?', [$this->userId($name), $type]) ?? [];
        return [(string) ($row['content_type'] ?? ''), (int) ($row['content_id'] ?? 0)];
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
