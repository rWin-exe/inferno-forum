<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;

/**
 * Saved replies: each moderator's own and those shared with the team,
 * inserted into a reply with the thread's details filled in.
 */
final class SavedRepliesTest extends ForumTestCase
{
    private const int SHOWCASE = 6;

    public function testTheTeamKeepsSavedRepliesAndInsertsThemIntoReplies(): void
    {
        $admin = $this->adminClient();
        $admin->post('/mod/saved-replies', ['title' => 'Welcome', 'message' => 'Welcome, {member}! Glad you found {forum}.', 'shared' => '1'])->assertRedirect('/mod/saved-replies');
        $ken = $this->moderator('Ken');
        // Moderators who do not manage the forums keep their own; they cannot share them.
        $ken->post('/mod/saved-replies', ['title' => 'Off topic', 'message' => 'Please keep to the topic of “{thread}”. — {moderator}', 'shared' => '1'])->assertRedirect('/mod/saved-replies');
        $ken->post('/mod/saved-replies', ['title' => 'Show it off', 'message' => 'Lovely work!', 'node_ids' => [self::SHOWCASE]])->assertRedirect('/mod/saved-replies');
        self::assertSame([['Welcome', 1], ['Off topic', 0], ['Show it off', 0]], array_map(
            static fn (array $row): array => [$row['title'], (int) $row['is_shared']],
            static::$db->select('SELECT title, is_shared FROM saved_replies ORDER BY id'),
        ));

        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'My [first] *post*', 'Hello everyone');
        $page = $ken->follow($ken->get("/threads/{$thread}"))->assertSee('data-saved-replies')->assertSee('>Welcome</a>')->assertSee('>Off topic</a>');
        $page->assertDontSee('>Show it off</a>');
        $welcome = (int) $this->scalar("SELECT id FROM saved_replies WHERE title = 'Welcome'");
        $offTopic = (int) $this->scalar("SELECT id FROM saved_replies WHERE title = 'Off topic'");

        // With JavaScript the editor fetches the text; the thread's details come in as plain text.
        self::assertSame('Please keep to the topic of “My \\[first\\] \\*post\\*”. — Ken', $ken->get("/threads/{$thread}/saved-replies/{$offTopic}")->assertOk()->json()['text']);
        self::assertSame('Welcome, Mira! Glad you found General Discussion.', $ken->get("/threads/{$thread}/saved-replies/{$welcome}")->json()['text']);
        // Without it, the link opens the thread with the text in the reply box.
        self::assertSame(1, preg_match('~href="([^"]+\?saved_reply=' . $welcome . ')#reply"~', $page->body(), $link));
        $ken->get(html_entity_decode($link[1]))->assertOk()->assertSee('Welcome, Mira! Glad you found General Discussion.' . "\n</textarea>");

        // Someone else's own reply, one for another forum, and members: nothing.
        $mod = $this->moderator('Lena');
        $mod->get("/threads/{$thread}/saved-replies/{$offTopic}")->assertStatus(404);
        $mod->get("/threads/{$thread}/saved-replies/{$welcome}")->assertOk();
        $showcase = (int) $this->scalar("SELECT id FROM saved_replies WHERE title = 'Show it off'");
        $ken->get("/threads/{$thread}/saved-replies/{$showcase}")->assertStatus(404);
        $mira->get('/mod/saved-replies')->assertStatus(403);
        $mira->get("/threads/{$thread}/saved-replies/{$welcome}")->assertStatus(404);
        $mira->follow($mira->get("/threads/{$thread}"))->assertDontSee('data-saved-replies');

        // Ken changes his own, not the shared one; whoever manages the forums changes that.
        $ken->get('/mod/saved-replies')->assertOk()->assertSee('Off topic')->assertSee('Welcome');
        $ken->get("/mod/saved-replies/{$welcome}/edit")->assertStatus(403);
        $ken->post("/mod/saved-replies/{$offTopic}/edit", ['title' => 'Stay on topic', 'message' => 'Back to “{thread}”, please.'])->assertRedirect('/mod/saved-replies');
        self::assertSame('Stay on topic', $this->scalar('SELECT title FROM saved_replies WHERE id = ?', [$offTopic]));
        $mod->post("/mod/saved-replies/{$offTopic}/delete")->assertStatus(404);
        $ken->post("/mod/saved-replies/{$offTopic}/delete")->assertRedirect('/mod/saved-replies');
        $admin->post("/mod/saved-replies/{$welcome}/edit", ['title' => 'Hello', 'message' => 'Hi {member}', 'shared' => '1'])->assertRedirect();
        // The administration log has what the team shares, and not what Ken keeps for himself.
        self::assertSame(['saved_reply_create', 'saved_reply_update'], static::$db->column("SELECT action FROM admin_log WHERE target_type = 'saved_reply' ORDER BY id"));
        self::assertStringContainsString('"field":"title","from":"Welcome","to":"Hello"', (string) $this->scalar("SELECT changes FROM admin_log WHERE action = 'saved_reply_update'"));
        // Taking one back for oneself says so, and not what it reads from now on.
        $admin->post("/mod/saved-replies/{$welcome}/edit", ['title' => 'Mine', 'message' => 'For my eyes'])->assertRedirect();
        $entry = $this->row("SELECT changes, target_label FROM admin_log WHERE action = 'saved_reply_update' ORDER BY id DESC LIMIT 1") ?? [];
        self::assertSame('Hello', $entry['target_label']);
        self::assertStringContainsString('"field":"shared"', (string) $entry['changes']);
        self::assertStringNotContainsString('For my eyes', (string) $entry['changes']);
        $admin->post("/mod/saved-replies/{$welcome}/edit", ['title' => 'Hello', 'message' => 'Hi {member}', 'shared' => '1'])->assertRedirect();
        self::assertSame(['Hello', 'Show it off'], static::$db->column('SELECT title FROM saved_replies ORDER BY id'));
    }

    private function moderator(string $name): TestClient
    {
        $this->createMember($name, 'Member-pass-' . strlen($name) . '-x', SystemGroup::Moderator->value);
        $client = $this->newClient();
        $client->login($name, 'Member-pass-' . strlen($name) . '-x')->assertRedirect('/');
        return $client;
    }
}
