<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;

final class CatchUpTest extends ForumTestCase
{
    private const int INTRODUCTIONS = 3;

    public function testUnreadRepliesOfWatchedThreadsAreShownInPlace(): void
    {
        $mira = $this->memberClient('Mira');
        $lena = $this->memberClient('Lena');
        // Starting a thread watches it and marks it read.
        $watched = $this->startThread($mira, 'Garden planning', 'Where do the tomatoes go?');
        $unwatched = $this->startThread($lena, 'Unrelated chatter');
        $mira->get("/threads/{$unwatched}")->assertRedirect();

        $this->reply($lena, $watched, 'Read before replying.');
        // Mira reads it, then replies: her own reply is not news to her.
        $mira->follow($mira->get("/threads/{$watched}"))->assertOk();
        $this->reply($mira, $watched, 'My own reply is not news to me.');
        $this->reply($lena, $watched, 'Next to the **basil**, always.');
        $this->reply($lena, $watched, 'And water them in the morning.');
        $this->reply($lena, $unwatched, 'Nobody watches this.');

        $page = $mira->get('/whats-new/catch-up')->assertOk()->body();
        self::assertStringContainsString('Garden planning', $page);
        self::assertStringContainsString('Next to the <strong>basil</strong>, always.', $page);
        self::assertStringContainsString('And water them in the morning.', $page);
        self::assertStringContainsString('2 unread replies', $page);
        self::assertStringNotContainsString('Read before replying.', $page);
        self::assertStringNotContainsString('My own reply', $page);
        self::assertStringNotContainsString('Where do the tomatoes go?', $page);
        self::assertStringNotContainsString('Nobody watches this.', $page);
        // Reading the page marks nothing.
        self::assertStringContainsString('2 unread replies', $mira->get('/whats-new/catch-up')->assertOk()->body());

        $this->newClient()->get('/whats-new/catch-up')->assertRedirect();
        $this->newClient()->get('/whats-new')->assertOk()->assertDontSee('/whats-new/catch-up');
        $mira->get('/whats-new')->assertOk()->assertSee('/whats-new/catch-up');
        $mira->get('/account/watched')->assertOk()->assertSee('/whats-new/catch-up');
    }

    public function testMarkingReadCoversExactlyTheRepliesShown(): void
    {
        $mira = $this->memberClient('Mira');
        $lena = $this->memberClient('Lena');
        $ben = $this->memberClient('Ben');
        $thread = $this->startThread($mira, 'Long discussion');
        for ($i = 1; $i <= 9; $i++) {
            $this->reply($lena, $thread, "Reply number {$i}.");
        }
        // The tenth and eleventh replies arrive in the same second.
        $lena->postJson("/threads/{$thread}/reply", ['message' => 'Reply number 10.'])->assertOk();
        $ben->postJson("/threads/{$thread}/reply", ['message' => 'Reply number 11.'])->assertOk();
        $this->pass();
        $this->reply($lena, $thread, 'Reply number 12.');

        $page = $mira->get('/whats-new/catch-up')->assertOk()->body();
        self::assertStringContainsString('12 unread replies', $page);
        self::assertStringContainsString('Reply number 10.', $page);
        self::assertStringNotContainsString('Reply number 11.', $page);
        self::assertStringContainsString('2 more unread replies in the thread', $page);

        $this->markRead($mira, $page, $thread)->assertRedirect('/whats-new/catch-up');
        // The reply that shares its second with one not shown stays unread, so nothing is skipped.
        $page = $mira->get('/whats-new/catch-up')->assertOk()->body();
        self::assertStringContainsString('3 unread replies', $page);
        self::assertStringNotContainsString('Reply number 9.', $page);
        foreach ([10, 11, 12] as $number) {
            self::assertStringContainsString("Reply number {$number}.", $page);
        }

        $this->markRead($mira, $page, $thread)->assertRedirect('/whats-new/catch-up');
        $mira->get('/whats-new/catch-up')->assertOk()->assertSee('You are all caught up.');
        self::assertFalse((bool) $this->scalar('SELECT 1 FROM threads t WHERE t.id = ? AND t.last_post_at > (SELECT read_at FROM thread_reads WHERE thread_id = t.id AND user_id = ?)', [$thread, $this->memberId('Mira')]));
    }

    public function testIgnoredMembersAndUnreadableForumsAreLeftOut(): void
    {
        $mira = $this->memberClient('Mira');
        $lena = $this->memberClient('Lena');
        $ben = $this->memberClient('Ben');
        $quiet = $this->startThread($mira, 'Only Ben replies here');
        $mixed = $this->startThread($mira, 'Both reply here');
        $staff = $this->startThread($mira, 'Soon behind closed doors', node: self::INTRODUCTIONS);
        $mira->post('/members/' . $this->memberId('Ben') . '/ignore')->assertRedirect();

        $this->reply($ben, $quiet, 'Ben speaks.');
        $this->reply($ben, $mixed, 'Ben again.');
        $this->reply($lena, $mixed, 'Lena answers.');
        $this->reply($lena, $staff, 'Staff matters.');

        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(SystemGroup::Registered->value, self::INTRODUCTIONS, ['forum.view_threads' => PermissionValue::Never]);

        $page = $mira->get('/whats-new/catch-up')->assertOk()->body();
        self::assertStringContainsString('Lena answers.', $page);
        self::assertStringContainsString('1 unread reply', $page);
        self::assertStringNotContainsString('Ben speaks.', $page);
        self::assertStringNotContainsString('Ben again.', $page);
        self::assertStringNotContainsString('Only Ben replies here', $page);
        self::assertStringNotContainsString('Staff matters.', $page);
        self::assertSame(1, substr_count($page, 'class="card catch-up"'));
    }

    public function testCraftedMarksStopAtNowAndSkipThreadsOutOfReach(): void
    {
        $mira = $this->memberClient('Mira');
        $lena = $this->memberClient('Lena');
        $thread = $this->startThread($mira, 'Future proof');
        $hidden = $this->startThread($lena, 'Not for Mira', node: self::INTRODUCTIONS);
        $this->reply($lena, $thread, 'First news.');
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(SystemGroup::Registered->value, self::INTRODUCTIONS, ['forum.view_threads' => PermissionValue::Never]);

        $now = $this->clock->timestamp();
        $mira->post('/whats-new/catch-up/read', ['read' => ["{$thread}:" . ($now + 86_400), "{$hidden}:{$now}", 'junk', '0:5']])->assertRedirect('/whats-new/catch-up');
        self::assertSame($now, (int) $this->scalar('SELECT read_at FROM thread_reads WHERE thread_id = ? AND user_id = ?', [$thread, $this->memberId('Mira')]));
        self::assertNull($this->scalar('SELECT read_at FROM thread_reads WHERE thread_id = ? AND user_id = ?', [$hidden, $this->memberId('Mira')]));

        // A reply written after the mark is still news.
        $this->pass();
        $this->reply($lena, $thread, 'Later news.');
        $page = $mira->get('/whats-new/catch-up')->assertOk()->body();
        self::assertStringContainsString('Later news.', $page);
        self::assertStringNotContainsString('First news.', $page);
    }

    /** Submits the "mark as read" form of one thread on the page. */
    private function markRead(TestClient $client, string $page, int $threadId): \Inferno\Tests\Support\TestResponse
    {
        self::assertSame(1, preg_match('~<input type="hidden" name="read\[\]" value="' . $threadId . ':(\d+)">\s*<input type="hidden" name="page"~', $page, $m));
        return $client->post('/whats-new/catch-up/read', ['read' => ["{$threadId}:{$m[1]}"], 'page' => '1']);
    }

    private function memberId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
