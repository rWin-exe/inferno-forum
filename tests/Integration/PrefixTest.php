<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Tests\Support\TestClient;

final class PrefixTest extends ForumTestCase
{
    private const int SHOWCASE = 6;

    public function testAdministratorsManagePrefixes(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/prefixes')->assertOk()->assertSee('No prefixes yet.');
        $admin->post('/admin/prefixes/create', ['title' => 'Guide', 'style' => 'teal', 'display_order' => '5', 'node_ids' => [self::GENERAL, 4]])
            ->assertRedirect('/admin/prefixes');

        $prefix = $this->row('SELECT * FROM thread_prefixes WHERE title = ?', ['Guide']);
        self::assertNotNull($prefix);
        // Categories are not forums: only the forum is linked.
        self::assertSame([self::GENERAL], array_map(intval(...), static::$db->column('SELECT node_id FROM node_prefixes WHERE prefix_id = ?', [$prefix['id']])));
        $admin->get('/admin/prefixes')->assertOk()->assertSee('<span class="prefix prefix--teal">Guide</span>')->assertSee('General Discussion');

        $admin->post("/admin/prefixes/{$prefix['id']}/edit", ['title' => 'Guides', 'style' => 'nope', 'node_ids' => []])->assertRedirect();
        self::assertSame('Guide', $this->scalar('SELECT title FROM thread_prefixes WHERE id = ?', [$prefix['id']]), 'Unknown styles are rejected.');
        $admin->post("/admin/prefixes/{$prefix['id']}/edit", ['title' => 'Guides', 'style' => 'blue', 'node_ids' => [self::SHOWCASE]])->assertRedirect('/admin/prefixes');
        self::assertSame(['Guides', 'blue'], array_values($this->row('SELECT title, style FROM thread_prefixes WHERE id = ?', [$prefix['id']]) ?? []));

        $this->memberClient('Mira')->get('/admin/prefixes')->assertStatus(403);
        self::assertSame(['prefix_create', 'prefix_update'], static::$db->column("SELECT action FROM admin_log WHERE action LIKE 'prefix%' ORDER BY id"));
    }

    public function testMembersChooseFromThePrefixesTheForumOffers(): void
    {
        $question = $this->prefix('Question', 'blue', [self::GENERAL]);
        $elsewhere = $this->prefix('Showcase only', 'pink', [self::SHOWCASE]);
        $mira = $this->memberClient('Mira');

        $mira->get('/forums/' . self::GENERAL . '/post-thread')->assertOk()
            ->assertSee('name="prefix_id"')->assertSee('>Question</option>')->assertDontSee('Showcase only');
        $thread = $this->startThreadWith($mira, ['prefix_id' => (string) $question]);

        self::assertSame($question, (int) $this->thread($thread)['prefix_id']);
        $mira->follow($mira->get('/forums/' . self::GENERAL))->assertSee('<span class="prefix prefix--blue">Question</span>');
        $mira->follow($mira->get("/threads/{$thread}"))->assertSee('prefix prefix--blue prefix--large');

        $mira->post('/forums/' . self::GENERAL . '/post-thread', ['title' => 'Wrong prefix', 'message' => 'Body', 'prefix_id' => (string) $elsewhere])->assertRedirect();
        self::assertNull($this->row('SELECT id FROM threads WHERE title = ?', ['Wrong prefix']));
    }

    public function testForumsCanRequireAPrefix(): void
    {
        static::$db->update('nodes', ['require_prefix' => true], ['id' => self::GENERAL]);
        $mira = $this->memberClient('Mira');

        // Without prefixes on offer the requirement does not apply.
        $this->startThreadWith($mira, ['title' => 'No prefixes offered yet']);

        $guide = $this->prefix('Guide', 'green', [self::GENERAL]);
        $mira->post('/forums/' . self::GENERAL . '/post-thread', ['title' => 'Missing prefix', 'message' => 'Body', 'prefix_id' => ''])->assertRedirect();
        $mira->get('/forums/' . self::GENERAL . '/post-thread')->assertSee('Choose a prefix for your thread.')->assertDontSee('(No prefix)');
        self::assertNull($this->row('SELECT id FROM threads WHERE title = ?', ['Missing prefix']));

        $thread = $this->startThreadWith($mira, ['title' => 'With a prefix', 'prefix_id' => (string) $guide]);
        self::assertSame($guide, (int) $this->thread($thread)['prefix_id']);
    }

    public function testForumListsCanBeFilteredByPrefix(): void
    {
        $bug = $this->prefix('Bug', 'red', [self::GENERAL]);
        $idea = $this->prefix('Idea', 'yellow', [self::GENERAL]);
        $mira = $this->memberClient('Mira');
        $this->startThreadWith($mira, ['title' => 'Crash on save', 'prefix_id' => (string) $bug]);
        $this->startThreadWith($mira, ['title' => 'Dark mode toggle', 'prefix_id' => (string) $idea]);
        $this->startThreadWith($mira, ['title' => 'Plain chat']);

        $all = $mira->follow($mira->get('/forums/' . self::GENERAL))->assertSee('Crash on save')->assertSee('Plain chat');
        $all->assertSee('aria-label="Filter by prefix"')->assertSee('aria-current="true">All</a>');

        $filtered = $mira->follow($mira->get('/forums/' . self::GENERAL . '?prefix=' . $bug));
        $filtered->assertSee('Crash on save')->assertDontSee('Dark mode toggle')->assertDontSee('Plain chat')->assertSee('1 thread');

        // A prefix the forum does not offer is ignored.
        $this->prefix('Elsewhere', 'neutral', [self::SHOWCASE]);
        $mira->follow($mira->get('/forums/' . self::GENERAL . '?prefix=999'))->assertSee('Plain chat');
    }

    public function testRenamingCanChangeThePrefix(): void
    {
        $bug = $this->prefix('Bug', 'red', [self::GENERAL]);
        $fixed = $this->prefix('Fixed', 'green', [self::GENERAL]);
        $other = $this->prefix('Other forum', 'blue', [self::SHOWCASE]);
        $mira = $this->memberClient('Mira');
        $thread = $this->startThreadWith($mira, ['title' => 'Crash on save', 'prefix_id' => (string) $bug]);

        $mira->post("/threads/{$thread}/moderate", ['action' => 'rename', 'title' => 'Crash on save', 'prefix_id' => (string) $fixed])->assertRedirect();
        self::assertSame($fixed, (int) $this->thread($thread)['prefix_id']);
        self::assertSame(['thread_prefix'], static::$db->column("SELECT action FROM moderation_log WHERE content_id = ? AND content_type = 'thread'", [$thread]));

        $mira->post("/threads/{$thread}/moderate", ['action' => 'rename', 'title' => 'Crash on save', 'prefix_id' => (string) $other])->assertStatus(403);
        $this->memberClient('Jonas')->post("/threads/{$thread}/moderate", ['action' => 'rename', 'title' => 'Hijacked', 'prefix_id' => '0'])->assertStatus(403);
        self::assertSame($fixed, (int) $this->thread($thread)['prefix_id']);
    }

    public function testAPrefixWithdrawnFromAForumStaysOnItsThreads(): void
    {
        $bug = $this->prefix('Bug', 'red', [self::GENERAL]);
        $mira = $this->memberClient('Mira');
        $thread = $this->startThreadWith($mira, ['prefix_id' => (string) $bug]);
        static::$db->delete('node_prefixes', ['prefix_id' => $bug]);

        $page = $mira->follow($mira->get("/threads/{$thread}"))->assertSee('prefix--red');
        self::assertMatchesRegularExpression('~<option value="' . $bug . '"\s+selected>Bug</option>~', $page->body());
        // Renaming without touching it keeps it.
        $mira->post("/threads/{$thread}/moderate", ['action' => 'rename', 'title' => 'Renamed thread', 'prefix_id' => (string) $bug])->assertRedirect();
        self::assertSame($bug, (int) $this->thread($thread)['prefix_id']);
    }

    public function testMovingDropsAPrefixTheTargetForumDoesNotOffer(): void
    {
        $shared = $this->prefix('Shared', 'purple', [self::GENERAL, self::SHOWCASE]);
        $local = $this->prefix('Local', 'orange', [self::GENERAL]);
        $mira = $this->memberClient('Mira');
        $first = $this->startThreadWith($mira, ['title' => 'Keeps its prefix', 'prefix_id' => (string) $shared]);
        $second = $this->startThreadWith($mira, ['title' => 'Loses its prefix', 'prefix_id' => (string) $local]);

        $admin = $this->adminClient();
        foreach ([$first, $second] as $thread) {
            $admin->post("/threads/{$thread}/moderate", ['action' => 'move', 'node_id' => (string) self::SHOWCASE])->assertRedirect();
        }
        self::assertSame($shared, (int) $this->thread($first)['prefix_id']);
        self::assertSame(0, (int) $this->thread($second)['prefix_id']);
    }

    public function testDeletingAPrefixRemovesItFromThreads(): void
    {
        $bug = $this->prefix('Bug', 'red', [self::GENERAL]);
        $thread = $this->startThreadWith($this->memberClient('Mira'), ['prefix_id' => (string) $bug]);

        $this->adminClient()->post("/admin/prefixes/{$bug}/delete")->assertRedirect('/admin/prefixes');

        self::assertSame(0, (int) $this->thread($thread)['prefix_id']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM node_prefixes'));
    }

    /**
     * @param list<int> $nodeIds
     */
    private function prefix(string $title, string $style, array $nodeIds): int
    {
        $this->adminClient()->post('/admin/prefixes/create', ['title' => $title, 'style' => $style, 'node_ids' => $nodeIds])->assertRedirect('/admin/prefixes');
        return (int) $this->scalar('SELECT id FROM thread_prefixes WHERE title = ?', [$title]);
    }

    /**
     * @param array<string, string> $fields
     */
    private function startThreadWith(TestClient $client, array $fields): int
    {
        $response = $client->post('/forums/' . self::GENERAL . '/post-thread', ['title' => 'Prefixed thread', 'message' => 'Body text', ...$fields])
            ->assertRedirect('/threads/');
        preg_match('~/threads/(\d+)~', $response->location(), $m);
        $this->pass();
        return (int) $m[1];
    }
}
