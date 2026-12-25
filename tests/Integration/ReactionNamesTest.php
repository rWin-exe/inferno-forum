<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Tests\Support\TestClient;
use Time\Duration;

/** The line below a post that names who reacted to it. */
final class ReactionNamesTest extends ForumTestCase
{
    /** @var array<string, TestClient> */
    private array $members = [];

    public function testTheLineNamesTheReaderFirstAndThenTheLatest(): void
    {
        [$thread, $post] = $this->post();
        self::assertStringNotContainsString('reaction-summary', $this->newClient()->follow($this->newClient()->get('/threads/' . $thread))->body());

        self::assertSame('You', $this->react('Anna', $post));
        self::assertSame('You and Anna', $this->react('Ben', $post));
        self::assertSame('You, Ben, and Anna', $this->react('Cem', $post));
        self::assertSame('You, Cem, and 2 others', $this->react('Dana', $post));
        $emil = $this->react('Emil', $post);
        self::assertSame('You, Dana, and 3 others', $emil);

        // Each reader has their own line, also guests and the author.
        self::assertSame('You, Emil, and 3 others', $this->line($this->members['Anna'], $thread));
        self::assertSame('Emil, Dana, and 3 others', $this->line($this->newClient(), $thread));
        self::assertSame('Emil, Dana, and 3 others', $this->line($this->members['Author'], $thread));
        self::assertSame('Emil, Dana und 3 weitere', $this->line($this->newClient(), $thread, 'de'));

        // Taken back, the reader is no longer in it.
        self::assertSame('Dana, Cem, and 2 others', $this->react('Emil', $post));
        self::$db->update('users', ['locale' => 'de'], ['username' => 'Dana']);
        self::assertSame('Cem, Ben und Anna', $this->react('Dana', $post));
        self::assertSame('Du, Cem und 2 weitere', $this->react('Dana', $post));
        self::assertSame('Cem, Ben und Anna', $this->react('Dana', $post));
        // Whoever changes their reaction counts as the latest.
        $this->pass();
        self::assertSame('You, Cem, and Ben', $this->react('Anna', $post, reaction: 2));
        self::assertSame('Anna, Cem, and Ben', $this->line($this->newClient(), $thread));
    }

    public function testIgnoredMembersAreOnlyCounted(): void
    {
        [$thread, $post] = $this->post();
        $names = ['Anna', 'Ben', 'Cem'];
        foreach ($names as $name) {
            $this->react($name, $post);
        }
        $reader = $this->memberClient('Reader');
        foreach (['Cem', 'Anna'] as $name) {
            $reader->post('/members/' . (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]) . '/ignore', ['ignore' => '1'])->assertRedirect('/');
        }
        self::assertSame('Ben and 2 others', $this->line($reader, $thread));
        $reader->post('/members/' . (int) $this->scalar("SELECT id FROM users WHERE username = 'Ben'") . '/ignore', ['ignore' => '1']);
        self::assertSame('3', $this->line($reader, $thread));
        // The list itself is the same for everyone.
        $reader->get("/posts/{$post}/reactions")->assertOk()->assertSee('Anna')->assertSee('Ben');
    }

    public function testEachPostOfAPageHasItsOwnLine(): void
    {
        [$thread, $first] = $this->post();
        $second = $this->reply($this->members['Author'], $thread, 'And another.');
        $this->react('Anna', $first);
        $this->react('Ben', $first);
        $this->react('Ben', $second);
        $body = $this->newClient()->get($this->newClient()->get('/threads/' . $thread)->location())->assertOk()->body();
        self::assertSame(['Ben and Anna', 'Ben'], self::lines($body));

        // An erased account's reactions go with it.
        $this->members['Ben']->post('/account/privacy/delete', ['password' => 'Member-pass-3-x']);
        $this->app()->container->get(\Inferno\Privacy\AccountEraser::class)->erase(
            $this->app()->container->get(\Inferno\User\UserRepository::class)->find((int) $this->scalar("SELECT id FROM users WHERE username = 'Ben'")) ?? self::fail('No account'),
        );
        $body = $this->newClient()->get($this->newClient()->get('/threads/' . $thread)->location())->assertOk()->body();
        self::assertSame(['Anna'], self::lines($body));
    }

    /** @return array{0: int, 1: int} a thread and its opening post */
    private function post(): array
    {
        $this->members['Author'] = $this->memberClient('Author');
        $thread = $this->startThread($this->members['Author'], 'Bread ovens', 'Clay or brick?', self::GENERAL);
        return [$thread, (int) $this->thread($thread)['first_post_id']];
    }

    /** Reacts, or takes the reaction back, and returns the line the member then sees. */
    private function react(string $name, int $post, int $reaction = 1): string
    {
        $this->clock->advance(Duration::fromSeconds(2));
        $client = $this->members[$name] ??= $this->memberClient($name);
        $data = $client->post("/posts/{$post}/react", ['reaction_id' => (string) $reaction], ['Accept' => 'application/json'])->assertOk()->json();
        return self::lines(is_string($data['html'] ?? null) ? $data['html'] : '')[0] ?? '';
    }

    private function line(TestClient $client, int $thread, string $language = 'en'): string
    {
        $page = $client->get($client->get('/threads/' . $thread)->location(), ['Accept-Language' => $language])->assertOk();
        return self::lines($page->body())[0] ?? '';
    }

    /** @return list<string> */
    private static function lines(string $html): array
    {
        preg_match_all('~<span class="reaction-summary__names"><span class="visually-hidden">[^<]+</span>([^<]*)</span>~', $html, $found);
        return array_map(static fn (string $text): string => html_entity_decode($text), $found[1]);
    }
}
