<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Profile\FollowingFeed;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;

/**
 * Following members: the button on the profile, the account page, alerts
 * about their new threads and the "Following" tab of What's new.
 */
final class FollowTest extends ForumTestCase
{
    public function testMembersFollowAndUnfollowFromTheProfile(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $jonasId = $this->userId('Jonas');
        $profile = "/members/{$jonasId}/jonas";

        $mira->get($profile)->assertOk()->assertSee('data-follow-form')->assertDontSee('You follow Jonas');
        $mira->post("/members/{$jonasId}/follow", ['follow' => '1'])->assertRedirect($profile);
        $mira->get($profile)->assertSee('You now follow Jonas.')->assertSee('You follow Jonas')->assertSee('data-followers');
        // A second click from a page that was not reloaded changes nothing.
        $mira->post("/members/{$jonasId}/follow", ['follow' => '1'])->assertRedirect($profile);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM member_follows WHERE followed_user_id = ?', [$jonasId]));

        $alert = $this->row("SELECT id, actor_id, content_type, content_id FROM alerts WHERE user_id = ? AND alert_type = 'follow'", [$jonasId]) ?? [];
        self::assertSame([$this->userId('Mira'), 'user', $jonasId], [(int) $alert['actor_id'], $alert['content_type'], (int) $alert['content_id']]);
        $jonas->get('/alerts')->assertSee('Mira now follows you.');
        $jonas->get("/alerts/{$alert['id']}/go")->assertRedirect('/members/' . $this->userId('Mira'));

        $jonas->get('/account/following?tab=followers')->assertOk()->assertSee('Followers (1)')->assertSee('Mira')->assertSee('Follow back');
        $mira->get('/account/following')->assertOk()->assertSee('Following (1)')->assertSee('Unfollow Jonas');

        $mira->post("/members/{$jonasId}/follow", ['follow' => '0', 'return' => 'account'])->assertRedirect('/account/following');
        $mira->get('/account/following')->assertSee('You no longer follow Jonas.')->assertSee('You are not following anyone yet');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM member_follows'));
        // Unfollowing takes the alert back.
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'follow'"));
    }

    public function testNobodyFollowsThemselvesOrAnAccountThatIsNotActive(): void
    {
        $mira = $this->memberClient('Mira');
        $miraId = $this->userId('Mira');
        $mira->post("/members/{$miraId}/follow", ['follow' => '1'])->assertRedirect("/members/{$miraId}/mira");
        $mira->get("/members/{$miraId}/mira")->assertSee('You cannot follow yourself.');

        $quiet = $this->createMember('Quiet');
        static::$db->update('users', ['state' => 'disabled'], ['id' => $quiet->id]);
        $mira->post("/members/{$quiet->id}/follow", ['follow' => '1']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM member_follows'));
        $this->newClient()->post("/members/{$miraId}/follow", ['follow' => '1'])->assertRedirect('/login');
    }

    public function testFollowersHearOfNewThreadsTheyMaySeeOnce(): void
    {
        $mira = $this->memberClient('Mira');
        $this->createMember('Jonas', 'Member-pass-5-x', SystemGroup::Moderator->value);
        $jonas = $this->newClient();
        $jonas->login('Jonas', 'Member-pass-5-x')->assertRedirect('/');
        $jonasId = $this->userId('Jonas');
        $miraId = $this->userId('Mira');
        $mira->post("/members/{$jonasId}/follow", ['follow' => '1']);

        $thread = $this->startThread($jonas, 'Jonas opens a thread');
        $alert = $this->row("SELECT content_type, content_id, data FROM alerts WHERE user_id = ? AND alert_type = 'followed_thread'", [$miraId]) ?? [];
        self::assertSame(['thread', $thread], [$alert['content_type'], (int) $alert['content_id']]);
        $mira->get('/alerts')->assertSee('Jonas, who you follow, started the thread “Jonas opens a thread” in General Discussion.');

        // Replies are not announced to followers.
        $this->reply($jonas, $thread, 'Jonas replies to himself');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM alerts WHERE user_id = ?', [$miraId]));

        // A forum Mira cannot see stays quiet.
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(SystemGroup::Registered->value, 3, ['forum.view' => PermissionValue::Never]);
        $permissions->rebuildAll();
        $this->startThread($jonas, 'Behind closed doors', node: 3);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM alerts WHERE user_id = ?', [$miraId]));

        // Watching the forum as well brings one alert, the forum's.
        $mira->post('/forums/' . self::GENERAL . '/watch', ['notify_on' => 'thread'])->assertRedirect();
        $second = $this->startThread($jonas, 'Second thread');
        self::assertSame(['forum_thread'], static::$db->column('SELECT alert_type FROM alerts WHERE user_id = ? AND content_id = ?', [$miraId, $second]));

        // Members who turned the alert off, or who ignore the author, hear nothing.
        $mira->post('/account/notifications', ['email_frequency' => 'instant', 'alerts' => ['reply', 'mention', 'quote']]);
        $mira->post('/forums/' . self::GENERAL . '/watch', ['stop' => '1']);
        $this->startThread($jonas, 'Third thread');
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM alerts WHERE user_id = ?', [$miraId]));
    }

    public function testMembersWhoIgnoreTheAuthorAreNotAlerted(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $jonasId = $this->userId('Jonas');
        $mira->post("/members/{$jonasId}/follow", ['follow' => '1']);
        $mira->post("/members/{$jonasId}/ignore")->assertRedirect();
        $this->startThread($jonas, 'Ignored voice');
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'followed_thread'"));
        $mira->get('/whats-new?tab=following')->assertOk()->assertDontSee('Ignored voice');
    }

    public function testTheFollowingTabListsNewThreadsRepliesAndProfilePostsNewestFirst(): void
    {
        $this->countersMayDrift = true; // back-dates posts by hand
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $lena = $this->memberClient('Lena');
        $other = $this->memberClient('Other');
        $mira->get('/whats-new?tab=following')->assertOk()->assertSee('You are not following anyone yet');
        $this->newClient()->get('/whats-new?tab=following')->assertOk()->assertDontSee('data-feed-item');

        $old = $this->startThread($jonas, 'Too old to show');
        // Written a day before the window the tab looks back over.
        static::$db->execute('UPDATE posts SET created_at = created_at - ? WHERE thread_id = ?', [86_400 * (FollowingFeed::DAYS + 1), $old]);
        foreach (['Jonas', 'Lena'] as $name) {
            $mira->post('/members/' . $this->userId($name) . '/follow', ['follow' => '1']);
        }
        $mira->get('/whats-new?tab=following')->assertSee('have not posted in the last 30 days');

        $thread = $this->startThread($jonas, 'Fresh thread', 'Opening words');
        $reply = $this->reply($lena, $thread, 'Lena answers');
        $this->reply($other, $thread, 'Someone Mira does not follow');
        $lena->post('/members/' . $this->userId('Jonas') . '/profile-posts', ['message' => 'Hello Jonas!'])->assertRedirect();
        $profilePost = (int) $this->scalar('SELECT MAX(id) FROM profile_posts');

        $page = $mira->get('/whats-new?tab=following')->assertOk();
        preg_match_all('~data-feed-item="([a-z_]+)-(\d+)"~', $page->body(), $m, PREG_SET_ORDER);
        self::assertSame(
            ['profile_post-' . $profilePost, 'post-' . $reply, 'post-' . $this->thread($thread)['first_post_id']],
            array_map(static fn (array $match): string => $match[1] . '-' . $match[2], $m),
        );
        $page->assertSee('started a thread')->assertSee('replied')->assertSee('wrote a profile post')->assertDontSee('Too old to show')->assertDontSee('Someone Mira does not follow');
        self::assertGreaterThan(0, $old);
    }

    public function testTheFollowingTabPagesWithoutGapsOrRepeats(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $mira->post('/members/' . $this->userId('Jonas') . '/follow', ['follow' => '1']);
        $thread = $this->startThread($jonas, 'Long thread');
        $expected = [(int) $this->thread($thread)['first_post_id']];
        for ($i = 1; $i <= FollowingFeed::PER_PAGE + 4; $i++) {
            $expected[] = $this->reply($jonas, $thread, "Reply number {$i}");
        }
        // Two posts in the same second still page correctly.
        $expected[] = $this->replyWithoutWaiting($jonas, $thread, 'Same second A');
        $expected[] = $this->replyWithoutWaiting($jonas, $thread, 'Same second B');

        $seen = [];
        $url = '/whats-new?tab=following';
        for ($pages = 0; $url !== null && $pages < 5; $pages++) {
            $body = $mira->get($url)->assertOk()->body();
            preg_match_all('~data-feed-item="post-(\d+)"~', $body, $m);
            $seen = [...$seen, ...array_map(intval(...), $m[1])];
            $url = preg_match('~href="(/whats-new\?tab=following&amp;before=[^"]+)"~', $body, $next) === 1 ? html_entity_decode($next[1]) : null;
        }
        self::assertSame(2, $pages);
        self::assertSame(array_reverse($expected), $seen);
        $mira->get('/whats-new?tab=following&before=nonsense')->assertOk();
    }

    private function replyWithoutWaiting(TestClient $client, int $threadId, string $message): int
    {
        $this->app()->container->get(\Inferno\Settings\Settings::class)->save(['flood_seconds' => 0]);
        return (int) $client->postJson("/threads/{$threadId}/reply", ['message' => $message])->assertOk()->json()['post_id'];
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
