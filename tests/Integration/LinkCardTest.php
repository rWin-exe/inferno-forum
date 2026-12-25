<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Link\LinkPreviews;
use Inferno\Media\ImageProxyException;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestResponse;
use Inferno\User\IgnoreService;
use Time\Duration;

/** Links on a line of their own as cards: to the board, for each reader, and to pages elsewhere. */
final class LinkCardTest extends ForumTestCase
{
    private const string PAGE = '<title>Baking</title><meta property="og:title" content="How to &lt;b&gt;bake&lt;/b&gt;"><meta name="description" content="Flour and water.">'
        . '<meta property="og:image" content="https://pictures.example.net/bread.jpg">';

    /**
     * @param array<string, mixed> $values
     */
    private function settings(array $values): void
    {
        $this->app()->container->get(Settings::class)->save($values);
    }

    /** What a page shows as cards: each card's title by its address. */
    private function cards(TestClient $client, string $path): array
    {
        $html = $this->page($client, $path)->body();
        preg_match_all('~<a class="link-card__title" href="([^"]*)"[^>]*>([^<]*)</a>~', $html, $m);
        return array_combine($m[1], $m[2]);
    }

    public function testLinksToTheBoardSayWhatTheyLeadTo(): void
    {
        $mira = $this->memberClient('Mira');
        $target = $this->startThread($mira, 'Sourdough & rye', "Feed it **daily**.\n\n||It bubbles||");
        $answer = $this->reply($this->memberClient('Jonas'), $target, 'Mine likes rye flour.');
        $miraId = (int) $this->scalar("SELECT id FROM users WHERE username = 'Mira'");
        $this->pass();
        $links = [
            "http://localhost/threads/{$target}/sourdough-rye",
            "http://localhost/posts/{$answer}",
            "http://localhost/threads/{$target}/x?page=1#post-{$answer}",
            'http://localhost/forums/' . self::GENERAL,
            "http://localhost/members/{$miraId}",
            'http://localhost/search',
            'http://localhost/threads/999999',
        ];
        $thread = $this->startThread($mira, 'Links', implode("\n\n", $links));
        $guest = $this->newClient();
        $page = $this->page($guest, "/threads/{$thread}");
        self::assertSame([
            $links[0] => 'Sourdough &amp; rye',
            $links[1] => 'Sourdough &amp; rye',
            $links[2] => 'Sourdough &amp; rye',
            $links[3] => 'General Discussion',
            $links[4] => 'Mira',
        ], $this->cards($guest, "/threads/{$thread}"));
        $page->assertSee('Feed it daily.')->assertSee('1 reply')->assertSee('Mine likes rye flour.')->assertDontSee('It bubbles');
        // Other pages of the board, and what is not there, stay links.
        $page->assertSee('<p data-link-card><a href="http://localhost/search"')->assertSee('<p data-link-card><a href="http://localhost/threads/999999"');
        // The board asked nobody, and what is stored has no card in it.
        self::assertSame([], $this->pages->fetched);
        self::assertStringNotContainsString('link-card__', (string) $this->scalar('SELECT message_html FROM posts WHERE thread_id = ?', [$thread]));

        $german = $this->newClient()->get("/threads/{$thread}/links", ['Accept-Language' => 'de'])->assertOk();
        $german->assertSee('Thema in Allgemeines')->assertSee('1 Antwort');
    }

    public function testACardShowsNothingItsReaderMayNotSee(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $secret = $this->startThread($mira, 'Quarterly numbers', 'Nobody may read this yet.', 7);
        $hidden = $this->startThread($jonas, 'Will be gone', 'Deleted soon.');
        $this->pass();
        $list = $this->startThread($mira, 'Reading list', "http://localhost/threads/{$secret}\n\nhttp://localhost/threads/{$hidden}\n\nhttp://localhost/forums/7");
        self::assertCount(3, $this->cards($jonas, "/threads/{$list}"));

        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(1, 7, ['forum.view' => PermissionValue::Never]);
        $this->adminClient()->post("/threads/{$hidden}/moderate", ['action' => 'delete']);
        self::assertSame([], $this->cards($this->newClient(), "/threads/{$list}"));
        self::assertSame(['Quarterly numbers', 'Off-Topic'], array_values($this->cards($jonas, "/threads/{$list}")));
        $this->page($this->newClient(), "/threads/{$list}")->assertDontSee('Quarterly')->assertDontSee('Off-Topic</a>');

        // Whoever ignores somebody is not shown their words through a link either.
        $jonasId = (int) $this->scalar("SELECT id FROM users WHERE username = 'Jonas'");
        $miraId = (int) $this->scalar("SELECT id FROM users WHERE username = 'Mira'");
        self::$db->insert('user_ignores', ['user_id' => $jonasId, 'ignored_user_id' => $miraId, 'created_at' => $this->clock->timestamp()], idColumn: null);
        self::assertContains($miraId, $this->app()->container->get(IgnoreService::class)->ignoredIds($jonasId));
        self::assertSame(['Off-Topic'], array_values($this->cards($jonas, "/threads/{$list}?show_ignored=1")));
    }

    public function testPagesElsewhereAreReadInTheBackgroundOnce(): void
    {
        $this->settings(['link_previews' => 'pictures']);
        $this->pages->responses['https://www.example.com/bread?a=1&b=2'] = self::PAGE;
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Bread', "https://www.example.com/bread?a=1&b=2#crust\n\nIn a sentence: https://example.org/other");
        self::assertSame([], $this->pages->fetched, 'Nobody has seen the link yet.');

        // The first reader gets the page at once; the card follows.
        $first = $this->page($mira, "/threads/{$thread}");
        self::assertSame(1, preg_match('~<p data-link-card="(\d+\.[\w-]{22})"><a href="https://www\.example\.com/bread\?a=1&amp;b=2\#crust"~', $first->body(), $m), $first->body());
        self::assertSame(['https://www.example.com/bread?a=1&b=2'], $this->pages->fetched, 'Without the place in the page, and nothing but the line of its own.');
        $answer = $this->newClient()->get('/link-cards?keys=' . $m[1], ['Accept' => 'application/json'])->assertOk()->json();
        self::assertIsArray($answer['cards'] ?? null);
        self::assertStringContainsString('How to &lt;b&gt;bake&lt;/b&gt;', $answer['cards'][$m[1]]);

        $second = $this->page($this->newClient(), "/threads/{$thread}");
        $second->assertSee('<a class="link-card__title" href="https://www.example.com/bread?a=1&amp;b=2#crust" rel="nofollow ugc noopener"')
            ->assertSee('How to &lt;b&gt;bake&lt;/b&gt;')->assertSee('Flour and water.')->assertSee('example.com</span>')->assertSee('src="/proxy/image?')
            ->assertDontSee('src="https://pictures.example.net');
        self::assertCount(1, $this->pages->fetched);

        // Another message with the same link asks nobody.
        $this->pass();
        $this->reply($mira, $thread, 'https://www.example.com/bread?a=1&b=2');
        $this->page($mira, "/threads/{$thread}");
        self::assertCount(1, $this->pages->fetched);

        // Titles and descriptions only.
        $this->settings(['link_previews' => 'text']);
        $this->page($this->newClient(), "/threads/{$thread}")->assertSee('Flour and water.')->assertDontSee('/proxy/image?');
        $this->settings(['link_previews' => 'pictures', 'external_images' => 'consent']);
        $this->page($this->newClient(), "/threads/{$thread}")->assertSee('Flour and water.')->assertDontSee('link-card__picture');
        $this->settings(['link_previews' => 'board']);
        $this->page($this->newClient(), "/threads/{$thread}")->assertDontSee('Flour and water.');
        self::assertSame([], $this->newClient()->get('/link-cards?keys=' . $m[1], ['Accept' => 'application/json'])->json()['cards']);
    }

    public function testKeysOfOtherCardsCannotBeGuessed(): void
    {
        $this->settings(['link_previews' => 'text']);
        self::$db->insert('link_previews', ['url_hash' => str_repeat('a', 64), 'url' => 'https://example.com/', 'title' => 'Found', 'due_at' => $this->clock->timestamp() + 1000]);
        $id = (int) $this->scalar('SELECT MAX(id) FROM link_previews');
        foreach (["{$id}", "{$id}.", "{$id}.AAAAAAAAAAAAAAAAAAAAAA", '', '0.x', 'x,y,,'] as $keys) {
            self::assertSame([], $this->client->get('/link-cards?keys=' . rawurlencode($keys), ['Accept' => 'application/json'])->assertOk()->json()['cards'], $keys);
        }
    }

    public function testPagesThatCannotBeReadStayLinksAndAreTriedLessAndLess(): void
    {
        $this->settings(['link_previews' => 'text']);
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Broken', 'https://example.com/broken');
        $this->page($mira, "/threads/{$thread}");
        self::assertCount(1, $this->pages->fetched);
        $this->page($mira, "/threads/{$thread}")->assertSee('<p data-link-card><a href="https://example.com/broken"');
        foreach ([3_600, 86_400, 7 * 86_400, 30 * 86_400, 30 * 86_400] as $n => $pause) {
            $this->clock->advance(Duration::fromSeconds($pause - 10));
            $this->page($this->newMember('Mira'), "/threads/{$thread}");
            self::assertCount($n + 1, $this->pages->fetched, "Not again before {$pause} seconds.");
            $this->clock->advance(Duration::fromSeconds(10));
            $this->page($this->newMember('Mira'), "/threads/{$thread}");
            self::assertCount($n + 2, $this->pages->fetched, "Again after {$pause} seconds.");
        }
        // One day it is there.
        $this->pages->responses['https://example.com/broken'] = '<title>Repaired</title>';
        $this->clock->advance(Duration::fromSeconds(30 * 86_400));
        $reader = $this->newMember('Mira');
        $this->page($reader, "/threads/{$thread}");
        self::assertSame(['https://example.com/broken' => 'Repaired'], $this->cards($reader, "/threads/{$thread}"));
    }

    public function testWhatIsKnownIsReadAgainAndForgottenWhenThePageIsGone(): void
    {
        $this->settings(['link_previews' => 'text']);
        $this->pages->responses['https://example.com/a'] = '<title>First title</title>';
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Changing', 'https://example.com/a');
        $this->page($mira, "/threads/{$thread}");
        $this->clock->advance(Duration::fromSeconds(29 * 86_400));
        self::assertSame(['First title'], array_values($this->cards($this->newMember('Mira'), "/threads/{$thread}")));
        self::assertCount(1, $this->pages->fetched);

        $this->clock->advance(Duration::fromSeconds(86_400));
        $this->pages->responses['https://example.com/a'] = '<title>Second title</title>';
        self::assertSame(['First title'], array_values($this->cards($this->newMember('Mira'), "/threads/{$thread}")), 'The old card stays while the page is read.');
        self::assertSame(['Second title'], array_values($this->cards($this->newMember('Mira'), "/threads/{$thread}")));

        $this->pages->responses = [];
        $this->clock->advance(Duration::fromSeconds(30 * 86_400));
        foreach ([3_600, 86_400] as $pause) {
            $this->page($this->newMember('Mira'), "/threads/{$thread}");
            self::assertSame(['Second title'], array_values($this->cards($this->newMember('Mira'), "/threads/{$thread}")));
            $this->clock->advance(Duration::fromSeconds($pause));
        }
        $this->page($this->newMember('Mira'), "/threads/{$thread}");
        self::assertSame([], $this->cards($this->newMember('Mira'), "/threads/{$thread}"));

        // What nobody has looked at for months is forgotten.
        $previews = $this->app()->container->get(LinkPreviews::class);
        self::assertSame(0, $previews->prune());
        $this->clock->advance(Duration::fromSeconds(100 * 86_400));
        self::assertSame(1, $previews->prune());
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM link_previews'));
    }

    public function testNoPageIsReadForWhatIsPrivateWaitingOrOld(): void
    {
        $this->settings(['link_previews' => 'text']);
        $this->createMember('Jonas');
        $mira = $this->memberClient('Mira');
        $mira->post('/conversations/add', ['recipients' => 'Jonas', 'title' => 'Psst', 'message' => "https://private.example.com/secret\n\nhttp://localhost/forums/" . self::GENERAL])->assertRedirect('/conversations/');
        $conversation = (int) $this->scalar('SELECT MAX(id) FROM conversations');
        self::assertSame(['http://localhost/forums/' . self::GENERAL => 'General Discussion'], $this->cards($mira, "/conversations/{$conversation}"));
        self::assertSame([], $this->pages->fetched);
        $this->pass();

        $waiting = $this->startThread($mira, 'Waiting', 'https://waiting.example.com/');
        self::$db->update('threads', ['state' => 'moderated'], ['id' => $waiting]);
        $this->countersMayDrift = true;
        $this->page($mira, "/threads/{$waiting}");
        self::assertSame([], $this->pages->fetched);
        self::$db->update('threads', ['state' => 'visible'], ['id' => $waiting]);

        // A guest, or a search engine, reads old threads without making the board ask for anything.
        $this->clock->advance(Duration::fromSeconds(8 * 86_400));
        $this->page($this->newClient(), "/threads/{$waiting}");
        self::assertSame([], $this->pages->fetched);
        $this->page($this->newMember('Mira'), "/threads/{$waiting}");
        self::assertSame(['https://waiting.example.com/'], $this->pages->fetched);
    }

    public function testSitesCanBeLeftOut(): void
    {
        $this->settings(['link_previews' => 'text', 'link_preview_exceptions' => "*.example.com\nhttps://München.example/welcome"]);
        $admin = $this->adminClient();
        $thread = $this->startThread($admin, 'Sites', implode("\n\n", [
            'https://example.com/', 'https://news.example.com/a', 'https://münchen.example/b', 'https://example.org:8443/', 'https://notexample.com/',
        ]));
        $this->page($admin, "/threads/{$thread}");
        self::assertSame(['https://notexample.com/'], $this->pages->fetched);
    }

    public function testTheWordFilterCountsForOtherPagesToo(): void
    {
        $this->settings(['link_previews' => 'text', 'filtered_words' => 'casino']);
        $this->pages->responses['https://example.com/a'] = '<title>Best CASINO bonus</title>';
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Fun', 'https://example.com/a');
        $this->page($mira, "/threads/{$thread}");
        $this->page($mira, "/threads/{$thread}")->assertDontSee('CASINO');
        self::assertCount(1, $this->pages->fetched);
    }

    public function testNobodyCanMakeTheBoardFloodASite(): void
    {
        $this->settings(['link_previews' => 'text']);
        $admin = $this->adminClient();
        $links = static fn (int $from): string => implode("\n\n", array_map(static fn (int $n): string => "https://victim.example/{$n}", range($from, $from + 14)));
        $thread = $this->startThread($admin, 'Many', $links(100));
        $this->page($admin, "/threads/{$thread}");
        self::assertCount(10, $this->pages->fetched, 'Ten links of a message get cards.');
        for ($i = 2; $i <= 5; $i++) {
            $this->pass();
            $this->reply($admin, $thread, $links($i * 100));
        }
        $this->page($admin, "/threads/{$thread}");
        $this->page($admin, "/threads/{$thread}");
        self::assertCount(30, $this->pages->fetched, 'Thirty pages of a site in ten minutes, however many links there are.');
    }

    public function testRepliesAndEditsArriveWithTheirCards(): void
    {
        $mira = $this->memberClient('Mira');
        $target = $this->startThread($mira, 'The target', 'Something to link to.');
        $this->pass();
        $thread = $this->startThread($mira, 'Talk', 'Hello there.');
        $this->pass();
        $reply = $mira->postJson("/threads/{$thread}/reply", ['message' => "http://localhost/threads/{$target}", 'last_page' => '1'])->assertOk()->json();
        $first = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$thread]);
        $edit = $mira->postJson("/posts/{$first}/edit", ['message' => "http://localhost/threads/{$target}"])->assertOk()->json();
        foreach ([$reply, $edit] as $answer) {
            self::assertIsString($answer['html'] ?? null);
            self::assertStringContainsString('link-card__title', $answer['html']);
            self::assertStringContainsString('Something to link to.', $answer['html']);
        }
        $updates = $this->memberClient('Jonas')->get("/threads/{$thread}/updates?after={$first}&render=1", ['Accept' => 'application/json'])->assertOk()->body();
        self::assertStringContainsString('link-card__title', $updates);
    }

    private function page(TestClient $client, string $path): TestResponse
    {
        return $client->follow($client->get($path))->assertOk();
    }

    /** Signs in anew, since a session does not last for months. */
    private function newMember(string $name): TestClient
    {
        $client = $this->newClient();
        $client->login($name, 'Member-pass-' . strlen($name) . '-x')->assertRedirect();
        return $client;
    }
}
