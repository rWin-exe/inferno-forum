<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Api\ApiKeys;
use Inferno\Api\ApiScope;
use Inferno\Forum\NodeRepository;
use Inferno\Http\UploadedFile;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;

/**
 * Article forums: threads read like articles, with a cover, a teaser and
 * their reading time, listed as cards. Any thread can become one.
 */
final class ArticleTest extends ForumTestCase
{
    /** The Showcase forum, turned into one for articles. */
    private const int MAGAZINE = 6;

    private const string TEXT = "The first lines say what this is about.\n\n## Packing\n\nTake less with you.\n\n### Shoes\n\nOld ones.\n\n## Walking\n\nSlowly, and with breaks.";

    protected function setUp(): void
    {
        parent::setUp();
        static::$db->update('nodes', ['forum_mode' => 'articles', 'default_sort' => 'created'], ['id' => self::MAGAZINE]);
    }

    public function testAnArticleForumListsItsThreadsAsCards(): void
    {
        [$mira, $jonas] = [$this->memberClient('Mira'), $this->memberClient('Jonas')];
        $mira->get('/forums/' . self::MAGAZINE . '/post-thread')->assertOk()->assertSee('Everything here is an article')->assertDontSee('name="thread_type"');
        [$walk, $cover] = $this->article($mira, 'A long walk', self::TEXT, ['valley.png', 'goat.png']);
        self::assertSame('article', $this->thread($walk)['thread_type']);
        $this->pass();
        $bare = $this->startThread($jonas, 'Without a picture', 'Only words here.', self::MAGAZINE);

        $page = $jonas->follow($jonas->get('/forums/' . self::MAGAZINE))->assertOk()->assertSee('2 articles')->assertSee('Write an article')->assertDontSee('class="thread-row');
        $page->assertSee("/attachments/{$cover}\"")->assertSee('The first lines say what this is about. Take less with you.')->assertSee('1 minute to read')->assertSee('No comments yet');
        // The newest first, though the other one has got a comment since.
        $this->reply($jonas, $walk, 'Lovely.');
        $list = $mira->follow($mira->get('/forums/' . self::MAGAZINE))->assertSee('1 comment')->body();
        self::assertLessThan(strpos($list, '>A long walk'), strpos($list, '>Without a picture'));
        self::assertStringContainsString("/threads/{$walk}/unread\"", $list, 'Comments lead to the first unread one.');

        // Whoever moderates can tick cards like rows.
        $this->adminClient()->get('/forums/' . self::MAGAZINE . '/showcase')->assertOk()->assertSee('name="ids[]" value="' . $bare . '" form="bulk-threads"');
        // Elsewhere, articles are rows like other threads, with a mark.
        $mira->get('/whats-new')->assertOk()->assertSee('<span class="visually-hidden">Article</span>');
    }

    public function testLinksToAnArticleShowItsCoverAndTeaser(): void
    {
        $mira = $this->memberClient('Mira');
        [$walk, $cover] = $this->article($mira, 'A long walk', self::TEXT, ['valley.png']);
        $this->pass();
        $thread = $this->startThread($mira, 'Read this', "http://localhost/threads/{$walk}");
        $page = $mira->follow($mira->get("/threads/{$thread}"))->assertOk();
        $page->assertSee('<div class="link-card link-card--picture">')->assertSee("src=\"/attachments/{$cover}\"")
            ->assertSee('The first lines say what this is about. Take less with you.')->assertSee('Thread in Showcase')->assertSee('No comments yet');
        // Whoever may not see files sees no picture.
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(1, self::MAGAZINE, ['forum.view_attachments' => PermissionValue::Never]);
        $guest = $this->newClient();
        $guest->follow($guest->get("/threads/{$thread}"))->assertOk()->assertSee('<div class="link-card">')->assertDontSee("/attachments/{$cover}");
    }

    public function testAnArticleShowsItsCoverContentsAndComments(): void
    {
        $mira = $this->memberClient('Mira');
        [$walk, $cover] = $this->article($mira, 'A long walk', self::TEXT, ['valley.png']);
        $page = $mira->follow($mira->get("/threads/{$walk}"))->assertOk();
        $page->assertSee('<img class="article__cover" src="/attachments/' . $cover . '"')->assertSee('<a href="#section-packing">Packing</a>')->assertSee('<h2 id="section-packing" data-level="2">Packing</h2>')->assertSee('<h3 id="section-shoes" data-level="3">Shoes</h3>');
        $page->assertSee('<li class="is-nested"><a href="#section-shoes">')->assertSee('id="comments"')->assertSee('Post comment')->assertDontSee('Post reply');
        self::assertStringNotContainsString('class="post__attachments"', $page->body(), 'The cover is not listed as a file again.');

        $page->assertSee('<meta property="og:image" content="http://localhost/attachments/' . $cover . '">')->assertSee('summary_large_image');
        $page->assertSee('<meta name="description" content="The first lines say what this is about.');
        $guest = $this->newClient();
        self::assertSame(
            ['Article', 21, 'PT1M', 0, "http://localhost/attachments/{$cover}", 90, 60],
            $this->structured($guest->follow($guest->get("/threads/{$walk}"))->assertOk()->body()),
        );

        // An image already in the text is not shown twice, but still stands for the article in lists.
        $key = 'n1-6-inline';
        $inline = $this->attach($mira, $key, 'map.png');
        $this->pass();
        $mira->post('/forums/' . self::MAGAZINE . '/post-thread', ['title' => 'With a map', 'message' => "See:\n\n{$inline['markdown']}", 'attachment_key' => $key])->assertRedirect();
        $map = (int) $this->scalar("SELECT id FROM threads WHERE title = 'With a map'");
        $mira->follow($mira->get("/threads/{$map}"))->assertDontSee('article__cover')->assertSee('og:image')->assertDontSee('article__contents');
        $mira->follow($mira->get('/forums/' . self::MAGAZINE))->assertSee("/attachments/{$inline['id']}\"");

        // A cover does not move on its own: a still stands above the text instead.
        static::$db->update('attachments', ['mime' => 'image/gif', 'animated' => true, 'has_thumbnail' => true], ['id' => $cover]);
        $mira->follow($mira->get("/threads/{$walk}"))->assertSee('src="/attachments/' . $cover . '/thumbnail"');
        static::$db->update('attachments', ['mime' => 'image/png', 'animated' => false, 'has_thumbnail' => false], ['id' => $cover]);

        // Whoever may not see files gets no cover, on the page, in the list or in its head.
        $this->app()->container->get(PermissionService::class)->saveEntries(SystemGroup::Registered->value, self::MAGAZINE, ['forum.view_attachments' => PermissionValue::Never]);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $mira->follow($mira->get("/threads/{$walk}"))->assertDontSee('article__cover')->assertDontSee('og:image')->assertSee('<nav class="article__contents"');
        $mira->follow($mira->get('/forums/' . self::MAGAZINE))->assertDontSee("/attachments/{$cover}\"");
    }

    public function testAuthorsChooseTheCoverAndWriteATeaser(): void
    {
        [$mira, $jonas] = [$this->memberClient('Mira'), $this->memberClient('Jonas')];
        [$walk, $valley, $goat] = $this->article($mira, 'A long walk', self::TEXT, ['valley.png', 'goat.png']);
        [$other, $foreign] = $this->article($jonas, 'Another one', 'Text.', ['foreign.png']);
        $mira->get("/threads/{$walk}/article")->assertOk()->assertSee('goat.png')->assertDontSee('foreign.png');

        $mira->post("/threads/{$walk}/article", ['cover' => (string) $goat, 'cover_alt' => 'A goat on a rock', 'teaser' => "Three days,\n one goat."])->assertRedirect("/threads/{$walk}/");
        $mira->follow($mira->get("/threads/{$walk}"))->assertSee('src="/attachments/' . $goat . '" alt="A goat on a rock"')->assertSee('<p class="article__teaser" dir="auto">Three days, one goat.</p>')
            ->assertSee('<meta property="og:image:alt" content="A goat on a rock">')->assertSee('<meta name="description" content="Three days, one goat.">');
        $mira->follow($mira->get('/forums/' . self::MAGAZINE))->assertSee('Three days, one goat.')->assertDontSee("/attachments/{$valley}\"");
        // The page itself says what a feed, an API or a featured card would show.
        self::assertStringContainsString('Three days, one goat.', $jonas->get('/feeds/threads.atom')->assertOk()->body());

        $mira->post("/threads/{$walk}/article", ['cover' => '-1'])->assertRedirect("/threads/{$walk}/");
        $mira->follow($mira->get("/threads/{$walk}"))->assertDontSee('article__cover')->assertDontSee('og:image')->assertSee('goat.png');

        // Someone else's image, a text too long and a word the board filters are refused.
        self::assertArrayHasKey('cover', $mira->postJson("/threads/{$walk}/article", ['cover' => (string) $foreign])->assertStatus(422)->json()['errors']);
        self::assertArrayHasKey('teaser', $mira->postJson("/threads/{$walk}/article", ['teaser' => str_repeat('long ', 80)])->assertStatus(422)->json()['errors']);
        $this->app()->container->get(\Inferno\Settings\Settings::class)->save(['filtered_words' => 'casino']);
        self::assertArrayHasKey('cover_alt', $mira->postJson("/threads/{$walk}/article", ['cover_alt' => 'The best casino'])->assertStatus(422)->json()['errors']);

        // Only whoever may edit the text; what the team changes is on record.
        $jonas->get("/threads/{$walk}/article")->assertStatus(403);
        $jonas->post("/threads/{$walk}/article", ['teaser' => 'Mine now'])->assertStatus(403);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'article_describe'"));
        $this->adminClient()->post("/threads/{$walk}/article", ['cover' => '0', 'teaser' => 'Shorter.'])->assertRedirect();
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'article_describe' AND content_id = ?", [$walk]));

        // A chosen image that is removed later gives way to the first one.
        $mira->post("/threads/{$walk}/article", ['cover' => (string) $goat])->assertRedirect();
        $mira->post("/account/attachments/{$goat}/delete")->assertRedirect();
        $mira->follow($mira->get("/threads/{$walk}"))->assertSee('src="/attachments/' . $valley . '"');
        $mira->get("/threads/{$walk}/article")->assertOk();

        // Threads of other kinds have no such page.
        $this->pass();
        $talk = $this->startThread($jonas, 'Just talking', 'Hello.');
        $jonas->get("/threads/{$talk}/article")->assertStatus(404);
        self::assertSame($other, (int) $this->thread($other)['id']);
    }

    public function testLengthAndOpeningFollowTheText(): void
    {
        $mira = $this->memberClient('Mira');
        $walk = $this->startThread($mira, 'A long walk', 'Short for now.', self::MAGAZINE);
        $post = (int) $this->thread($walk)['first_post_id'];
        $mira->follow($mira->get('/forums/' . self::MAGAZINE))->assertSee('Short for now.')->assertSee('1 minute to read');

        $long = "It grew.\n\n" . str_repeat('One more word after the other, and so on it goes. ', 90);
        $edited = $mira->postJson("/posts/{$post}/edit", ['message' => $long . "\n\n## One\n\n## Two\n\n## Three"])->assertOk()->json();
        self::assertStringContainsString('article__contents', $edited['html'], 'What an edit puts back into the page is the article, too.');
        $mira->follow($mira->get('/forums/' . self::MAGAZINE))->assertSee('It grew. One more word')->assertSee('5 minutes to read');
        self::assertSame(995, (int) $this->scalar('SELECT words FROM articles WHERE thread_id = ?', [$walk]));

        // Putting an earlier version back changes the text as well.
        $version = (int) $this->scalar('SELECT MIN(id) FROM post_revisions WHERE post_id = ?', [$post]);
        $this->adminClient()->post("/posts/{$post}/history/{$version}/restore")->assertRedirect();
        $mira->follow($mira->get('/forums/' . self::MAGAZINE))->assertSee('Short for now.')->assertSee('1 minute to read');
    }

    public function testAnyThreadCanBecomeAnArticle(): void
    {
        $mira = $this->memberClient('Mira');
        $admin = $this->adminClient();
        $guide = $this->startThread($mira, 'How I pack', self::TEXT);
        $trip = $this->startThread($mira, 'My trip', 'It rained.');

        $admin->get("/threads/{$guide}/type")->assertOk()->assertSee('Read like an article');
        $admin->post("/threads/{$guide}/type", ['type' => 'article'])->assertRedirect("/threads/{$guide}/");
        $mira->follow($mira->get("/threads/{$guide}"))->assertSee('<nav class="article__contents"')->assertSee('id="comments"');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'thread_type_article'"));

        // Moving a thread among articles makes it one.
        $admin->post("/threads/{$trip}/moderate", ['action' => 'move', 'node_id' => (string) self::MAGAZINE])->assertRedirect();
        self::assertSame('article', $this->thread($trip)['thread_type']);

        // What was chosen for the cover stays, should it become an article again.
        $mira->post("/threads/{$trip}/article", ['cover' => '-1', 'teaser' => 'Rain, mostly.'])->assertRedirect();
        $admin->post("/threads/{$trip}/type", ['type' => 'discussion'])->assertRedirect();
        $mira->follow($mira->get("/threads/{$trip}"))->assertDontSee('Rain, mostly.')->assertDontSee('id="comments"');
        self::assertStringNotContainsString('Rain, mostly.', $mira->get('/feeds/threads.atom')->body());
        $admin->post("/threads/{$trip}/type", ['type' => 'article'])->assertRedirect();
        $mira->follow($mira->get("/threads/{$trip}"))->assertSee('Rain, mostly.');
    }

    public function testMergingAndDeletingLeaveNothingBehind(): void
    {
        [$mira, $jonas] = [$this->memberClient('Mira'), $this->memberClient('Jonas')];
        $older = $this->startThread($mira, 'The first part', 'It begins.', self::MAGAZINE);
        $this->pass();
        $newer = $this->startThread($jonas, 'The second part', 'It goes on.', self::MAGAZINE);
        foreach ([[$mira, $older, 'Part one.'], [$jonas, $newer, 'Part two.']] as [$author, $thread, $teaser]) {
            $author->post("/threads/{$thread}/article", ['teaser' => $teaser])->assertRedirect();
        }

        // The older text opens the merged thread, so its teaser is the one that stays.
        $admin = $this->adminClient();
        $confirm = $admin->post('/mod/threads', ['ids' => [$older, $newer], 'action' => 'merge'])->location();
        $admin->post($confirm, ['target' => (string) $newer])->assertRedirect();
        self::assertSame([$newer => 'Part one.'], static::$db->pairs('SELECT thread_id, teaser FROM articles'));
        $mira->follow($mira->get("/threads/{$newer}"))->assertSee('Part one.')->assertSee('It begins.');

        $admin->post("/threads/{$newer}/moderate", ['action' => 'delete', 'hard' => '1'])->assertRedirect();
        self::assertNull($this->row('SELECT id FROM threads WHERE id = ?', [$newer]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM articles'));
    }

    public function testTheApiDescribesArticles(): void
    {
        $mira = $this->memberClient('Mira');
        [$walk, $cover] = $this->article($mira, 'A long walk', self::TEXT, ['valley.png']);
        $this->pass();
        $talk = $this->startThread($mira, 'Just talking', 'Hello.');
        $this->pass();
        $mira->post("/threads/{$walk}/article", ['cover' => (string) $cover, 'cover_alt' => 'A valley'])->assertRedirect();
        [$key] = $this->app()->container->get(ApiKeys::class)->create('Test', (int) $this->scalar("SELECT id FROM users WHERE username = 'Mira'"), [ApiScope::Read, ApiScope::Write], 0, 1);
        $api = $this->newClient();
        $headers = ['Authorization' => 'Bearer ' . $key];

        $expected = [
            'teaser' => 'The first lines say what this is about. Take less with you. Old ones. Slowly, and with breaks.',
            'words' => 21,
            'reading_minutes' => 1,
            'cover' => ['url' => "http://localhost/attachments/{$cover}", 'width' => 90, 'height' => 60, 'description' => 'A valley'],
        ];
        self::assertSame($expected, $api->get("/api/v1/threads/{$walk}", $headers)->assertOk()->json()['data']['article']);
        self::assertSame([$expected], array_column($api->get('/api/v1/forums/' . self::MAGAZINE . '/threads', $headers)->assertOk()->json()['data'], 'article'));
        self::assertNull($api->get("/api/v1/threads/{$talk}", $headers)->json()['data']['article']);
        $new = $api->json('POST', '/api/v1/forums/' . self::MAGAZINE . '/threads', ['title' => 'From the API', 'message' => 'Hello again.'], $headers)->assertStatus(201)->json()['data'];
        self::assertSame(['article', 'Hello again.', null], [$new['type'], $new['article']['teaser'], $new['article']['cover']]);
    }

    public function testAForumTurnedIntoOneForArticlesListsTheNewestFirst(): void
    {
        $admin = $this->adminClient();
        $fields = ['title' => 'Journal', 'parent_id' => '0', 'node_type' => 'forum', 'display_order' => '10', 'allow_posting' => '1', 'forum_mode' => 'discussions', 'default_sort' => 'last_post'];
        $admin->post('/admin/nodes/create', $fields)->assertRedirect('/admin/nodes');
        $id = (int) $this->scalar("SELECT id FROM nodes WHERE title = 'Journal'");
        $sorting = fn (): string => (string) $this->node($id)['default_sort'];

        $admin->post("/admin/nodes/{$id}/edit", [...$fields, 'forum_mode' => 'articles'])->assertRedirect('/admin/nodes');
        self::assertSame('created', $sorting());
        // Another order, once chosen, stays.
        $admin->post("/admin/nodes/{$id}/edit", [...$fields, 'forum_mode' => 'articles', 'default_sort' => 'views'])->assertRedirect('/admin/nodes');
        self::assertSame('views', $sorting());
        $admin->post("/admin/nodes/{$id}/edit", [...$fields, 'forum_mode' => 'articles', 'default_sort' => 'created'])->assertRedirect('/admin/nodes');
        $admin->post("/admin/nodes/{$id}/edit", [...$fields, 'forum_mode' => 'discussions', 'default_sort' => 'created'])->assertRedirect('/admin/nodes');
        self::assertSame('last_post', $sorting());
        self::assertSame('Journal', $this->app()->container->get(NodeRepository::class)->find($id)?->title);
    }

    /**
     * An article with these images attached.
     *
     * @param list<string> $images
     * @return list<int> the thread, then its images
     */
    private function article(TestClient $client, string $title, string $text, array $images): array
    {
        $key = 'n1-6-' . md5($title);
        $ids = array_map(fn (string $name): int => $this->attach($client, $key, $name)['id'], $images);
        $client->post('/forums/' . self::MAGAZINE . '/post-thread', ['title' => $title, 'message' => $text, 'attachment_key' => $key])->assertRedirect();
        return [(int) $this->scalar('SELECT id FROM threads WHERE title = ?', [$title]), ...$ids];
    }

    /**
     * @return array{id: int, markdown: string}
     */
    private function attach(TestClient $client, string $key, string $name): array
    {
        $image = imagecreatetruecolor(90, 60);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, crc32($name) & 255, 120, 90));
        $path = (string) tempnam(sys_get_temp_dir(), 'article');
        imagepng($image, $path);
        $file = $client->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => new UploadedFile($path, $name, (int) filesize($path), UPLOAD_ERR_OK)])->assertOk()->json();
        unlink($path);
        return ['id' => (int) $file['id'], 'markdown' => (string) $file['markdown']];
    }

    /**
     * @return list<mixed> type, words, time, comments and image from the page's data for search engines
     */
    private function structured(string $html): array
    {
        self::assertSame(1, preg_match('~<script type="application/ld\+json"[^>]*>(.*?)</script>~s', $html, $found));
        $data = json_decode($found[1], true, flags: JSON_THROW_ON_ERROR);
        $article = array_find($data['@graph'] ?? [$data], static fn (array $part): bool => $part['@type'] === 'Article') ?? [];
        return [$article['@type'] ?? '', $article['wordCount'] ?? 0, $article['timeRequired'] ?? '', $article['commentCount'] ?? null, $article['image']['url'] ?? '', $article['image']['width'] ?? 0, $article['image']['height'] ?? 0];
    }
}
