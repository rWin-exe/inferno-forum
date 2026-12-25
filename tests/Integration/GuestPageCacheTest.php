<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Cache\GuestPageCache;
use Inferno\Cache\GuestPageVersion;
use Inferno\Http\Request;
use Inferno\I18n\LocaleNegotiator;
use Inferno\Kernel\Application;
use Inferno\Kernel\Clock;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestResponse;
use Time\Duration;

/**
 * The page cache for guests: who is served from it, what each guest still
 * gets of their own, what is kept, and how changes reach guests.
 */
final class GuestPageCacheTest extends ForumTestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/inferno-pages-' . bin2hex(random_bytes(6));
        parent::setUp();
        // Long enough that moving past the flood interval does not let pages expire.
        $this->app()->container->get(Settings::class)->save(['guest_cache_seconds' => 600]);
    }

    protected function tearDown(): void
    {
        if (!str_starts_with($this->directory, sys_get_temp_dir() . '/inferno-pages-')) {
            parent::tearDown();
            return;
        }
        foreach (glob($this->directory . '/*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->directory . '/*') ?: [] as $directory) {
            rmdir($directory);
        }
        @rmdir($this->directory);
        parent::tearDown();
    }

    protected function prepare(Application $app): Application
    {
        // Outside production the cache is off; here it is on, in a directory of the test's own.
        $c = $app->container;
        $c->instance(GuestPageCache::class, new GuestPageCache($this->directory, true, $c->get(Settings::class), $c->get(GuestPageVersion::class), $c->get(LocaleNegotiator::class), $c->get(Clock::class)));
        return $app;
    }

    public function testAPageKeptForGuestsLastsOnlyUntilANoticeStartsOrEnds(): void
    {
        $admin = $this->adminClient();
        $at = fn (int $offset): string => gmdate('Y-m-d\TH:i', $this->clock->timestamp() + $offset);
        $admin->post('/admin/notices/create', ['message' => 'Doors open at noon', 'style' => 'info', 'audience' => 'guests', 'active' => '1', 'starts_at' => $at(120), 'ends_at' => $at(300)])->assertRedirect('/admin/notices');
        $guest = $this->newClient();
        self::assertSame('miss', $guest->get('/')->assertOk()->assertDontSee('Doors open at noon')->header('X-Inferno-Cache'));
        self::assertSame('hit', $this->newClient()->get('/')->assertDontSee('Doors open at noon')->header('X-Inferno-Cache'));

        // Kept for ten minutes, the page still ends when the notice starts, and again when it ends.
        $this->clock->advance(Duration::fromSeconds(120));
        self::assertSame('miss', $this->newClient()->get('/')->assertSee('Doors open at noon')->header('X-Inferno-Cache'));
        $this->clock->advance(Duration::fromSeconds(60));
        self::assertSame('hit', $this->newClient()->get('/')->assertSee('Doors open at noon')->header('X-Inferno-Cache'));
        $this->clock->advance(Duration::fromSeconds(120));
        self::assertSame('miss', $this->newClient()->get('/')->assertDontSee('Doors open at noon')->header('X-Inferno-Cache'));
    }

    public function testGuestsShareAPageButEachGetsTheirOwnTokenAndNonce(): void
    {
        $thread = $this->startThread($this->memberClient('Mira'), 'Cached for guests', 'Hello guests');
        $url = "/threads/{$thread}/cached-for-guests";

        $first = $this->newClient()->get($url)->assertOk();
        self::assertSame('miss', $first->header('x-inferno-cache'));

        $guest = $this->newClient();
        $second = $guest->get($url)->assertOk()->assertSee('Hello guests');
        self::assertSame('hit', $second->header('x-inferno-cache'));

        // A token of its own, which its forms are accepted with.
        self::assertNotSame(self::token($first), self::token($second));
        $guest->post('/language', ['locale' => 'de'])->assertRedirect();

        // The script nonce of this response, in the page and in the policy.
        self::assertSame(1, preg_match("/'nonce-([A-Za-z0-9_-]+)'/", (string) $second->header('content-security-policy'), $m));
        self::assertStringContainsString('nonce="' . $m[1] . '"', $second->body());
        preg_match("/'nonce-([A-Za-z0-9_-]+)'/", (string) $first->header('content-security-policy'), $old);
        self::assertStringNotContainsString($old[1], $second->body());

        // A view from the cache still counts, and the guest shows up as online.
        self::assertSame(2, (int) $this->scalar('SELECT view_count FROM threads WHERE id = ?', [$thread]));
        self::assertSame('thread', $this->scalar("SELECT route FROM visitor_activity WHERE visitor_key LIKE 'g:%'"));

        // HEAD gets the headers only.
        $head = $this->app()->handle(Request::create('HEAD', $url));
        self::assertSame(['hit', ''], [$head->headers->get('X-Inferno-Cache'), $head->content]);
    }

    public function testMembersAndGuestsWithASessionGetPagesOfTheirOwn(): void
    {
        $thread = $this->startThread($this->memberClient('Mira'), 'Members see their own');
        $url = "/threads/{$thread}/members-see-their-own";
        $this->newClient()->get($url)->assertOk();

        $member = $this->memberClient('Jonas');
        $page = $member->get($url)->assertOk();
        self::assertNull($page->header('x-inferno-cache'));
        $page->assertSee('Jonas');

        // A guest who chose a language has a session, and is no longer served from the cache.
        $guest = $this->newClient();
        $guest->post('/language', ['locale' => 'de'])->assertRedirect();
        self::assertNull($guest->get($url)->header('x-inferno-cache'));
    }

    public function testOnlyPlainAddressesOfPagesThatAllowItAreKept(): void
    {
        $thread = $this->startThread($this->memberClient('Mira'), 'Plain addresses');
        $guest = $this->newClient();

        self::assertSame('miss', $guest->get('/whats-new')->header('x-inferno-cache'));
        self::assertSame('hit', $guest->get('/whats-new')->header('x-inferno-cache'));
        self::assertNull($guest->get("/threads/{$thread}/plain-addresses?sort=made-up")->header('x-inferno-cache'));
        self::assertNull($guest->get("/threads/{$thread}/plain-addresses?page=x")->header('x-inferno-cache'));
        self::assertNull($guest->get("/threads/0{$thread}/plain-addresses")->header('x-inferno-cache'));
        // A made-up host shares the entry of the board's own address rather than making a new one.
        self::assertSame('miss', $guest->get("/threads/{$thread}/plain-addresses")->header('x-inferno-cache'));
        self::assertSame('hit', $guest->get("http://made-up.example/threads/{$thread}/plain-addresses")->header('x-inferno-cache'));
        self::assertNull($guest->get('/search?q=plain')->header('x-inferno-cache'));
        self::assertNull($guest->get('/login')->header('x-inferno-cache'));
        // Error pages are not kept.
        $guest->get('/threads/999999/missing')->assertStatus(404);
        self::assertNull($guest->get('/threads/999999/missing')->header('x-inferno-cache'));
        // Redirects to the canonical address neither.
        self::assertNull($guest->get("/threads/{$thread}/wrong-slug")->header('x-inferno-cache'));
    }

    public function testGuestsGetPagesInTheirBrowsersLanguage(): void
    {
        $german = ['Accept-Language' => 'de-DE,de;q=0.9'];
        self::assertSame('miss', $this->newClient()->get('/', $german)->header('x-inferno-cache'));
        self::assertSame('miss', $this->newClient()->get('/', ['Accept-Language' => 'en-GB'])->header('x-inferno-cache'));
        $page = $this->newClient()->get('/', $german);
        self::assertSame('hit', $page->header('x-inferno-cache'));
        $page->assertSee('<html lang="de"');
    }

    public function testStaffChangesShowAtOnceAndNewPostsWithinTheLifetime(): void
    {
        $thread = $this->startThread($this->memberClient('Mira'), 'Changing thread');
        $url = "/threads/{$thread}/changing-thread";
        $this->newClient()->get($url)->assertOk();

        // A new reply reaches guests once the kept page expires.
        $this->reply($this->memberClient('Jonas'), $thread, 'A fresh reply');
        $this->newClient()->get($url)->assertDontSee('A fresh reply');
        $this->clock->advance(Duration::fromSeconds(601));
        $this->newClient()->get($url)->assertSee('A fresh reply');
        self::assertSame('hit', $this->newClient()->get($url)->header('x-inferno-cache'));

        // A moderator's action shows at once.
        $this->adminClient()->post("/threads/{$thread}/moderate", ['action' => 'delete', 'reason' => 'Spam'])->assertRedirect();
        $this->newClient()->get($url)->assertStatus(404);

        // So does closing the board.
        $this->newClient()->get('/')->assertOk();
        $this->app()->container->get(Settings::class)->save(['board_closed' => true]);
        $this->newClient()->get('/')->assertStatus(503);
    }

    public function testTheCacheCanBeSwitchedOffAndOldPagesArePruned(): void
    {
        $this->newClient()->get('/')->assertOk();
        $files = glob($this->directory . '/*/*.html') ?: [];
        self::assertCount(1, $files);

        touch($files[0], $this->clock->timestamp() - 601);
        self::assertSame(1, $this->app()->container->get(GuestPageCache::class)->prune());
        self::assertSame([], glob($this->directory . '/*/*.html'));

        $this->app()->container->get(Settings::class)->save(['guest_cache_seconds' => 0]);
        self::assertNull($this->newClient()->get('/')->header('x-inferno-cache'));
        self::assertSame([], glob($this->directory . '/*/*.html'));
    }

    private static function token(TestResponse $response): string
    {
        preg_match('/<meta name="csrf-token" content="([^"]+)"/', $response->body(), $m);
        return $m[1] ?? '';
    }
}
