<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Settings\Settings;

final class PostingTest extends ForumTestCase
{
    public function testCreatingThreadsAndRepliesMaintainsCounters(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Counters are maintained');
        $this->reply($jonas, $thread, 'Reply one');
        $last = $this->reply($mira, $thread, 'Reply two');

        $t = $this->thread($thread);
        self::assertSame(2, (int) $t['reply_count']);
        self::assertSame($last, (int) $t['last_post_id']);
        self::assertSame('Mira', $t['last_post_username']);
        $n = $this->node(self::GENERAL);
        self::assertSame(1, (int) $n['thread_count']);
        self::assertSame(3, (int) $n['post_count']);
        self::assertSame($thread, (int) $n['last_thread_id']);
        self::assertSame([0, 1, 2], array_map(intval(...), static::$db->column('SELECT position FROM posts WHERE thread_id = ? ORDER BY id', [$thread])));
        self::assertSame(2, (int) $this->scalar("SELECT message_count FROM users WHERE username = 'Mira'"));
        self::assertSame(1, (int) $this->scalar("SELECT thread_count FROM users WHERE username = 'Mira'"));
    }

    public function testThreadPageRendersPostsAndMarksThemRead(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Read tracking works');
        $this->reply($mira, $thread, 'Something new to read');

        $jonas->follow($jonas->get('/forums/' . self::GENERAL))->assertOk()->assertSee('thread-row is-unread');
        $jonas->get("/threads/{$thread}")->assertRedirect("/threads/{$thread}/read-tracking-works");
        $jonas->get("/threads/{$thread}/read-tracking-works")->assertOk()->assertSee('Something new to read');
        $jonas->follow($jonas->get('/forums/' . self::GENERAL))->assertOk()->assertDontSee('thread-row is-unread');
    }

    public function testFloodControlLimitsPostingSpeed(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira);
        $this->clock->set($this->clock->timestamp() - 25); // pretend only 5 s passed
        $mira->postJson("/threads/{$thread}/reply", ['message' => 'too fast'])->assertStatus(429);
    }

    public function testAClockThatRanAheadKeepsNobodyFromPosting(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira);
        // Her last message is from tomorrow: a server's clock was wrong, and has been put right.
        static::$db->update('users', ['last_post_at' => $this->clock->timestamp() + 86_400], ['username' => 'Mira']);
        $mira->postJson("/threads/{$thread}/reply", ['message' => 'Back in the present'])->assertOk();
        $mira->postJson("/threads/{$thread}/reply", ['message' => 'too fast'])->assertStatus(429);

        // A few seconds are what servers differ by; there the wait counts as always.
        static::$db->update('users', ['last_post_at' => $this->clock->timestamp() + 5], ['username' => 'Mira']);
        $mira->postJson("/threads/{$thread}/reply", ['message' => 'too fast'])->assertStatus(429);
    }

    public function testMembersCanEditOwnPostsButNotOthers(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira);
        $post = (int) $this->thread($thread)['first_post_id'];

        $mira->postJson("/posts/{$post}/edit", ['message' => 'Edited **text**'])->assertOk();
        self::assertStringContainsString('<strong>text</strong>', (string) $this->scalar('SELECT message_html FROM posts WHERE id = ?', [$post]));
        $jonas->postJson("/posts/{$post}/edit", ['message' => 'Hijacked'])->assertStatus(403);
        $jonas->get("/posts/{$post}/edit")->assertStatus(403);
    }

    public function testNewMembersCannotAddLinksByEditing(): void
    {
        $this->countersMayDrift = true; // sets a message count by hand
        $this->app()->container->get(Settings::class)->save(['new_member_moderated_posts' => 0, 'new_member_max_links' => 1]);
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Links added later', 'See https://one.example for details');
        $post = (int) $this->thread($thread)['first_post_id'];
        self::assertSame('visible', $this->scalar('SELECT state FROM posts WHERE id = ?', [$post]));
        $message = fn (): string => (string) $this->scalar('SELECT message FROM posts WHERE id = ?', [$post]);

        // Within the limit editing works; beyond it the edit is refused, as it cannot wait for approval.
        $mira->postJson("/posts/{$post}/edit", ['message' => 'See https://one.example for all the details'])->assertOk();
        $error = $mira->postJson("/posts/{$post}/edit", ['message' => 'See https://one.example and https://two.example'])->assertStatus(422)->json();
        self::assertStringContainsString('editing cannot add more links', json_encode($error, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('two.example', $message());

        // A moderator may add links, and keeping them is not adding them.
        $this->adminClient()->postJson("/posts/{$post}/edit", ['message' => 'See https://one.example and https://two.example'])->assertOk();
        $mira->postJson("/posts/{$post}/edit", ['message' => 'Now see https://one.example and https://two.example'])->assertOk();
        $mira->postJson("/posts/{$post}/edit", ['message' => 'https://one.example https://two.example https://three.example'])->assertStatus(422);

        // Links within the board are not limited, and members with enough messages may add any.
        $mira->postJson("/posts/{$post}/edit", ['message' => 'https://one.example https://two.example and [a thread](/threads/1)'])->assertOk();
        static::$db->execute("UPDATE users SET message_count = 5 WHERE username = 'Mira'");
        $mira->postJson("/posts/{$post}/edit", ['message' => 'https://one.example https://two.example https://three.example'])->assertOk();
        self::assertStringContainsString('three.example', $message());
    }

    public function testMarkupIsRenderedSafely(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'XSS <script>alert(1)</script> title', "<img src=x onerror=alert(1)> [click](javascript:alert(1)) <script>alert(2)</script>");
        $page = $this->newClient()->follow($this->newClient()->get("/threads/{$thread}"));
        $body = $page->assertOk()->body();
        self::assertStringNotContainsString('<script>alert', $body);
        // No element carries an event handler; the text may appear as data (escaped, or inside JSON-LD).
        $document = \Dom\HTMLDocument::createFromString($body, LIBXML_NOERROR);
        foreach ($document->querySelectorAll('*') as $element) {
            foreach ($element->attributes as $attribute) {
                self::assertStringStartsNotWith('on', strtolower($attribute->name), 'No element has an event handler attribute.');
            }
        }
        preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $body, $jsonLd);
        self::assertStringNotContainsString('<', $jsonLd[1] ?? '', 'JSON-LD escapes every "<", so it cannot open or close a tag.');
        self::assertStringNotContainsString('href="javascript:', $body);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $body);
    }

    public function testReactionsToggleAndUpdateScores(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira);
        $post = (int) $this->thread($thread)['first_post_id'];

        $result = $jonas->postJson("/posts/{$post}/react", ['reaction_id' => 1])->assertOk()->json();
        self::assertSame(1, $result['reaction_id']);
        self::assertSame(1, (int) $this->scalar("SELECT reaction_score FROM users WHERE username = 'Mira'"));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'reaction'"));

        $jonas->postJson("/posts/{$post}/react", ['reaction_id' => 6])->assertOk(); // switch to "Sad" (score 0)
        self::assertSame(0, (int) $this->scalar("SELECT reaction_score FROM users WHERE username = 'Mira'"));
        $result = $jonas->postJson("/posts/{$post}/react", ['reaction_id' => 6])->assertOk()->json(); // toggle off
        self::assertNull($result['reaction_id']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM post_reactions'));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'reaction'"));
        // Members cannot react to their own posts.
        $mira->postJson("/posts/{$post}/react", ['reaction_id' => 1])->assertStatus(403);
    }

    public function testMentionsQuotesAndWatchersAreNotifiedOnce(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $kenji = $this->memberClient('Kenji');
        $thread = $this->startThread($mira, 'Notifications');
        $first = (int) $this->thread($thread)['first_post_id'];

        // Mira watches her thread automatically; Jonas quotes her and mentions Kenji.
        $this->reply($jonas, $thread, "[quote=\"Mira\" post={$first}]\nFirst post body\n[/quote]\n\nGood point @Kenji");
        $alerts = static::$db->select('SELECT a.alert_type, u.username FROM alerts a INNER JOIN users u ON u.id = a.user_id ORDER BY u.username');
        self::assertSame([['alert_type' => 'mention', 'username' => 'Kenji'], ['alert_type' => 'quote', 'username' => 'Mira']], $alerts);
        self::assertSame(1, (int) $this->scalar("SELECT alerts_unread FROM users WHERE username = 'Mira'"));

        // Further replies produce one "reply" alert per thread until Mira looks at it.
        $this->reply($kenji, $thread, 'Another reply');
        $this->reply($kenji, $thread, 'And another');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts a INNER JOIN users u ON u.id = a.user_id WHERE u.username = 'Mira' AND a.alert_type = 'reply'"));
        $mira->get("/alerts/popup")->assertOk()->assertSee('replied to the thread');
        self::assertSame(0, (int) $this->scalar("SELECT alerts_unread FROM users WHERE username = 'Mira'"));
    }

    public function testStaffOnlyForumsRejectThreadsFromMembers(): void
    {
        $mira = $this->memberClient('Mira');
        $mira->get('/forums/' . self::ANNOUNCEMENTS . '/post-thread')->assertStatus(403);
        $this->startThread($this->adminClient(), 'Official news', 'Hello', self::ANNOUNCEMENTS);
        $thread = (int) $this->scalar('SELECT id FROM threads WHERE node_id = ?', [self::ANNOUNCEMENTS]);
        $this->reply($mira, $thread, 'Members may still reply');
    }

    public function testLiveUpdatesReturnNewerPosts(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira);
        $first = (int) $this->thread($thread)['first_post_id'];
        $this->reply($mira, $thread, 'Fresh reply');
        $data = $this->newClient()->get("/threads/{$thread}/updates?after={$first}&render=1", ['Accept' => 'application/json'])->assertOk()->json();
        self::assertSame(1, $data['count']);
        self::assertStringContainsString('Fresh reply', $data['html']);
    }

    public function testQueryCountOfThreadPageIsBounded(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira);
        for ($i = 0; $i < 15; $i++) {
            $this->reply($mira, $thread, "Reply number {$i}");
        }
        // The reactions, profile fields and expert forums are cached by any earlier page view.
        $mira->follow($mira->get("/threads/{$thread}"))->assertOk();
        // So are the rights of new members, which decide whether a guest gets a reply box.
        $this->app()->container->get(PermissionService::class)->forNewMembers();
        $guest = $this->newClient();
        $guest->get('/');
        static::$db->resetQueryLog();
        $guest->follow($guest->get("/threads/{$thread}"))->assertOk();
        // Independent of the number of posts on the page (no N+1).
        self::assertLessThanOrEqual(18, static::$db->queryCount(), implode("\n", array_column(static::$db->queryLog(), 'sql')));

        // A member's view, once the highlights and the forums with experts are in the cache.
        $mira->follow($mira->get("/threads/{$thread}"))->assertOk();
        static::$db->resetQueryLog();
        $mira->follow($mira->get("/threads/{$thread}"))->assertOk();
        $sql = implode("\n", array_column(static::$db->queryLog(), 'sql'));
        self::assertStringNotContainsString('node_experts', $sql, 'This forum has no experts.');
        self::assertStringNotContainsString('reaction_score + vote_count', $sql, 'The highlights come from the cache.');
    }
}
