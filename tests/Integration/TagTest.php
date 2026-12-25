<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Admin\Maintenance;
use Inferno\Forum\TagService;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Privacy\AccountEraser;
use Inferno\Privacy\DataExporter;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;
use Time\Duration;
use ZipArchive;

/**
 * Tags: adding them to new threads, changing them, tag pages limited to
 * what the visitor may read, following tags, and keeping tags right when
 * threads are merged or removed and members leave.
 */
final class TagTest extends ForumTestCase
{
    private const int INTRODUCTIONS = 3;

    public function testThreadsAreTaggedWhenTheyStart(): void
    {
        $mira = $this->memberClient('Mira');
        $mira->get('/forums/' . self::GENERAL . '/post-thread')->assertOk()->assertSee('name="tags"')->assertSee('Up to 5 tags, separated by commas.');
        $thread = $this->tagged($mira, 'Caching tips', 'PHP, performance,  php , Beginners,');

        self::assertSame(['Beginners', 'performance', 'PHP'], $this->tagsOf($thread));
        $page = $mira->follow($mira->get("/threads/{$thread}"))->assertOk()->assertSee('class="tag-list"')->assertSee('Edit tags');
        $php = $this->tagId('php');
        $page->assertSee('href="/tags/' . $php . '/php"');

        // "php" is the same tag in any spelling; the first spelling stays.
        $this->tagged($this->memberClient('Jonas'), 'Another PHP thread', 'php');
        self::assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM tags'));
        self::assertSame('PHP', $this->scalar('SELECT name FROM tags WHERE id = ?', [$php]));
        self::assertSame(2, (int) $this->scalar('SELECT use_count FROM tags WHERE id = ?', [$php]));

        // Search engines, which come as guests, get the tags as keywords; members' pages do without.
        $guest = $this->newClient();
        $guest->follow($guest->get("/threads/{$thread}"))->assertSee('"keywords":["Beginners","performance","PHP"]');
        $mira->follow($mira->get("/threads/{$thread}"))->assertDontSee('application/ld+json');
    }

    public function testInvalidTagsAreReportedTogetherWithTheOtherFields(): void
    {
        $mira = $this->memberClient('Mira');
        $form = '/forums/' . self::GENERAL . '/post-thread';

        $mira->post($form, ['title' => '', 'message' => 'Body', 'tags' => 'fine, x'])->assertRedirect();
        $mira->get($form)->assertSee('“x” is not a valid tag.')->assertSee('id="title-error"')->assertSee('value="fine, x"');
        $mira->post($form, ['title' => 'Bad tag', 'message' => 'Body', 'tags' => '<script>'])->assertRedirect();
        $mira->post($form, ['title' => 'Too many', 'message' => 'Body', 'tags' => 'one, two, three, four, five, six'])->assertRedirect();
        $mira->get($form)->assertSee('A thread can have at most 5 tags.');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM threads'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM tags'));
    }

    public function testAuthorsAndModeratorsChangeTagsButNobodyElse(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->tagged($mira, 'Retag me', 'first, second');

        $jonas->post("/threads/{$thread}/tags", ['tags' => 'spam'])->assertStatus(403);
        $jonas->follow($jonas->get("/threads/{$thread}"))->assertDontSee('Edit tags');

        $mira->post("/threads/{$thread}/tags", ['tags' => 'second, third'])->assertRedirect("/threads/{$thread}/retag-me");
        self::assertSame(['second', 'third'], $this->tagsOf($thread));
        self::assertSame(0, (int) $this->scalar("SELECT use_count FROM tags WHERE name_key = 'first'"));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM moderation_log'), 'Authors changing their own tags are not logged.');

        // Once the thread is locked only moderators can, and they are logged.
        $admin = $this->adminClient();
        $admin->post("/threads/{$thread}/moderate", ['action' => 'lock'])->assertRedirect();
        $mira->post("/threads/{$thread}/tags", ['tags' => 'mine'])->assertStatus(403);
        $admin->post("/threads/{$thread}/tags", ['tags' => ''])->assertRedirect();
        self::assertSame([], $this->tagsOf($thread));
        self::assertSame(['thread_tags'], static::$db->column("SELECT action FROM moderation_log WHERE action LIKE 'thread_tags'"));
    }

    public function testTagPagesShowOnlyThreadsTheVisitorMayRead(): void
    {
        $admin = $this->adminClient();
        $open = $this->tagged($admin, 'Open to all', 'shared');
        $this->tagged($admin, 'Members only', 'shared, members-only', self::INTRODUCTIONS);
        $gone = $this->tagged($admin, 'Soon deleted', 'shared');
        $this->hideFromGuests(self::INTRODUCTIONS);
        $admin->post("/threads/{$gone}/moderate", ['action' => 'delete', 'reason' => 'Off topic'])->assertRedirect();
        $shared = $this->tagId('shared');
        $membersOnly = $this->tagId('members-only');

        $guest = $this->newClient();
        $guest->get("/tags/{$shared}")->assertStatus(301)->assertRedirect("/tags/{$shared}/shared");
        $guest->get("/tags/{$shared}/shared")->assertOk()->assertSee('Open to all')->assertDontSee('Members only')->assertDontSee('Soon deleted')
            ->assertSee('1 thread')->assertSee('href="/forums/' . self::GENERAL . '/general-discussion"');
        $guest->get("/tags/{$membersOnly}/members-only")->assertStatus(404);
        $guest->get('/tags')->assertOk()->assertSee('shared')->assertDontSee('members-only');
        self::assertSame([], $guest->get('/api/tags/suggest?q=sh')->assertOk()->json()['results']);

        $mira = $this->memberClient('Mira');
        $mira->get("/tags/{$shared}/shared")->assertOk()->assertSee('Members only')->assertSee('2 threads');
        $mira->get('/tags')->assertSee('members-only');
        self::assertSame([['name' => 'shared', 'count' => 2]], $mira->get('/api/tags/suggest?q=SH')->json()['results']);
        $this->newClient()->get('/threads/' . $open . '/open-to-all')->assertOk()->assertSee('href="/tags/' . $shared . '/shared"');
    }

    public function testFollowersHearAboutNewThreadsWithTheTagOnce(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $this->tagged($jonas, 'Where it started', 'php');
        $php = $this->tagId('php');
        $mira->post("/tags/{$php}/follow", ['follow' => '1'])->assertRedirect("/tags/{$php}/php");
        $mira->get("/tags/{$php}/php")->assertSee('aria-pressed="true"');
        $mira->get('/account/watched')->assertSee('Tags you follow')->assertSee('href="/tags/' . $php . '/php"');

        $thread = $this->tagged($jonas, 'Fibers in practice', 'performance, php');
        $alerts = static::$db->select('SELECT alert_type, content_id, data FROM alerts WHERE user_id = ?', [$this->userId('Mira')]);
        self::assertCount(1, $alerts);
        self::assertSame(['tag_thread', $thread, 'php'], [$alerts[0]['alert_type'], (int) $alerts[0]['content_id'], json_decode((string) $alerts[0]['data'], true)['tag']]);
        $mira->get('/alerts')->assertSee('started the thread “Fibers in practice”, tagged php.');

        // Replies do not count, and a forum watch gives the forum's alert instead.
        $this->reply($jonas, $thread, 'More about fibers');
        $mira->post('/forums/' . self::GENERAL . '/watch', ['notify_on' => 'thread']);
        $this->tagged($jonas, 'Generators too', 'PHP');
        self::assertSame(['forum_thread', 'tag_thread'], static::$db->column('SELECT alert_type FROM alerts WHERE user_id = ? ORDER BY alert_type', [$this->userId('Mira')]));

        // Following can be stopped, also from the watched page.
        $mira->post("/tags/{$php}/follow", ['follow' => '0', 'return' => '/account/watched'])->assertRedirect('/account/watched');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM tag_watches'));
    }

    public function testFollowersWhoCannotReadTheThreadHearNothing(): void
    {
        $mira = $this->memberClient('Mira');
        $admin = $this->adminClient();
        $this->tagged($admin, 'Public start', 'roadmap');
        $roadmap = $this->tagId('roadmap');
        $mira->post("/tags/{$roadmap}/follow", ['follow' => '1'])->assertRedirect();
        $this->app()->container->get(PermissionService::class)->saveEntries(SystemGroup::Registered->value, self::INTRODUCTIONS, ['forum.view_threads' => PermissionValue::Never]);
        $this->app()->container->get(PermissionService::class)->rebuildAll();

        $this->tagged($admin, 'Staff plans', 'roadmap', self::INTRODUCTIONS);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM alerts WHERE user_id = ?', [$this->userId('Mira')]));

        // A tag nobody can show the member cannot be followed.
        $this->tagged($admin, 'Hidden only', 'secret-plan', self::INTRODUCTIONS);
        $mira->post('/tags/' . $this->tagId('secret-plan') . '/follow', ['follow' => '1'])->assertStatus(404);
    }

    public function testMergingKeepsTagsAndRemovingThreadsUpdatesCounts(): void
    {
        $mira = $this->memberClient('Mira');
        $kept = $this->tagged($mira, 'Kept thread', 'alpha');
        $merged = $this->tagged($mira, 'Merged thread', 'alpha, beta');
        $admin = $this->adminClient();

        $confirm = $admin->post('/mod/threads', ['ids' => [$kept, $merged], 'action' => 'merge'])->location();
        $admin->post($confirm, ['target' => (string) $kept])->assertRedirect("/threads/{$kept}/");
        self::assertSame(['alpha', 'beta'], $this->tagsOf($kept));
        self::assertSame(['alpha' => 1, 'beta' => 1], $this->useCounts());
        $this->assertTagCountsAreConsistent();

        $admin->post('/posts/' . $this->thread($kept)['first_post_id'] . '/delete', ['hard' => '1'])->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_tags'));
        self::assertSame(['alpha' => 0, 'beta' => 0], $this->useCounts());

        // Unused tags go a day later, unless someone follows them.
        static::$db->insertIgnore('tag_watches', ['user_id' => $this->userId('Mira'), 'tag_id' => $this->tagId('beta'), 'created_at' => $this->clock->timestamp()], ['user_id', 'tag_id']);
        $tags = $this->app()->container->get(TagService::class);
        self::assertSame(0, $tags->pruneUnused());
        $this->clock->advance(Duration::fromSeconds(86_401));
        self::assertSame(1, $tags->pruneUnused());
        self::assertSame(['beta'], static::$db->column('SELECT name FROM tags'));
    }

    public function testAdministratorsRenameMergeAndDeleteTags(): void
    {
        $mira = $this->memberClient('Mira');
        $both = $this->tagged($mira, 'Uses both', 'Javascript, JS');
        $this->tagged($mira, 'Uses one', 'JS');
        $js = $this->tagId('js');
        $mira->post("/tags/{$js}/follow", ['follow' => '1'])->assertRedirect();
        $admin = $this->adminClient();
        $admin->get('/admin/tags')->assertOk()->assertSee('Javascript')->assertSee('JS');
        $admin->get('/admin/tags?q=java')->assertOk()->assertSee('Javascript')->assertDontSee('>JS<');
        $mira->get('/tags')->assertSee('>JS<span');

        // Renaming to another tag's name merges the two, followers included.
        $admin->post("/admin/tags/{$js}/rename", ['name' => 'javascript'])->assertRedirect('/admin/tags');
        $javascript = $this->tagId('javascript');
        self::assertSame(['Javascript' => 2], $this->useCounts());
        self::assertSame(['Javascript'], $this->tagsOf($both));
        self::assertSame($javascript, (int) $this->scalar('SELECT tag_id FROM tag_watches'));
        $mira->get('/tags')->assertDontSee('>JS<span')->assertSee('>Javascript<span');

        // A different spelling of the same name is a plain rename.
        $admin->post("/admin/tags/{$javascript}/rename", ['name' => 'JavaScript'])->assertRedirect();
        self::assertSame(['JavaScript'], $this->tagsOf($both));
        self::assertSame(['tag_merge', 'tag_rename'], static::$db->column("SELECT action FROM admin_log WHERE action LIKE 'tag!_%' ESCAPE '!' ORDER BY id"));

        $admin->post("/admin/tags/{$javascript}/delete")->assertRedirect('/admin/tags');
        foreach (['tags', 'thread_tags', 'tag_watches'] as $table) {
            self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), $table);
        }
        $mira->post("/admin/tags/{$javascript}/delete")->assertStatus(403);
    }

    public function testLeavingMembersKeepTheirTagsWithoutTheirName(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $this->tagged($jonas, 'Jonas starts', 'gardening');
        $miraThread = $this->tagged($mira, 'Mira starts', 'compost');
        $mira->post('/tags/' . $this->tagId('gardening') . '/follow', ['follow' => '1'])->assertRedirect();

        $exporter = $this->app()->container->get(DataExporter::class);
        $path = $exporter->export($this->member('Mira'));
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path) === true);
        self::assertSame('gardening', json_decode((string) $zip->getFromName('followed_tags.json'), true)[0]['tag']);
        $zip->close();
        unlink($path);

        $this->app()->container->get(AccountEraser::class)->erase($this->member('Mira'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM tag_watches'));
        self::assertSame(0, (int) $this->scalar('SELECT user_id FROM thread_tags WHERE thread_id = ?', [$miraThread]));
        self::assertSame(['compost'], $this->tagsOf($miraThread));
    }

    public function testTaggingCanBeTurnedOff(): void
    {
        $this->app()->container->get(Settings::class)->save(['max_tags_per_thread' => 0]);
        $mira = $this->memberClient('Mira');
        $mira->get('/forums/' . self::GENERAL . '/post-thread')->assertOk()->assertDontSee('name="tags"');
        $thread = $this->tagged($mira, 'Untagged', 'ignored');
        self::assertSame([], $this->tagsOf($thread));
        $mira->follow($mira->get("/threads/{$thread}"))->assertDontSee('Add tags');
        $mira->post("/threads/{$thread}/tags", ['tags' => 'later'])->assertStatus(403);
    }

    private function tagged(TestClient $client, string $title, string $tags, int $node = self::GENERAL): int
    {
        $response = $client->post("/forums/{$node}/post-thread", ['title' => $title, 'message' => 'About ' . $title, 'tags' => $tags])->assertRedirect('/threads/');
        preg_match('~/threads/(\d+)~', $response->location(), $m);
        $this->pass();
        return (int) $m[1];
    }

    /**
     * @return list<string>
     */
    private function tagsOf(int $threadId): array
    {
        return array_map(strval(...), static::$db->column(
            'SELECT t.name FROM thread_tags tt INNER JOIN tags t ON t.id = tt.tag_id WHERE tt.thread_id = ? ORDER BY t.name_key',
            [$threadId],
        ));
    }

    /**
     * @return array<string, int> tag name => threads
     */
    private function useCounts(): array
    {
        return array_map(intval(...), static::$db->pairs('SELECT name, use_count FROM tags ORDER BY name_key'));
    }

    private function tagId(string $key): int
    {
        return (int) $this->scalar('SELECT id FROM tags WHERE name_key = ?', [$key]);
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }

    private function member(string $username): \Inferno\User\User
    {
        $user = $this->app()->container->get(UserRepository::class)->find($this->userId($username));
        self::assertNotNull($user);
        return $user;
    }

    private function hideFromGuests(int $nodeId): void
    {
        $this->app()->container->get(PermissionService::class)->saveEntries(SystemGroup::Guest->value, $nodeId, ['forum.view' => PermissionValue::Never]);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
    }

    private function assertTagCountsAreConsistent(): void
    {
        $stored = static::$db->select('SELECT id, use_count FROM tags ORDER BY id');
        $this->app()->container->get(Maintenance::class)->rebuildThreads();
        self::assertEquals(static::$db->select('SELECT id, use_count FROM tags ORDER BY id'), $stored);
    }
}
