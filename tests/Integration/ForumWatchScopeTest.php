<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestResponse;
use Time\Duration;

/**
 * Watching a whole category or a forum with its subforums, and e-mails from a
 * watched forum that pause until the member has been back.
 */
final class ForumWatchScopeTest extends ForumTestCase
{
    public function testACategoryIsWatchedWithAllItsForums(): void
    {
        $category = $this->categoryOf(self::GENERAL);
        $sub = $this->subforum('Garden corner', self::GENERAL);
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');

        $page = $this->open($mira, "/forums/{$category}");
        $page->assertSee('popovertarget="forum-watch"', false);
        // A category always covers its forums, so it offers no choice about them.
        $page->assertDontSee('name="children"', false);
        $mira->follow($mira->post("/forums/{$category}/watch", ['notify_on' => 'thread']))->assertOk()
            ->assertSee('You are watching this category and all its forums.')
            ->assertSee('Watching');
        self::assertTrue((bool) $this->scalar('SELECT include_children FROM node_watches WHERE node_id = ?', [$category]));

        $this->startThread($jonas, 'In the forum itself', 'Body', self::GENERAL);
        $this->startThread($jonas, 'Deeper down', 'Body', $sub);
        self::assertSame(['Deeper down', 'In the forum itself'], $this->forumThreadAlerts('Mira'));

        $mira->get('/account/watched')->assertOk()->assertSee('Whole category');
        $mira->post("/forums/{$category}/watch", ['notify_on' => ''])->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM node_watches'));
    }

    public function testAForumIsWatchedWithItsSubforumsOnlyWhenAsked(): void
    {
        $sub = $this->subforum('Garden corner', self::GENERAL);
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');

        $this->open($mira, '/forums/' . self::GENERAL)->assertSee('name="children"', false);
        // A forum without subforums does not offer them.
        $this->open($mira, "/forums/{$sub}")->assertDontSee('name="children"', false);

        $mira->post('/forums/' . self::GENERAL . '/watch', ['notify_on' => 'thread'])->assertRedirect();
        $this->startThread($jonas, 'Not in the watched forum', 'Body', $sub);
        self::assertSame([], $this->forumThreadAlerts('Mira'));

        $mira->post('/forums/' . self::GENERAL . '/watch', ['notify_on' => 'thread', 'children' => '1'])->assertRedirect();
        $this->startThread($jonas, 'Now covered', 'Body', $sub);
        self::assertSame(['Now covered'], $this->forumThreadAlerts('Mira'));
        $mira->get('/account/watched')->assertOk()->assertSee('With subforums');

        // Replies below reach those who watch every message.
        $kenji = $this->memberClient('Kenji');
        $thread = (int) $this->scalar('SELECT id FROM threads WHERE title = ?', ['Now covered']);
        $mira->post('/forums/' . self::GENERAL . '/watch', ['notify_on' => 'message', 'children' => '1'])->assertRedirect();
        $this->reply($kenji, $thread, 'A reply below');
        self::assertSame(1, (int) $this->scalar(
            "SELECT COUNT(*) FROM alerts a INNER JOIN users u ON u.id = a.user_id WHERE u.username = 'Mira' AND a.alert_type = 'reply' AND a.content_id = ?",
            [$thread],
        ));
    }

    public function testTheClosestWatchDecidesAndIgnoredSubforumsStayQuiet(): void
    {
        $category = $this->categoryOf(self::GENERAL);
        $sub = $this->subforum('Garden corner', self::GENERAL);
        $quiet = $this->subforum('Quiet corner', self::GENERAL);
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');

        // The category by e-mail, one forum in it without, and one forum ignored.
        $mira->post("/forums/{$category}/watch", ['notify_on' => 'thread', 'email' => '1'])->assertRedirect();
        $mira->post("/forums/{$sub}/watch", ['notify_on' => 'thread'])->assertRedirect();
        $mira->post("/forums/{$quiet}/ignore", ['ignore' => '1'])->assertRedirect();

        $this->startThread($jonas, 'Garden news', 'Body', $sub);
        $this->startThread($jonas, 'Whispers', 'Body', $quiet);
        self::assertSame(['Garden news'], $this->forumThreadAlerts('Mira'));
        self::assertSame([], $this->mailsTo('mira@example.test'), 'the forum watched without e-mail decides for its threads');
    }

    public function testEmailsPauseUntilTheMemberHasBeenBack(): void
    {
        $category = $this->categoryOf(self::GENERAL);
        $sub = $this->subforum('Garden corner', self::GENERAL);
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $mira->post("/forums/{$category}/watch", ['notify_on' => 'thread', 'email' => '1'])->assertRedirect();

        $this->startThread($jonas, 'First news', 'Body', self::GENERAL);
        $this->startThread($jonas, 'Second news', 'Body', $sub);
        self::assertCount(1, $this->mailsTo('mira@example.test'), 'one e-mail until Mira has been back');
        self::assertCount(2, $this->forumThreadAlerts('Mira'), 'alerts do not pause');

        // Back in a forum below the category: e-mails resume.
        $this->clock->advance(Duration::fromSeconds(60));
        $this->open($mira, "/forums/{$sub}");
        $this->clock->advance(Duration::fromSeconds(60));
        $this->startThread($jonas, 'Third news', 'Body', self::GENERAL);
        self::assertCount(2, $this->mailsTo('mira@example.test'));

        // Reading a thread below counts as being back too.
        $thread = $this->startThread($jonas, 'Fourth news', 'Body', $sub);
        self::assertCount(2, $this->mailsTo('mira@example.test'));
        $this->clock->advance(Duration::fromSeconds(60));
        $this->open($mira, "/threads/{$thread}");
        $this->clock->advance(Duration::fromSeconds(60));
        $this->startThread($jonas, 'Fifth news', 'Body', $sub);
        self::assertCount(3, $this->mailsTo('mira@example.test'));
    }

    public function testEmailsNameWhatIsWatchedAndLeadBackToIt(): void
    {
        $category = $this->categoryOf(self::GENERAL);
        $categoryTitle = (string) $this->scalar('SELECT title FROM nodes WHERE id = ?', [$category]);
        $forumTitle = (string) $this->scalar('SELECT title FROM nodes WHERE id = ?', [self::GENERAL]);
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $mira->post("/forums/{$category}/watch", ['notify_on' => 'message', 'email' => '1'])->assertRedirect();

        $thread = $this->startThread($jonas, 'Seedlings', 'Body', self::GENERAL);
        $mails = $this->mailsTo('mira@example.test');
        self::assertCount(1, $mails);
        self::assertStringContainsString("Jonas started the thread “Seedlings” in {$forumTitle}.", $mails[0]->text);
        self::assertStringContainsString("because you watch “{$categoryTitle}”", $mails[0]->text);
        self::assertStringContainsString("/forums/{$category}", $mails[0]->text, 'the way out leads to the watched category');

        // Back for a look, then a reply: the reply e-mail says where it is and why it came.
        $this->clock->advance(Duration::fromSeconds(60));
        $this->open($mira, "/forums/{$category}");
        $this->clock->advance(Duration::fromSeconds(60));
        $this->reply($jonas, $thread, 'Water them daily');
        $mails = $this->mailsTo('mira@example.test');
        self::assertCount(2, $mails);
        self::assertSame('New reply in “Seedlings”', $mails[1]->subject);
        self::assertStringContainsString("Jonas replied to the thread “Seedlings” in {$forumTitle}.", $mails[1]->text);
        self::assertStringContainsString("because you watch “{$categoryTitle}”", $mails[1]->text);
        self::assertStringNotContainsString('that you are watching', $mails[1]->text);
    }

    public function testSummariesCoverWatchedCategoriesAndSubforums(): void
    {
        $category = $this->categoryOf(self::GENERAL);
        $sub = $this->subforum('Garden corner', self::GENERAL);
        $quiet = $this->subforum('Quiet corner', self::GENERAL);
        $muted = $this->subforum('Muted corner', self::GENERAL);
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $mira->post('/account/notifications', ['email_frequency' => 'daily', 'alerts' => ['reply']]);
        $mira->post("/forums/{$category}/watch", ['notify_on' => 'thread', 'email' => '1'])->assertRedirect();
        $mira->post("/forums/{$muted}/watch", ['notify_on' => 'thread'])->assertRedirect();
        $mira->post("/forums/{$quiet}/ignore", ['ignore' => '1'])->assertRedirect();
        // The summary covers what came after the member chose summaries.
        $this->clock->advance(Duration::fromSeconds(60));

        $this->startThread($jonas, 'Up top', 'Body', self::GENERAL);
        $this->startThread($jonas, 'Down below', 'Body', $sub);
        $this->startThread($jonas, 'Never mind', 'Body', $quiet);
        $this->startThread($jonas, 'Alerts only', 'Body', $muted);
        self::assertSame([], $this->mailsTo('mira@example.test'));

        $this->clock->advance(Duration::fromSeconds(86_400));
        $this->app()->container->get(\Inferno\Notification\DigestService::class)->run();
        $this->app()->container->get(\Inferno\Queue\JobRunner::class)->run(10, 5.0);
        $mails = $this->mailsTo('mira@example.test');
        self::assertCount(1, $mails);
        self::assertStringContainsString('Up top', $mails[0]->text);
        self::assertStringContainsString('Down below', $mails[0]->text);
        self::assertStringNotContainsString('Never mind', $mails[0]->text, 'an ignored forum stays out');
        self::assertStringNotContainsString('Alerts only', $mails[0]->text, 'the closest watch has no e-mails');
    }

    private function categoryOf(int $forumId): int
    {
        $category = (int) $this->scalar('SELECT parent_id FROM nodes WHERE id = ?', [$forumId]);
        self::assertSame('category', $this->scalar('SELECT node_type FROM nodes WHERE id = ?', [$category]));
        return $category;
    }

    private function subforum(string $title, int $parent): int
    {
        $this->adminClient()->post('/admin/nodes/create', [
            'title' => $title, 'description' => '', 'node_type' => 'forum', 'parent_id' => (string) $parent,
            'display_order' => '10', 'icon' => '', 'link_url' => '', 'forum_mode' => 'discussions', 'default_sort' => 'last_post',
            'allow_posting' => '1', 'count_messages' => '1',
        ])->assertRedirect('/admin/nodes');
        return (int) $this->scalar('SELECT id FROM nodes WHERE title = ?', [$title]);
    }

    /**
     * @return list<string>
     */
    private function forumThreadAlerts(string $username): array
    {
        $titles = array_map(
            static fn (array $row): string => (string) (json_decode((string) $row['data'], true)['title'] ?? ''),
            static::$db->select(
                "SELECT a.data FROM alerts a INNER JOIN users u ON u.id = a.user_id WHERE u.username = ? AND a.alert_type = 'forum_thread'",
                [$username],
            ),
        );
        sort($titles);
        return $titles;
    }

    /**
     * @return list<\Inferno\Mail\Message>
     */
    private function mailsTo(string $address): array
    {
        return array_values(array_filter($this->mail->messages, static fn (\Inferno\Mail\Message $m): bool => $m->to === $address));
    }

    private function open(TestClient $client, string $uri): TestResponse
    {
        return $client->follow($client->get($uri))->assertOk();
    }
}
