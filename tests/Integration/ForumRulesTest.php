<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Api\ApiKeys;
use Inferno\Api\ApiScope;

/**
 * A forum's own rules, shown where members read and write, accepted before
 * the first message there and again for each new version; and a template
 * that new threads start with.
 */
final class ForumRulesTest extends ForumTestCase
{
    public function testMembersAcceptTheRulesBeforeTheirFirstMessageAndAgainForANewVersion(): void
    {
        $admin = $this->adminClient();
        $this->saveForum($admin, ['rules' => "**Be kind.**\n\nNo advertising.", 'rules_ack' => '1', 'thread_template' => "## What happened\n\n## What I tried"]);
        self::assertSame(1, (int) $this->node(self::GENERAL)['rules_version']);
        self::assertStringContainsString('<strong>Be kind.</strong>', (string) $this->node(self::GENERAL)['rules_html']);

        $mira = $this->memberClient('Mira');
        // Shown open above the threads while they wait to be accepted.
        $mira->follow($mira->get('/forums/' . self::GENERAL))->assertOk()
            ->assertSee('<details class="forum-rules" id="forum-rules" open>')->assertSee('<strong>Be kind.</strong>');
        // The form for a new thread shows them, asks for consent, and starts with the template.
        $mira->get('/forums/' . self::GENERAL . '/post-thread')->assertOk()->assertSee('name="accept_rules"')
            ->assertSee("## What happened\n\n## What I tried")->assertSee('I have read the rules of General Discussion and keep to them.');

        // Without consent, nothing is posted.
        $mira->post('/forums/' . self::GENERAL . '/post-thread', ['title' => 'My first thread here', 'message' => 'Hello everyone'])->assertRedirect();
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM threads WHERE title = 'My first thread here'"));
        $mira->get('/forums/' . self::GENERAL . '/post-thread')->assertSee('Please accept the rules of General Discussion before you write here.');
        $thread = (int) preg_replace('~\D~', '', $mira->post('/forums/' . self::GENERAL . '/post-thread', ['title' => 'My first thread here', 'message' => 'Hello everyone', 'accept_rules' => '1'])
            ->assertRedirect('/threads/')->location());
        self::assertGreaterThan(0, $thread);
        self::assertSame(1, (int) $this->scalar('SELECT version FROM node_rule_acceptances WHERE user_id = (SELECT id FROM users WHERE username = ?)', ['Mira']));

        // Accepted once: no more questions, and the rules fold away.
        $mira->follow($mira->get('/forums/' . self::GENERAL))->assertSee('<details class="forum-rules" id="forum-rules">');
        $mira->follow($mira->get("/threads/{$thread}"))->assertDontSee('name="accept_rules"');
        $this->pass();
        $this->reply($mira, $thread, 'A reply needs no consent again');

        // A correction keeps the version; a change in substance asks again.
        $this->saveForum($admin, ['rules' => "**Be kind.**\n\nNo advertising, please.", 'rules_ack' => '1']);
        self::assertSame(1, (int) $this->node(self::GENERAL)['rules_version']);
        $this->saveForum($admin, ['rules' => "**Be kind.**\n\nNo advertising and no spoilers.", 'rules_ack' => '1', 'rules_again' => '1']);
        self::assertSame(2, (int) $this->node(self::GENERAL)['rules_version']);
        $mira->follow($mira->get("/threads/{$thread}"))->assertSee('name="accept_rules"')->assertSee('no spoilers');
        $refused = $mira->postJson("/threads/{$thread}/reply", ['message' => 'Without reading them'])->assertStatus(422)->json();
        self::assertSame(['accept_rules'], array_keys($refused['errors']));
        $this->pass();
        $mira->postJson("/threads/{$thread}/reply", ['message' => 'Read them again', 'accept_rules' => '1'])->assertOk();

        // Each member accepts for themselves.
        $this->memberClient('Jonas')->get('/forums/' . self::GENERAL . '/post-thread')->assertOk()->assertSee('name="accept_rules"');
    }

    public function testTheApiAsksForTheSameConsent(): void
    {
        $this->saveForum($this->adminClient(), ['rules' => 'Stay on topic.', 'rules_ack' => '1']);
        $this->memberClient('Mira');
        $key = $this->app()->container->get(ApiKeys::class)->create('Test key', (int) $this->scalar("SELECT id FROM users WHERE username = 'Mira'"), [ApiScope::Read, ApiScope::Write], 0, 1)[0];
        $api = $this->newClient();
        $headers = ['Authorization' => 'Bearer ' . $key];
        $refused = $api->json('POST', '/api/v1/forums/' . self::GENERAL . '/threads', ['title' => 'From a bot', 'message' => 'Hello'], $headers)->assertStatus(422)->json();
        self::assertSame(['invalid_input', ['accept_rules']], [$refused['code'], array_keys($refused['errors'])]);
        $api->json('POST', '/api/v1/forums/' . self::GENERAL . '/threads', ['title' => 'From a bot', 'message' => 'Hello', 'accept_rules' => true], $headers)->assertStatus(201);
    }

    public function testRulesWithoutConsentAreOnlyShown(): void
    {
        $this->saveForum($this->adminClient(), ['rules' => 'Please search before asking.']);
        self::assertSame(0, (int) $this->node(self::GENERAL)['rules_ack']);
        $mira = $this->memberClient('Mira');
        $mira->follow($mira->get('/forums/' . self::GENERAL))->assertSee('Please search before asking.')->assertSee('<details class="forum-rules" id="forum-rules">');
        $this->startThread($mira, 'No consent needed');
        // Without rules, nothing is shown at all.
        $this->saveForum($this->adminClient(), []);
        $mira->follow($mira->get('/forums/' . self::GENERAL))->assertDontSee('forum-rules');
    }

    /**
     * @param array<string, string> $fields
     */
    private function saveForum(\Inferno\Tests\Support\TestClient $admin, array $fields): void
    {
        $node = $this->node(self::GENERAL);
        $admin->post('/admin/nodes/' . self::GENERAL . '/edit', [
            'title' => (string) $node['title'], 'description' => (string) $node['description'], 'node_type' => 'forum', 'parent_id' => (string) $node['parent_id'],
            'display_order' => (string) $node['display_order'], 'icon' => (string) $node['icon'], 'link_url' => '', 'allow_posting' => '1', 'count_messages' => '1',
            'default_sort' => 'last_post', 'forum_mode' => 'discussions', ...$fields,
        ])->assertRedirect('/admin/nodes');
    }
}
