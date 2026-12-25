<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Api\ApiKeys;
use Inferno\Api\ApiScope;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\User\SystemGroup;

/**
 * Search through the REST API: the same reach and limit as the search page.
 * Runs with committed data: InnoDB (MySQL/MariaDB) applies FULLTEXT index
 * changes at commit time, exactly as in production.
 */
final class ApiSearchTest extends ForumTestCase
{
    protected static bool $transactional = false;

    public function testSearchCoversWhatTheMemberMayReadAndSharesTheLimit(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Partial application', 'The new placeholder syntax is wonderful');
        $replyId = $this->reply($mira, $thread, 'Pipelines compose nicely with the placeholder too');
        $hidden = $this->startThread($this->adminClient(), 'Team placeholder plans', 'Only for the team', self::ANNOUNCEMENTS);
        $this->app()->container->get(PermissionService::class)->saveEntries(SystemGroup::Registered->value, self::ANNOUNCEMENTS, ['forum.view' => PermissionValue::Never]);
        $key = $this->key('Mira', [ApiScope::Read]);
        $api = $this->newClient();

        $found = $api->get('/api/v1/search?q=placeholder', $this->auth($key))->assertOk()->json();
        self::assertSame(['page' => 1, 'per_page' => 20, 'total' => 2, 'pages' => 1, 'capped' => false, 'terms' => ['placeholder']], $found['meta']);
        $hit = $found['data'][0];
        self::assertSame([$thread, self::GENERAL, 'Partial application', 'Mira'], [$hit['thread_id'], $hit['forum_id'], $hit['thread_title'], $hit['author']['username']]);
        self::assertStringContainsString('placeholder', $hit['excerpt']);
        self::assertStringEndsWith('/posts/' . $hit['post_id'], $hit['url']);
        self::assertNotContains($hidden, array_column($found['data'], 'thread_id'));

        $threads = $api->get('/api/v1/search?q=placeholder&type=threads', $this->auth($key))->json();
        self::assertSame([1, true], [$threads['meta']['total'], $threads['data'][0]['is_first_post']]);
        self::assertSame(0, $api->get('/api/v1/search?q=placeholder&type=titles', $this->auth($key))->json()['meta']['total']);
        self::assertSame($replyId, $api->get('/api/v1/search?q=placeholder&order=date', $this->auth($key))->json()['data'][0]['post_id']);
        self::assertSame(2, $api->get("/api/v1/search?q=placeholder&thread_id={$thread}", $this->auth($key))->json()['meta']['total']);
        self::assertSame(2, $api->get('/api/v1/search?q=placeholder&forum_id=' . self::GENERAL, $this->auth($key))->json()['meta']['total']);
        self::assertSame(0, $api->get('/api/v1/search?q=placeholder&author_id=1', $this->auth($key))->json()['meta']['total']);

        // Wrong parameters are errors, also forums and threads the member cannot read.
        $api->get('/api/v1/search', $this->auth($key))->assertStatus(422);
        $api->get('/api/v1/search?q=placeholder&type=people', $this->auth($key))->assertStatus(422);
        $api->get('/api/v1/search?q=placeholder&order=oldest', $this->auth($key))->assertStatus(422);
        $unknownForum = $api->get('/api/v1/search?q=placeholder&forum_id=999', $this->auth($key))->assertStatus(422)->json();
        $hiddenForum = $api->get('/api/v1/search?q=placeholder&forum_id=' . self::ANNOUNCEMENTS, $this->auth($key))->assertStatus(422)->json();
        self::assertSame($unknownForum, $hiddenForum, 'A hidden forum looks like one that does not exist.');
        $api->get("/api/v1/search?q=placeholder&thread_id={$hidden}", $this->auth($key))->assertStatus(422);

        // The limit is shared with the search page: seven searches above (refused
        // parameters do not count), 23 on the website, and the next is one too many.
        $website = $this->newClient();
        $website->login('Mira', 'Member-pass-4-x');
        for ($i = 0; $i < 23; $i++) {
            $website->get('/search?q=gardening' . $i)->assertOk();
        }
        $api->get('/api/v1/search?q=placeholder', $this->auth($key))->assertStatus(429);

        // Without the permission to search (and only that one), nothing.
        $changed = static::$db->execute(
            'UPDATE permission_entries SET value = ? WHERE group_id = ? AND node_id = 0 AND permission = ?',
            [PermissionValue::Never->value, SystemGroup::Registered->value, 'general.search'],
        );
        self::assertSame(1, $changed);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $other = $this->key('Mira', [ApiScope::Read]);
        $api->get('/api/v1/me', $this->auth($other))->assertOk();
        $denied = $api->get('/api/v1/search?q=placeholder', $this->auth($other))->assertStatus(403)->json();
        self::assertSame('You do not have permission to view this page or perform this action.', $denied['error']);
    }

    /**
     * @param list<ApiScope> $scopes
     */
    private function key(string $username, array $scopes): string
    {
        return $this->app()->container->get(ApiKeys::class)->create('Test key', $this->userId($username), $scopes, 0, 1)[0];
    }

    /**
     * @return array<string, string>
     */
    private function auth(string $key): array
    {
        return ['Authorization' => 'Bearer ' . $key];
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }
}
