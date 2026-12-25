<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Auth\Totp;
use Inferno\Settings\Settings;
use Time\Duration;

final class SmallGapsTest extends ForumTestCase
{
    public function testUnreadListShowsWhatTheMemberHasNotRead(): void
    {
        $anna = $this->memberClient('Anna');
        $mira = $this->memberClient('Mira');
        $read = $this->startThread($anna, 'Pruning roses in winter');
        $unread = $this->startThread($anna, 'Composting coffee grounds');
        $mira->get("/threads/{$read}/pruning-roses-in-winter")->assertOk();

        $page = $mira->get('/whats-new?tab=unread')->assertOk();
        $page->assertSee('Composting coffee grounds')->assertDontSee('Pruning roses in winter')
            ->assertSee('aria-current="page">' . $this->icon('inbox') . ' Unread</a>')
            ->assertSee('Mark everything read');

        // A reply makes a read thread unread again.
        $this->reply($anna, $read, 'Cut just above an outward bud');
        $mira->get('/whats-new?tab=unread')->assertOk()->assertSee('Pruning roses in winter');

        // Read forum markers count, too.
        $mira->post('/forums/' . self::GENERAL . '/mark-read')->assertRedirect();
        $mira->get('/whats-new?tab=unread')->assertOk()->assertDontSee('Composting coffee grounds')->assertSee('You’re all caught up!');

        $this->reply($anna, $unread, 'Mix them with leaves');
        $mira->post('/forums/mark-read', ['return' => '/whats-new?tab=unread'])->assertRedirect('/whats-new?tab=unread');
        $mira->get('/whats-new?tab=unread')->assertOk()->assertDontSee('Composting coffee grounds');
        // Elsewhere than the board, the form goes home.
        self::assertSame('/', $mira->post('/forums/mark-read', ['return' => 'https://evil.example/'])->location());
        self::assertSame('/', $mira->post('/forums/mark-read', ['return' => '//evil.example/'])->location());

        // Guests have nothing unread: the tab falls back to new threads.
        $this->newClient()->get('/whats-new?tab=unread')->assertOk()->assertDontSee('Mark everything read')->assertSee('Composting coffee grounds');
    }

    public function testNewPostsAreMarkedInTheThread(): void
    {
        $anna = $this->memberClient('Anna');
        $mira = $this->memberClient('Mira');
        $id = $this->startThread($anna, 'Sourdough starters', 'Mine is ten years old');
        $url = "/threads/{$id}/sourdough-starters";
        $mira->get($url)->assertOk()->assertDontSee('id="new-posts"')->assertDontSee('#new-posts');

        $this->clock->advance(Duration::fromMinutes(5));
        $first = $this->reply($anna, $id, 'Feed it twice a day');
        $second = $this->reply($anna, $id, 'Rye flour helps');
        $own = $this->reply($mira, $id, 'Mine died in the fridge');

        $page = $mira->get($url)->assertOk();
        $page->assertSee('<h2 class="new-posts-divider" id="new-posts"><span>New since your last visit</span></h2>')
            ->assertSee('href="#new-posts"')
            ->assertSee('Jump to new posts');
        $body = $page->body();
        // The divider sits right before the first new post; both new posts carry the "New" pill, the reader's own does not.
        self::assertMatchesRegularExpression('~id="new-posts">.*?</h2>\s*<article id="post-' . $first . '"[^>]*class="post is-unread"~s', $body);
        self::assertMatchesRegularExpression('~<article id="post-' . $second . '"[^>]*class="post is-unread"~', $body);
        self::assertMatchesRegularExpression('~<article id="post-' . $own . '"[^>]*class="post"~', $body);
        self::assertSame(2, substr_count($body, '<span class="pill pill--accent">New</span>'));

        // Read now: nothing is new on the next visit.
        $mira->get($url)->assertOk()->assertDontSee('id="new-posts"')->assertDontSee('pill--accent">New<');
        // Guests have read everything.
        $this->newClient()->get($url)->assertOk()->assertDontSee('id="new-posts"');
    }

    public function testNewPostsOnALaterPageAreOfferedAsAJump(): void
    {
        $this->app()->container->get(Settings::class)->save(['posts_per_page' => 5]);
        $anna = $this->memberClient('Anna');
        $mira = $this->memberClient('Mira');
        $id = $this->startThread($anna, 'Long thread about bees');
        foreach (range(2, 5) as $n) {
            $this->reply($anna, $id, "Post number {$n}");
        }
        $mira->get("/threads/{$id}/long-thread-about-bees")->assertOk();
        $this->clock->advance(Duration::fromMinutes(5));
        $this->reply($anna, $id, 'First post on page two');

        $mira->get("/threads/{$id}/long-thread-about-bees")->assertOk()
            ->assertSee('href="/threads/' . $id . '/unread"')
            ->assertSee('Jump to new posts');
    }

    public function testSigningInReturnsToThePage(): void
    {
        $anna = $this->memberClient('Anna');
        $id = $this->startThread($anna, 'Where to buy seeds');
        $guest = $this->newClient();
        $page = $guest->get("/threads/{$id}/where-to-buy-seeds")->assertOk();
        $page->assertSee('href="/login?return=%2Fthreads%2F' . $id . '%2Fwhere-to-buy-seeds"')
            ->assertSee('href="/register?return=%2Fthreads%2F' . $id . '%2Fwhere-to-buy-seeds"');

        $guest->get('/login?return=' . rawurlencode("/threads/{$id}/where-to-buy-seeds"))->assertOk();
        $guest->login('Admin', self::ADMIN_PASSWORD)->assertRedirect("/threads/{$id}/where-to-buy-seeds");

        // The login page itself, the front page and other sites are never the place to return to.
        $this->newClient()->get('/login')->assertOk()->assertSee('href="/login"')->assertDontSee('/login?return=');
        $this->newClient()->get('/')->assertOk()->assertSee('href="/login"');
        $evil = $this->newClient();
        $evil->get('/login?return=' . rawurlencode('//evil.example/x'))->assertOk();
        self::assertSame('/', $evil->login('Admin', self::ADMIN_PASSWORD)->location());
    }

    public function testTheReturnSurvivesTwoStepVerification(): void
    {
        $this->createMember('Ola', 'Member-password-1');
        $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
        $keyring = $this->app()->container->get(\Inferno\Security\Keyring::class);
        static::$db->execute("UPDATE users SET totp_secret = ?, totp_enabled_at = ? WHERE username = 'Ola'", [$keyring->encrypt('totp', $secret), $this->clock->timestamp()]);

        $client = $this->newClient();
        $client->get('/login?return=' . rawurlencode('/members?sort=joined'))->assertOk();
        $client->login('Ola', 'Member-password-1')->assertRedirect('/login/two-factor');
        $this->clock->advance(Duration::fromSeconds(30));
        $client->post('/login/two-factor', ['code' => new Totp()->code($secret, Totp::step($this->clock->timestamp()))])->assertRedirect('/members?sort=joined');
    }

    public function testMemberListCanBeSearchedByName(): void
    {
        $this->countersMayDrift = true; // sets a message count by hand
        $this->createMember('Marigold');
        $this->createMember('Marius');
        $this->createMember('Oscar');
        $this->createMember('Ma_x');
        $mira = $this->memberClient('Mira');

        $page = $mira->get('/members?q=mar')->assertOk();
        $page->assertSee('Marigold')->assertSee('Marius')->assertDontSee('>Oscar<')->assertSee('value="mar"');
        // Case and width are folded as for unique names; "_" and "%" match only themselves.
        $mira->get('/members?q=MAR')->assertOk()->assertSee('Marius');
        $mira->get('/members?q=ma_')->assertOk()->assertSee('Ma_x')->assertDontSee('Marius');
        $mira->get('/members?q=%25')->assertOk()->assertSee('No member’s name starts with “%”.');
        // Sorting keeps the search.
        $mira->get('/members?q=mar&sort=name')->assertOk()->assertSee('href="/members?sort=joined&amp;q=mar"');

        // Suggestions put the exact name first.
        $this->createMember('Mar');
        static::$db->execute("UPDATE users SET message_count = 50 WHERE username = 'Marius'");
        $names = array_column($mira->get('/api/members/suggest?q=mar')->assertOk()->json()['results'], 'username');
        self::assertSame('Mar', $names[0]);
        self::assertSame('Marius', $names[1]);
    }

    private function icon(string $name): string
    {
        return \Inferno\View\icon($name)->toHtml();
    }
}
