<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\User\SystemGroup;

/**
 * A forum where members may read only the threads they started, as for
 * applications or support requests: nothing else of others' threads there
 * reaches them, anywhere, while the team reads all of them.
 */
final class OwnThreadsForumTest extends ForumTestCase
{
    public function testMembersSeeOnlyTheirOwnThreadsAndTheTeamSeesAll(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        // Mira watches the forum and follows Jonas before it becomes private: neither may tell her about his threads.
        $mira->post('/forums/' . self::GENERAL . '/watch', ['notify_on' => 'thread'])->assertRedirect();
        $this->ownThreadsOnly(self::GENERAL);

        $hers = $this->startThread($mira, 'Application from Mira', 'Please consider me for the team');
        $his = $this->startThread($jonas, 'Application from Jonas', 'I would like to help, @Mira knows me');
        $hisPost = (int) $this->thread($his)['first_post_id'];
        $this->reply($jonas, $his, 'A second message with more about Jonas');
        $this->app()->container->get(\Inferno\Admin\Maintenance::class)->rebuildSearch();

        // The forum lists her own thread only, and says why.
        $forum = $mira->follow($mira->get('/forums/' . self::GENERAL))->assertOk()->assertSee('Application from Mira')->assertDontSee('Application from Jonas');
        $forum->assertSee('Here you see the threads you started');
        // His thread, its posts and everything that would name it stay closed to her.
        $mira->get("/threads/{$his}")->assertStatus(404);
        $mira->get("/posts/{$hisPost}")->assertStatus(404);
        foreach (['/', '/whats-new', '/whats-new?tab=unread', '/whats-new?tab=popular', '/whats-new?tab=unanswered', '/search?q=application',
            '/members/' . $this->userId('Jonas'), '/feeds/threads.atom',
            '/threads/similar?title=' . rawurlencode('Application from'), '/whats-new/catch-up'] as $url) {
            $response = $mira->follow($mira->get($url));
            self::assertSame(200, $response->status(), $url);
            $response->assertDontSee('Application from Jonas')->assertDontSee('more about Jonas');
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM alerts WHERE user_id = ?', [$this->userId('Mira')]), 'No alert for the watched forum or the mention.');
        // Nor can she act on it.
        $mira->postJson("/threads/{$his}/reply", ['message' => 'Can I see this?'])->assertStatus(404);

        // Guests see no threads there, and search engines hear of none.
        $guest = $this->newClient();
        $guest->follow($guest->get('/forums/' . self::GENERAL))->assertOk()->assertDontSee('Application from')->assertSee('Members see the threads they started here');
        $guest->get('/sitemaps/forums.xml')->assertOk()->assertDontSee('/forums/' . self::GENERAL . '/');
        // Its feed is for forums anyone may read.
        $mira->get('/forums/' . self::GENERAL . '/threads.atom')->assertStatus(404);

        // The team reads every thread, where they always do.
        $team = $this->adminClient();
        $team->follow($team->get('/forums/' . self::GENERAL))->assertOk()->assertSee('Application from Mira')->assertSee('Application from Jonas')
            ->assertDontSee('Here you see the threads you started');
        $team->follow($team->get("/threads/{$his}"))->assertOk();
        $team->get('/whats-new')->assertOk()->assertSee('Application from Jonas');

        // Her own thread works as anywhere: Jonas cannot open it, and her replies reach only those who may read it.
        $jonas->get("/threads/{$hers}")->assertStatus(404);
        $mira->follow($mira->get("/threads/{$hers}"))->assertOk()->assertSee('Please consider me for the team');
        $mira->follow($mira->get('/forums/' . self::GENERAL . '?sort=title'))->assertOk()->assertSee('Application from Mira');
    }

    public function testTheForumListKeepsItsNumbersButNotOthersLatestThread(): void
    {
        $jonas = $this->memberClient('Jonas');
        $mira = $this->memberClient('Mira');
        $this->ownThreadsOnly(self::GENERAL);
        $this->startThread($jonas, 'Something only the team reads');

        $index = $mira->get('/')->assertOk();
        $index->assertDontSee('Something only the team reads');
        $this->adminClient()->get('/')->assertOk()->assertSee('Something only the team reads');
    }

    public function testTheApiListsOnlyOwnThreadsToo(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $this->ownThreadsOnly(self::GENERAL);
        $this->startThread($mira, 'Mira asks the API');
        $his = $this->startThread($jonas, 'Jonas asks the API');
        $key = $this->app()->container->get(\Inferno\Api\ApiKeys::class)->create('Test key', $this->userId('Mira'), [\Inferno\Api\ApiScope::Read], 0, 1)[0];
        $api = $this->newClient();
        $headers = ['Authorization' => 'Bearer ' . $key];
        $titles = array_column($api->get('/api/v1/forums/' . self::GENERAL . '/threads', $headers)->assertOk()->json()['data'], 'title');
        self::assertContains('Mira asks the API', $titles);
        self::assertNotContains('Jonas asks the API', $titles);
        $api->get("/api/v1/threads/{$his}", $headers)->assertStatus(404);
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }

    /** Registered members may read only their own threads in the forum (the team keeps reading all). */
    private function ownThreadsOnly(int $forumId): void
    {
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(SystemGroup::Registered->value, $forumId, ['forum.view_others_threads' => PermissionValue::Deny]);
        $permissions->saveEntries(SystemGroup::Guest->value, $forumId, ['forum.view_others_threads' => PermissionValue::Deny]);
        $permissions->rebuildAll();
    }
}
