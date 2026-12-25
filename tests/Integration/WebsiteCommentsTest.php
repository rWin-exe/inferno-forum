<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Media\FetchFailure;
use Inferno\Media\ImageProxyException;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestResponse;
use Inferno\User\SystemGroup;
use Inferno\Website\Websites;
use Time\Duration;

/** Threads that hold the comments on the pages of other websites. */
final class WebsiteCommentsTest extends ForumTestCase
{
    private const string BLOG = 'https://blog.example';
    private const string PAGE = self::BLOG . '/first-post';

    public function testAPageOfAKnownWebsiteShowsAFrameOnlyThere(): void
    {
        $id = $this->website();
        $frame = $this->frame();
        $frame->assertOk();
        $frame->assertSee('No comments yet.');
        $frame->assertSee('Write the first comment');
        $frame->assertHeader('Cross-Origin-Resource-Policy', 'cross-origin');
        self::assertStringContainsString('frame-ancestors https://blog.example;', (string) $frame->header('Content-Security-Policy'));
        self::assertNull($frame->header('X-Frame-Options'));
        self::assertNull($frame->header('Set-Cookie'));

        // Any other address, and every other page of the board, stays out of frames.
        foreach (['https://other.example/first-post', 'http://blog.example/first-post', 'nonsense', ''] as $address) {
            $refused = $this->frame($address);
            $refused->assertStatus(404);
            $refused->assertSee('This forum has no comments for this address.');
            self::assertStringContainsString("frame-ancestors 'none'", (string) $refused->header('Content-Security-Policy'));
            $refused->assertHeader('X-Frame-Options', 'DENY');
        }
        $home = $this->client->get('/');
        self::assertStringContainsString("frame-ancestors 'none'", (string) $home->header('Content-Security-Policy'));
        $home->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');

        $this->app()->container->get(Websites::class)->update($id, [...self::VALUES, 'node_id' => self::GENERAL, 'user_id' => 1, 'is_active' => false]);
        $this->frame()->assertStatus(404);
    }

    public function testTheFirstWriterStartsTheThread(): void
    {
        $author = $this->createMember('Blogger')->id;
        $this->website(['user_id' => $author]);
        $this->pages->responses[self::PAGE] = self::html('The first post', 'What *happened* on <Monday>', self::BLOG . '/2026/first-post');

        $start = $this->newClient()->post('/embed/start', ['url' => self::PAGE . '?utm_source=mail#comments']);
        $start->assertStatus(303);
        self::assertMatchesRegularExpression('~^/threads/\d+/the-first-post#reply$~', $start->location());
        $thread = $this->row('SELECT * FROM threads ORDER BY id DESC LIMIT 1');
        self::assertSame('The first post', $thread['title']);
        self::assertSame(self::GENERAL, (int) $thread['node_id']);
        self::assertSame($author, (int) $thread['user_id']);
        $first = $this->row('SELECT message, message_html FROM posts WHERE thread_id = ?', [$thread['id']]);
        self::assertStringEndsWith("\n\n" . self::BLOG . '/2026/first-post', (string) $first['message']);
        self::assertStringContainsString('What *happened* on &lt;Monday&gt;', (string) $first['message_html']);

        // Under each of its addresses the page leads to that thread; nothing is opened again.
        foreach ([self::PAGE, self::BLOG . '/2026/first-post', self::BLOG . '/2026/first-post?fbclid=x'] as $address) {
            $again = $this->newClient()->post('/embed/start', ['url' => $address]);
            $again->assertRedirect('/threads/' . $thread['id'] . '/the-first-post');
            $this->newClient()->get('/comments?url=' . rawurlencode($address))->assertRedirect('/threads/' . $thread['id'] . '/the-first-post');
        }
        self::assertCount(1, $this->pages->fetched);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM threads WHERE title = 'The first post'"));
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM website_pages'));

        // The thread says where it belongs.
        $page = $this->client->get('/threads/' . $thread['id'] . '/the-first-post');
        $page->assertSee('Comments on a page of blog.example');
        $page->assertSee('href="' . self::BLOG . '/2026/first-post"');
    }

    public function testOnlyPagesThatShowTheCommentsGetAThread(): void
    {
        $id = $this->website();
        $before = (int) $this->scalar('SELECT COUNT(*) FROM threads');
        $cases = [
            'no-code' => ['<title>A page</title><p>No comments here</p>', 'neither the code'],
            'other-forum' => ['<title>A page</title><script src="https://forum.example/embed/comments.js"></script>', 'neither the code'],
            'no-title' => ['<p>Untitled</p><script src="http://localhost/embed/comments.js"></script>', 'has no title'],
            'gone' => [new ImageProxyException('The server answered 404.', 404), 'could not be opened: The server answered 404.'],
        ];
        $admin = $this->adminClient();
        foreach ($cases as $path => [$answer, $reason]) {
            $this->pages->responses[self::BLOG . '/' . $path] = $answer;
            $visitor = $this->newClient();
            $refused = $visitor->post('/embed/start', ['url' => self::BLOG . '/' . $path]);
            $refused->assertRedirect('/comments?url=');
            $visitor->get($refused->location())->assertSee('could not be opened');
            $admin->get('/admin/websites')->assertSee($reason);
            $admin->get("/admin/websites/{$id}")->assertSee(self::BLOG . '/' . $path);
        }
        self::assertSame($before, (int) $this->scalar('SELECT COUNT(*) FROM threads'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM website_pages'));

        // A plain link is enough, also in markup kept as data; the next success clears the problem.
        $this->pages->responses[self::PAGE] = '<title>Linked</title><script>{"html":"<a href=\"http:\/\/localhost\/comments?url=x\">"}</script>';
        $this->newClient()->post('/embed/start', ['url' => self::PAGE])->assertRedirect('/threads/');
        self::assertNull($this->scalar('SELECT problem_at FROM websites'));
        $this->newClient()->post('/embed/start', ['url' => 'https://other.example/'])->assertStatus(404);
    }

    public function testTheFrameShowsWhatGuestsSee(): void
    {
        $id = $this->commentedThread();
        $member = $this->memberClient('Reader');
        $first = $this->reply($member, $id, 'Nice **article**, thank you.');
        $this->pass();
        $hidden = $this->reply($member, $id, 'Written and taken back');
        $this->adminClient()->post("/posts/{$hidden}/delete", ['reason' => 'No'])->assertStatus(303);

        $frame = $this->frame();
        $frame->assertOk();
        $frame->assertSee('<h1 class="comments-frame__title">1 comment</h1>');
        $frame->assertSee('Nice <strong>article</strong>, thank you.');
        $frame->assertDontSee('Written and taken back');
        $frame->assertSee('href="/threads/' . $id . '/the-first-post#reply"');
        $frame->assertSee('/posts/' . $first);
        self::assertStringContainsString('<base target="_top">', $frame->body());

        // Also for somebody the board knows: a frame never depends on who looks.
        $asAdmin = $this->adminClient()->get(self::frameUrl());
        $asAdmin->assertSee('Nice <strong>article</strong>');
        $asAdmin->assertDontSee('Written and taken back');
        $asAdmin->assertDontSee('Admin</');
        self::assertNull($asAdmin->header('Set-Cookie'));

        // The website may say in which language and on which background it stands.
        $german = $this->newClient()->get(self::frameUrl() . '&language=de&theme=dark');
        $german->assertSee('1 Kommentar</h1>');
        $german->assertSee('<html lang="de" dir="ltr" data-theme="dark"');
        $this->newClient()->get(self::frameUrl() . '&language=xx&theme=pink')->assertSee('<html lang="en" dir="ltr" data-theme="auto"');
    }

    public function testManyCommentsShowTheLatestAndLeadToTheRest(): void
    {
        $id = $this->commentedThread();
        $member = $this->memberClient('Reader');
        for ($i = 1; $i <= 33; $i++) {
            $this->reply($member, $id, "Comment number {$i}.");
            $this->pass();
        }
        $frame = $this->frame();
        $frame->assertSee('33 comments');
        $frame->assertSee('Show 3 earlier comments on the forum');
        $frame->assertDontSee('Comment number 3.');
        $frame->assertSee('Comment number 4.');
        $body = $frame->body();
        self::assertLessThan(strpos($body, 'Comment number 33.'), strpos($body, 'Comment number 4.'));
        self::assertMatchesRegularExpression('~href="/threads/' . $id . '/the-first-post\?page=\d+#reply"~', $body);
    }

    public function testCommentsMembersOnlyMayReadStayOnTheBoard(): void
    {
        $id = $this->commentedThread();
        $this->reply($this->memberClient('Reader'), $id, 'For members only');
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(SystemGroup::Guest->value, self::GENERAL, [Permission::ViewThreads->value => PermissionValue::Never]);

        $frame = $this->frame();
        $frame->assertOk();
        $frame->assertSee('Only members of the forum can read the comments on this page.');
        $frame->assertDontSee('For members only');
        $frame->assertSee('href="/comments?url=' . rawurlencode(self::PAGE) . '"');
        // Whoever may not read the thread learns no title from the address either.
        $start = $this->newClient()->post('/embed/start', ['url' => self::PAGE]);
        self::assertSame("/threads/{$id}#reply", $start->location());
        self::assertSame("/threads/{$id}", $this->newClient()->get('/comments?url=' . rawurlencode(self::PAGE))->location());
    }

    public function testThreadsMovedMergedAndDeleted(): void
    {
        $id = $this->commentedThread();
        $admin = $this->adminClient();
        $target = $this->startThread($admin, 'Everything about Monday', 'One thread for all of it.', self::GENERAL);
        $this->pass();
        $this->reply($admin, $target, 'Comes from the other thread');

        // Out of sight, there is nothing to show and no second thread to start.
        $admin->post("/threads/{$id}/moderate", ['action' => 'delete', 'reason' => 'Later'])->assertStatus(303);
        $this->frame()->assertSee('There are no comments to show for this page.');
        $admin->post("/threads/{$id}/moderate", ['action' => 'restore'])->assertStatus(303);

        $confirm = $admin->post('/mod/threads', ['ids' => [$id, $target], 'action' => 'merge'])->location();
        $admin->post($confirm, ['target' => (string) $target])->assertRedirect("/threads/{$target}");
        self::assertSame($target, (int) $this->scalar('SELECT thread_id FROM website_pages WHERE url = ?', [self::PAGE]));
        $this->frame()->assertSee('Comes from the other thread');

        // Gone for good, the page can get a new one.
        $admin->post("/threads/{$target}/moderate", ['action' => 'delete', 'hard' => '1'])->assertStatus(303);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM website_pages'));
        $this->frame()->assertSee('Write the first comment');
        $this->newClient()->post('/embed/start', ['url' => self::PAGE])->assertRedirect('/threads/');
    }

    public function testAWebsiteCanHaveItsThreadsStartedRightAway(): void
    {
        $this->website(['starts_early' => true]);
        $this->pages->responses[self::PAGE] = self::html('Started early', '');
        $this->frame()->assertSee('No comments yet.');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM threads WHERE title = 'Started early'"));
        self::assertSame(self::PAGE, $this->scalar('SELECT p.message FROM posts p INNER JOIN threads t ON t.id = p.thread_id WHERE t.title = ?', ['Started early']));
        $this->frame()->assertSee('Write a comment');

        // A page that cannot have a thread is not opened again and again.
        $this->pages->responses[self::BLOG . '/no-code'] = '<title>Nothing</title>';
        $this->frame(self::BLOG . '/no-code')->assertOk();
        $this->frame(self::BLOG . '/no-code')->assertOk();
        self::assertSame([self::PAGE, self::BLOG . '/no-code'], $this->pages->fetched);
        $this->clock->advance(Duration::fromMinutes(61));
        $this->frame(self::BLOG . '/no-code')->assertOk();
        self::assertCount(3, $this->pages->fetched);
        // Nor can one visitor have the board open page after page.
        for ($i = 0; $i < 30; $i++) {
            $this->frame(self::BLOG . '/made-up-' . $i)->assertOk();
        }
        self::assertCount(22, $this->pages->fetched);
    }

    public function testStartingIsLimited(): void
    {
        $this->website();
        for ($i = 0; $i < 20; $i++) {
            $this->newClient()->post('/embed/start', ['url' => self::BLOG . '/made-up-' . $i])->assertStatus(303);
        }
        $wait = $this->newClient()->post('/embed/start', ['url' => self::BLOG . '/made-up-21']);
        $wait->assertStatus(429);
        self::assertCount(20, $this->pages->fetched);
        self::assertStringNotContainsString('site-header', $wait->body());
    }

    public function testAClosedBoardAndAPrivateOne(): void
    {
        $id = $this->commentedThread();
        $this->reply($this->memberClient('Reader'), $id, 'Not to be seen now');
        $settings = $this->app()->container->get(Settings::class);
        $settings->save(['board_closed' => true]);
        $closed = $this->frame();
        $closed->assertStatus(503);
        $closed->assertSee('The comments cannot be shown at the moment.');
        self::assertStringContainsString('frame-ancestors https://blog.example', (string) $closed->header('Content-Security-Policy'));
        $this->app()->container->get(Settings::class)->save(['board_closed' => false]);

        $this->app()->container->get(PermissionService::class)->saveEntries(SystemGroup::Guest->value, 0, []);
        $private = $this->frame();
        $private->assertSee('Only members of the forum can read the comments on this page.');
        $private->assertDontSee('Not to be seen now');
    }

    public function testAdministratorsManageWebsites(): void
    {
        $this->createMember('Blogger');
        $admin = $this->adminClient();
        $admin->get('/admin/websites')->assertSee('No website shows comments from this forum yet.');
        $admin->get('/admin/websites/new')->assertSee('value="Admin"');
        $form = ['title' => 'Our blog', 'origins' => "blog.example\nhttps://www.blog.example/", 'node_id' => (string) self::GENERAL, 'member' => 'Blogger', 'is_active' => '1'];

        foreach ([
            [['origins' => ''], 'Please enter at least one address.'],
            [['origins' => 'https://'], 'This is not the address of a website'],
            [['title' => ''], 'Please enter a name of up to 100 characters.'],
            [['node_id' => '1'], 'Please choose a forum.'],
            [['member' => 'Nobody'], 'There is no member with this name.'],
            [['node_id' => (string) self::ANNOUNCEMENTS], 'Blogger may not start threads in “Announcements”.'],
        ] as [$change, $message]) {
            $admin->follow($admin->post('/admin/websites/new', [...$form, ...$change]))->assertSee($message);
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM websites'));

        $website = $admin->post('/admin/websites/new', $form)->location();
        self::assertSame('/admin/websites/' . $this->scalar('SELECT id FROM websites'), $website);
        self::assertSame("https://blog.example\nhttps://www.blog.example", $this->scalar('SELECT origins FROM websites'));
        $page = $admin->get($website);
        $page->assertSee('&lt;script src=&quot;http://localhost/embed/comments.js&quot; async&gt;&lt;/script&gt;');
        $admin->follow($admin->post('/admin/websites/new', [...$form, 'title' => 'Twice']))->assertSee('https://blog.example already belongs to “Our blog”.');

        // A page can be tried before its readers do.
        $from = ['Referer' => 'http://localhost' . $website];
        $this->pages->responses[self::PAGE] = self::html('The first post', '');
        $admin->follow($admin->post($website . '/check', ['page' => self::PAGE]))->assertSee('Its thread would be called “The first post”.');
        $admin->follow($admin->post($website . '/check', ['page' => 'https://other.example/'], $from))->assertSee('This is not the address of a page on this website.');
        $admin->follow($admin->post($website . '/check', ['page' => self::BLOG . '/gone'], $from))->assertSee('The page could not be opened');
        foreach (FetchFailure::cases() as $failure) {
            $this->pages->responses[self::BLOG . '/failing'] = new ImageProxyException('What the log says.', 404, failure: $failure, answered: 503);
            $page = $admin->follow($admin->post($website . '/check', ['page' => self::BLOG . '/failing'], $from));
            $page->assertSee($failure === FetchFailure::Status ? 'The website answered with error 503.' : 'The page could not be opened: ');
            $page->assertDontSee('websites.why_');
            $page->assertDontSee('What the log says.');
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM website_pages'));
        $this->newClient()->post('/embed/start', ['url' => self::PAGE])->assertRedirect('/threads/');
        $admin->follow($admin->post($website . '/check', ['page' => self::PAGE]))->assertSee('This page has its comments in the thread “The first post”.');
        $admin->get($website)->assertSee('Latest pages');

        $admin->post($website, [...$form, 'title' => 'The blog', 'node_id' => '7', 'member' => 'Admin'])->assertRedirect($website);
        $log = $admin->get('/admin/log');
        $log->assertSee('Edited website for comments');
        $log->assertSee('Off-Topic');
        $log->assertSee('Blogger');

        $admin->post($website . '/delete')->assertRedirect('/admin/websites');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM website_pages'));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM threads WHERE title = 'The first post'"));
        $this->frame()->assertStatus(404);
        $this->memberClient('Reader')->get('/admin/websites')->assertStatus(403);
    }

    public function testAForumOrAMemberThatIsGoneIsReported(): void
    {
        $id = $this->website(['node_id' => 7]);
        $this->pages->responses[self::PAGE] = self::html('The first post', '');
        $admin = $this->adminClient();
        $admin->post('/admin/nodes/7/delete')->assertStatus(303);
        self::assertSame(0, (int) $this->scalar('SELECT node_id FROM websites'));
        $this->newClient()->post('/embed/start', ['url' => self::PAGE])->assertRedirect('/comments');
        $admin->get('/admin/websites')->assertSee('The forum for the threads is gone.');
        self::assertSame([], $this->pages->fetched);

        self::$db->update('websites', ['node_id' => self::GENERAL, 'user_id' => 999], ['id' => $id]);
        $this->app()->container->get(\Inferno\Cache\Cache::class)->clear();
        $this->newClient()->post('/embed/start', ['url' => self::PAGE])->assertRedirect('/comments');
        $admin->get('/admin/websites')->assertSee('The member who should start the threads is gone');
    }

    public function testTheScript(): void
    {
        $script = $this->client->get('/embed/comments.js');
        $script->assertOk();
        $script->assertHeader('Content-Type', 'text/javascript; charset=UTF-8');
        $script->assertHeader('Cross-Origin-Resource-Policy', 'cross-origin');
        $script->assertSee('iframe');
        $tag = (string) $script->header('ETag');
        $this->client->get('/embed/comments.js', ['If-None-Match' => 'W/' . $tag])->assertStatus(304);
        $this->client->get('/embed/comments.js', ['If-None-Match' => '"other"'])->assertOk();
    }

    private const array VALUES = ['title' => 'The blog', 'origins' => [self::BLOG], 'starts_early' => false, 'is_active' => true];

    /** @param array{node_id?: int, user_id?: int, starts_early?: bool} $values */
    private function website(array $values = []): int
    {
        return $this->app()->container->get(Websites::class)->create([...self::VALUES, 'node_id' => self::GENERAL, 'user_id' => 1, ...$values]);
    }

    /** A page with its thread, started by its first reader. */
    private function commentedThread(): int
    {
        $this->website();
        $this->pages->responses[self::PAGE] = self::html('The first post', 'What happened on Monday');
        $this->newClient()->post('/embed/start', ['url' => self::PAGE])->assertRedirect('/threads/');
        $this->pass();
        return (int) $this->scalar('SELECT thread_id FROM website_pages WHERE url = ?', [self::PAGE]);
    }

    private function frame(string $address = self::PAGE, ?TestClient $client = null): TestResponse
    {
        return ($client ?? $this->newClient())->get(self::frameUrl($address));
    }

    private static function frameUrl(string $address = self::PAGE): string
    {
        return '/embed/comments?url=' . rawurlencode($address);
    }

    private static function html(string $title, string $description, string $canonical = ''): string
    {
        return '<!doctype html><title>' . htmlspecialchars($title) . ' – The blog</title><meta property="og:title" content="' . htmlspecialchars($title) . '">'
            . '<meta name="description" content="' . htmlspecialchars($description) . '">'
            . ($canonical !== '' ? '<link rel="canonical" href="' . $canonical . '">' : '')
            . '<article>…</article><script src="http://localhost/embed/comments.js" async></script>';
    }
}
