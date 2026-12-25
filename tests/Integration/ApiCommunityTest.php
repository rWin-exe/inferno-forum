<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Api\ApiKeys;
use Inferno\Api\ApiScope;

/**
 * The REST API beyond reading and posting: alerts, reactions and the order
 * of a forum's threads (search is in ApiSearchTest). Each follows the
 * website's rules for the member the key acts as.
 */
final class ApiCommunityTest extends ForumTestCase
{
    public function testAlertsAreListedInTheMembersLanguageAndMarkedOnlyWhenAsked(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Garden plans for spring');
        $this->reply($jonas, $thread, 'Plant the tomatoes early');
        $read = $this->key('Mira', [ApiScope::Read]);
        $write = $this->key('Mira', [ApiScope::Read, ApiScope::Write]);
        $api = $this->newClient();

        $list = $api->get('/api/v1/alerts', $this->auth($read))->assertOk()->json();
        self::assertSame(['page' => 1, 'per_page' => 30, 'total' => 1, 'pages' => 1, 'unviewed' => 1], $list['meta']);
        $alert = $list['data'][0];
        self::assertSame('reply', $alert['type']);
        self::assertSame(['type' => 'thread', 'id' => $thread], $alert['content']);
        self::assertSame(['id' => $this->userId('Jonas'), 'username' => 'Jonas'], $alert['actor']);
        self::assertSame('Jonas replied to the thread “Garden plans for spring”.', $alert['text']);
        self::assertStringEndsWith("/threads/{$thread}/unread", $alert['url']);
        self::assertStringStartsWith('http', $alert['url']);
        self::assertNull($alert['viewed_at']);

        // Reading them changes nothing; marking needs the write scope and a clear choice.
        self::assertSame(1, $api->get('/api/v1/alerts', $this->auth($read))->json()['meta']['unviewed']);
        $api->json('POST', '/api/v1/alerts/viewed', ['all' => true], $this->auth($read))->assertStatus(403);
        $api->json('POST', '/api/v1/alerts/viewed', [], $this->auth($write))->assertStatus(422);
        $api->json('POST', '/api/v1/alerts/viewed', ['ids' => 'all'], $this->auth($write))->assertStatus(422);
        $api->json('POST', '/api/v1/alerts/viewed', ['ids' => [1.5]], $this->auth($write))->assertStatus(422);
        $api->json('POST', '/api/v1/alerts/viewed', ['ids' => range(1, 101)], $this->auth($write))->assertStatus(422);
        self::assertSame(1, $api->get('/api/v1/alerts', $this->auth($read))->json()['meta']['unviewed']);

        // Ids of other members' alerts change nothing.
        $this->reply($mira, $this->startThread($jonas, 'Seeds to swap'), 'I have beans');
        $jonasAlert = (int) $this->scalar('SELECT id FROM alerts WHERE user_id = ?', [$this->userId('Jonas')]);
        $api->json('POST', '/api/v1/alerts/viewed', ['ids' => [$jonasAlert]], $this->auth($write))->assertOk();
        self::assertSame(0, (int) $this->scalar('SELECT viewed_at FROM alerts WHERE id = ?', [$jonasAlert]));

        $marked = $api->json('POST', '/api/v1/alerts/viewed', ['ids' => [$alert['id']]], $this->auth($write))->assertOk()->json();
        self::assertSame(['unviewed' => 0], $marked['data']);
        $seen = $api->get('/api/v1/alerts', $this->auth($read))->json();
        self::assertNotNull($seen['data'][0]['viewed_at']);
        self::assertSame(0, $seen['meta']['unviewed']);
        self::assertSame(0, (int) $this->scalar('SELECT alerts_unread FROM users WHERE username = ?', ['Mira']));

        // "all" marks every alert; a member reading German gets German text.
        $this->reply($jonas, $thread, 'And water them in the morning');
        self::assertSame(1, $api->get('/api/v1/alerts', $this->auth($read))->json()['meta']['unviewed']);
        self::assertSame(['unviewed' => 0], $api->json('POST', '/api/v1/alerts/viewed', ['all' => true], $this->auth($write))->assertOk()->json()['data']);
        static::$db->update('users', ['locale' => 'de'], ['username' => 'Mira']);
        self::assertSame('Jonas hat im Thema „Garden plans for spring“ geantwortet.', $api->get('/api/v1/alerts', $this->auth($read))->json()['data'][0]['text']);
    }

    public function testReactionsAreSetAndTakenBackLikeOnTheWebsite(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Photos from the trip');
        $postId = (int) $this->thread($thread)['first_post_id'];
        $this->memberClient('Jonas');
        $key = $this->key('Jonas', [ApiScope::Read, ApiScope::Write]);
        $api = $this->newClient();

        $catalogue = $api->get('/api/v1/reactions', $this->auth($key))->assertOk()->json()['data'];
        self::assertSame(['name' => 'Like', 'emoji' => '👍', 'score' => 1, 'is_active' => true], array_diff_key($catalogue[0], ['id' => 0]));
        [$like, $love] = [$catalogue[0]['id'], $catalogue[1]['id']];

        $set = $api->json('PUT', "/api/v1/posts/{$postId}/reaction", ['reaction_id' => $like], $this->auth($key))->assertOk()->json()['data'];
        self::assertSame(['post_id' => $postId, 'own_reaction_id' => $like, 'reactions' => [['reaction_id' => $like, 'count' => 1]], 'reaction_score' => 1], $set);
        // Giving the same reaction again is not a toggle.
        self::assertSame($set, $api->json('PUT', "/api/v1/posts/{$postId}/reaction", ['reaction_id' => $like], $this->auth($key))->assertOk()->json()['data']);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'reaction' AND user_id = ?", [$this->userId('Mira')]));

        $changed = $api->json('PUT', "/api/v1/posts/{$postId}/reaction", ['reaction_id' => $love], $this->auth($key))->assertOk()->json()['data'];
        self::assertSame([$love, [['reaction_id' => $love, 'count' => 1]]], [$changed['own_reaction_id'], $changed['reactions']]);
        $post = $api->get("/api/v1/posts/{$postId}", $this->auth($key))->assertOk()->json()['data'];
        self::assertSame([[['reaction_id' => $love, 'count' => 1]], $love, 1], [$post['reactions'], $post['own_reaction_id'], $post['reaction_score']]);
        self::assertSame($love, $api->get("/api/v1/threads/{$thread}/posts", $this->auth($key))->json()['data'][0]['own_reaction_id']);
        // Others see the counts, without a reaction of their own.
        $miraKey = $this->key('Mira', [ApiScope::Read, ApiScope::Write]);
        self::assertNull($api->get("/api/v1/posts/{$postId}", $this->auth($miraKey))->json()['data']['own_reaction_id']);

        // Unknown and retired reactions can't be given.
        $api->json('PUT', "/api/v1/posts/{$postId}/reaction", ['reaction_id' => 999], $this->auth($key))->assertStatus(422);
        $api->json('PUT', "/api/v1/posts/{$postId}/reaction", [], $this->auth($key))->assertStatus(422);
        $wow = $catalogue[4]['id'];
        $this->adminClient()->post("/admin/reactions/{$wow}/retire")->assertRedirect('/admin/reactions');
        $retired = $api->get('/api/v1/reactions', $this->auth($key))->json()['data'][4];
        self::assertSame([$wow, false], [$retired['id'], $retired['is_active']]);
        $failed = $api->json('PUT', "/api/v1/posts/{$postId}/reaction", ['reaction_id' => $wow], $this->auth($key))->assertStatus(422)->json();
        self::assertSame('There is no reaction with this id that can be given.', $failed['errors']['reaction_id']);

        // Taking it back, twice; the author's alert goes with it.
        $removed = $api->json('DELETE', "/api/v1/posts/{$postId}/reaction", null, $this->auth($key))->assertOk()->json()['data'];
        self::assertSame(['post_id' => $postId, 'own_reaction_id' => null, 'reactions' => [], 'reaction_score' => 0], $removed);
        self::assertSame($removed, $api->json('DELETE', "/api/v1/posts/{$postId}/reaction", null, $this->auth($key))->assertOk()->json()['data']);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'reaction'"));

        // One's own posts, read-only keys and posts one cannot see.
        $api->json('PUT', "/api/v1/posts/{$postId}/reaction", ['reaction_id' => $like], $this->auth($miraKey))->assertStatus(403);
        $readOnly = $this->key('Jonas', [ApiScope::Read]);
        $api->json('PUT', "/api/v1/posts/{$postId}/reaction", ['reaction_id' => $like], $this->auth($readOnly))->assertStatus(403);
        $api->json('DELETE', "/api/v1/posts/{$postId}/reaction", null, $this->auth($readOnly))->assertStatus(403);
        $api->json('PUT', '/api/v1/posts/999999/reaction', ['reaction_id' => $like], $this->auth($key))->assertStatus(404);
        $api->json('PATCH', "/api/v1/posts/{$postId}/reaction", ['reaction_id' => $like], $this->auth($key))->assertStatus(405);
    }

    public function testForumThreadsFollowTheChosenOrderAndFilters(): void
    {
        $mira = $this->memberClient('Mira');
        $banana = $this->startThread($mira, 'Banana thread');
        $this->startThread($mira, 'Apple thread');
        $this->startThread($mira, 'Cherry thread');
        $this->reply($mira, $banana, 'A newer reply moves this one up');
        $key = $this->key('Mira', [ApiScope::Read]);
        $api = $this->newClient();
        $titles = fn (string $query): array => array_values(array_filter(
            array_column($api->get('/api/v1/forums/' . self::GENERAL . '/threads' . $query, $this->auth($key))->assertOk()->json()['data'], 'title'),
            static fn (string $title): bool => str_ends_with($title, ' thread'),
        ));

        self::assertSame(['Banana thread', 'Cherry thread', 'Apple thread'], $titles(''));
        self::assertSame(['Apple thread', 'Banana thread', 'Cherry thread'], $titles('?sort=title'));
        self::assertSame(['Cherry thread', 'Banana thread', 'Apple thread'], $titles('?sort=title&dir=desc'));
        self::assertSame(['Cherry thread', 'Apple thread', 'Banana thread'], $titles('?sort=created'));
        self::assertSame(['Banana thread', 'Apple thread', 'Cherry thread'], $titles('?sort=created&dir=asc'));
        $meta = $api->get('/api/v1/forums/' . self::GENERAL . '/threads?sort=title', $this->auth($key))->json()['meta'];
        self::assertSame(['title', 'asc'], [$meta['sort'], $meta['dir']]);

        $api->get('/api/v1/forums/' . self::GENERAL . '/threads?sort=popularity', $this->auth($key))->assertStatus(422);
        $api->get('/api/v1/forums/' . self::GENERAL . '/threads?dir=up', $this->auth($key))->assertStatus(422);
        $api->get('/api/v1/forums/' . self::GENERAL . '/threads?prefix_id=999', $this->auth($key))->assertStatus(422);

        // Filtering by a prefix the forum offers.
        $this->adminClient()->post('/admin/prefixes/create', ['title' => 'Guide', 'style' => 'teal', 'display_order' => '5', 'node_ids' => [self::GENERAL]])->assertRedirect('/admin/prefixes');
        $prefix = (int) $this->scalar('SELECT MAX(id) FROM thread_prefixes');
        $mira->post('/forums/' . self::GENERAL . '/post-thread', ['title' => 'Durian thread', 'message' => 'With a prefix', 'prefix_id' => (string) $prefix])->assertRedirect();
        self::assertSame(['Durian thread'], $titles("?prefix_id={$prefix}"));
    }

    public function testSuggestionsAreFilteredByStatusAndVotedFor(): void
    {
        $mira = $this->memberClient('Mira');
        $this->memberClient('Jonas');
        [$first, $second, $third] = array_map(fn (string $title): int => $this->startThread($mira, $title, 'What do you think?', self::SUGGESTIONS), ['First idea', 'Second idea', 'Third idea']);
        $plain = $this->startThread($mira, 'Hello there', 'Just saying hello.');
        static::$db->update('nodes', ['vote_limit' => 1], ['id' => self::SUGGESTIONS]);
        $this->adminClient()->post("/threads/{$third}/suggestion", ['status' => 'planned'])->assertRedirect();
        $write = $this->auth($this->key('Jonas', [ApiScope::Read, ApiScope::Write]));
        $api = $this->newClient();

        self::assertSame(['thread_id' => $first, 'voted' => true, 'votes' => 1, 'votes_left' => 0], $api->json('PUT', "/api/v1/threads/{$first}/vote", [], $write)->assertOk()->json()['data']);
        // Saying it twice changes nothing; the forum allows one vote.
        self::assertSame(1, $api->json('PUT', "/api/v1/threads/{$first}/vote", [], $write)->assertOk()->json()['data']['votes']);
        self::assertSame('vote_limit', $api->json('PUT', "/api/v1/threads/{$second}/vote", [], $write)->assertStatus(409)->json()['code']);
        self::assertSame(['status' => 'open', 'votes' => 1, 'voted' => true], $api->get("/api/v1/threads/{$first}", $write)->assertOk()->json()['data']['suggestion']);
        self::assertNull($api->get("/api/v1/threads/{$plain}", $write)->assertOk()->json()['data']['suggestion']);

        $listed = static fn (string $query): array => array_column($api->get('/api/v1/forums/' . self::SUGGESTIONS . '/threads' . $query, $write)->assertOk()->json()['data'], 'title');
        self::assertSame(['Third idea'], $listed('?status=planned'));
        self::assertSame(['First idea'], $listed('?status=mine'));
        self::assertSame('First idea', $listed('?status=active&sort=votes')[0]);
        self::assertCount(3, $listed('?status=active'));
        $api->get('/api/v1/forums/' . self::SUGGESTIONS . '/threads?status=brilliant', $write)->assertStatus(422);

        self::assertSame(['voted' => false, 'votes' => 0, 'votes_left' => 1], array_diff_key($api->json('DELETE', "/api/v1/threads/{$first}/vote", [], $write)->assertOk()->json()['data'], ['thread_id' => 0]));
        // Not for one's own, not for a plain thread, and not with a key that may only read.
        $own = $this->auth($this->key('Mira', [ApiScope::Read, ApiScope::Write]));
        $api->json('PUT', "/api/v1/threads/{$first}/vote", [], $own)->assertStatus(403);
        $api->json('PUT', "/api/v1/threads/{$plain}/vote", [], $write)->assertStatus(403);
        $read = $this->auth($this->key('Jonas', [ApiScope::Read]));
        self::assertSame('insufficient_scope', $api->json('PUT', "/api/v1/threads/{$first}/vote", [], $read)->assertStatus(403)->json()['code']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_votes'));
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
