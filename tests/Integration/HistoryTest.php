<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Forum\RevisionService;
use Inferno\Settings\Settings;
use Time\Duration;

final class HistoryTest extends ForumTestCase
{
    public function testEditsKeepEarlierVersions(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'History thread', 'The quick brown fox');
        $post = (int) $this->thread($thread)['first_post_id'];

        $mira->postJson("/posts/{$post}/edit", ['message' => 'The quick red fox'])->assertOk();
        $this->clock->advance(Duration::fromSeconds(60));
        $mira->postJson("/posts/{$post}/edit", ['message' => 'The quick red fox jumps'])->assertOk();

        self::assertSame(['The quick red fox', 'The quick brown fox'], static::$db->column('SELECT message FROM post_revisions WHERE post_id = ? ORDER BY id DESC', [$post]));
        $page = $mira->get("/posts/{$post}/history")->assertOk();
        $page->assertSee('Current version')->assertSee('Version 2')->assertSee('Version 1');
        $page->assertSee('<del><span class="visually-hidden">Removed: </span>brown</del><ins><span class="visually-hidden">Added: </span>red</ins>');
        $page->assertSee('<ins><span class="visually-hidden">Added: </span> jumps</ins>');
        $mira->follow($mira->get("/threads/{$thread}"))->assertSee("/posts/{$post}/history");
    }

    public function testEditsThatChangeNothingAddNoVersion(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Unchanged', 'Same words');
        $post = (int) $this->thread($thread)['first_post_id'];

        $mira->postJson("/posts/{$post}/edit", ['message' => 'Same words'])->assertOk();

        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM post_revisions'));
    }

    public function testOnlyTheAuthorAndModeratorsSeeTheHistory(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Private history', 'First words');
        $post = (int) $this->thread($thread)['first_post_id'];
        $mira->postJson("/posts/{$post}/edit", ['message' => 'Second words'])->assertOk();

        $this->memberClient('Jonas')->get("/posts/{$post}/history")->assertStatus(403);
        $this->newClient()->get("/posts/{$post}/history")->assertRedirect('/login');
        $this->adminClient()->get("/posts/{$post}/history")->assertOk()->assertSee('First words');
        $this->memberClient('Ken')->follow($this->newClient()->get("/threads/{$thread}"))->assertDontSee("/posts/{$post}/history");
    }

    public function testModeratorsRestoreAnEarlierVersion(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Vandalised', 'Useful original answer');
        $post = (int) $this->thread($thread)['first_post_id'];
        $mira->postJson("/posts/{$post}/edit", ['message' => 'deleted by me'])->assertOk();
        $original = (int) $this->scalar('SELECT id FROM post_revisions WHERE post_id = ?', [$post]);

        $this->memberClient('Jonas')->post("/posts/{$post}/history/{$original}/restore")->assertStatus(403);
        $this->adminClient()->post("/posts/{$post}/history/{$original}/restore")->assertRedirect("/posts/{$post}");

        self::assertSame('Useful original answer', $this->scalar('SELECT message FROM posts WHERE id = ?', [$post]));
        self::assertStringContainsString('Useful original answer', (string) $this->scalar('SELECT message_html FROM posts WHERE id = ?', [$post]));
        self::assertSame(['deleted by me', 'Useful original answer'], static::$db->column('SELECT message FROM post_revisions WHERE post_id = ? ORDER BY id DESC', [$post]));
        // Once, as what it was, and not as an ordinary edit too.
        self::assertSame(['post_revert'], static::$db->column("SELECT action FROM moderation_log WHERE content_type = 'post'"));
    }

    public function testChangesToOthersPostsAreInTheModerationLog(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Selling my bike', 'Call me: 0151 234');
        $post = (int) $this->thread($thread)['first_post_id'];
        $mira->postJson("/posts/{$post}/edit", ['message' => 'Call me: 0151 2345', 'title' => 'Selling my old bike'])->assertOk();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM moderation_log'), 'Members\' own edits have the edit history.');

        $admin = $this->adminClient();
        $admin->postJson("/posts/{$post}/edit", ['message' => 'Write me a message', 'title' => 'Bike for sale'])->assertOk();
        $log = static::$db->select('SELECT action, content_id, content_title, content_user_id FROM moderation_log ORDER BY id');
        self::assertSame(['post_edit', 'thread_rename'], array_column($log, 'action'));
        self::assertSame([$post, $thread], array_map(intval(...), array_column($log, 'content_id')));
        self::assertSame($this->thread($thread)['user_id'], $log[0]['content_user_id']);

        // Saving without a change is none; a new title alone is only that.
        $admin->postJson("/posts/{$post}/edit", ['message' => 'Write me a message', 'title' => 'Bike for sale'])->assertOk();
        $admin->postJson("/posts/{$post}/edit", ['message' => 'Write me a message', 'title' => 'Bike, sold'])->assertOk();
        self::assertSame(['post_edit', 'thread_rename', 'thread_rename'], static::$db->column('SELECT action FROM moderation_log ORDER BY id'));

        $admin->get('/mod/log')->assertOk()->assertSee('Edited post')->assertSee("/posts/{$post}/history")
            ->assertSee('Renamed thread')->assertSee('Previous title: Selling my old bike')->assertDontSee('0151');
    }

    public function testRevisionsFromAnotherPostCannotBeRestored(): void
    {
        $mira = $this->memberClient('Mira');
        $first = $this->startThread($mira, 'One', 'Text one');
        $second = $this->startThread($mira, 'Two', 'Text two');
        $postOne = (int) $this->thread($first)['first_post_id'];
        $postTwo = (int) $this->thread($second)['first_post_id'];
        $mira->postJson("/posts/{$postOne}/edit", ['message' => 'Text one, edited'])->assertOk();
        $revision = (int) $this->scalar('SELECT id FROM post_revisions WHERE post_id = ?', [$postOne]);

        $mira->postJson("/posts/{$postTwo}/edit", ['message' => 'Text two, edited'])->assertOk();
        $mira->post("/posts/{$postTwo}/history/{$revision}/restore")->assertStatus(404);
    }

    public function testOldVersionsExpireAfterTheRetentionPeriod(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Retention', 'Version one');
        $post = (int) $this->thread($thread)['first_post_id'];
        $mira->postJson("/posts/{$post}/edit", ['message' => 'Version two'])->assertOk();
        $revisions = $this->app()->container->get(RevisionService::class);

        self::assertSame(0, $revisions->prune(), 'Kept forever by default.');
        $this->app()->container->get(Settings::class)->save(['edit_history_days' => 30]);
        $this->clock->advance(Duration::fromSeconds(29 * 86_400));
        self::assertSame(0, $this->app()->container->get(RevisionService::class)->prune());
        $this->clock->advance(Duration::fromSeconds(2 * 86_400));
        self::assertSame(1, $this->app()->container->get(RevisionService::class)->prune());
    }

    public function testPurgingAPostRemovesItsHistory(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira);
        $reply = $this->reply($mira, $thread, 'Reply one');
        $mira->postJson("/posts/{$reply}/edit", ['message' => 'Reply one, edited'])->assertOk();

        $this->adminClient()->post("/posts/{$reply}/delete", ['hard' => '1'])->assertRedirect();

        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM post_revisions'));
    }
}
