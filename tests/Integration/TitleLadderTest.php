<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\User\TitleLadder;

/**
 * Titles by message count for members without a title of their own, in
 * the groups that use the ladder.
 */
final class TitleLadderTest extends ForumTestCase
{
    public function testMembersClimbTheLadderAsTheyWrite(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/groups/title-ladder', ['ladder' => [
            ['min' => '3', 'title' => 'Regular'],
            ['min' => '', 'title' => ''],
            ['min' => '0', 'title' => 'Newcomer'],
        ]])->assertRedirect();
        self::assertSame(
            [['min_messages' => 0, 'title' => 'Newcomer'], ['min_messages' => 3, 'title' => 'Regular']],
            $this->app()->container->get(TitleLadder::class)->steps(),
        );
        self::assertSame('title_ladder_update', $this->scalar('SELECT action FROM admin_log ORDER BY id DESC LIMIT 1'));
        $changes = json_decode((string) $this->scalar('SELECT changes FROM admin_log ORDER BY id DESC LIMIT 1'), true);
        self::assertSame('title_ladder', $changes[0]['field'] ?? null, 'the log records the ladder as one change');
        self::assertStringContainsString('Regular', (string) ($changes[0]['to'] ?? ''));
        $admin->get('/admin/groups')->assertOk()->assertSee('value="Regular"')->assertSee('Title ladder');

        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Climbing the ladder');
        $url = $this->newClient()->get("/threads/{$thread}")->assertRedirect()->location();
        self::assertSame('Newcomer', self::titleOf($this->newClient()->get($url)->body(), 'Mira'));

        $this->reply($mira, $thread, 'Second message');
        $this->reply($mira, $thread, 'Third message');
        self::assertSame(3, (int) $this->scalar('SELECT message_count FROM users WHERE username = ?', ['Mira']));
        $page = $this->newClient()->get($url)->body();
        self::assertSame('Regular', self::titleOf($page, 'Mira'));
        $miraId = (int) $this->scalar('SELECT id FROM users WHERE username = ?', ['Mira']);
        $profile = $this->newClient()->get("/members/{$miraId}");
        $profile = $profile->status() === 200 ? $profile : $this->newClient()->get((string) $profile->location());
        $profile->assertSee('Regular');
        $this->newClient()->get('/members')->assertSee('Regular');
        $mira->get('/')->assertSee('Regular');

        // Staff groups keep their own titles; a title of one's own always wins.
        $this->reply($admin, $thread, 'A word from the staff');
        self::assertSame('Administrator', self::titleOf($this->newClient()->get($url)->body(), 'Admin', true));
        static::$db->execute("UPDATE users SET custom_title = 'Mountain goat' WHERE id = ?", [$miraId]);
        self::assertSame('Mountain goat', self::titleOf($this->newClient()->get($url)->body(), 'Mira'));
        static::$db->execute("UPDATE users SET custom_title = '' WHERE id = ?", [$miraId]);

        // A group that stops using the ladder shows its own title again.
        $admin->post('/admin/groups/2/edit', ['title' => 'Registered', 'user_title' => 'Member', 'style' => '', 'display_priority' => '100'])->assertRedirect();
        self::assertSame('Member', self::titleOf($this->newClient()->get($url)->body(), 'Mira'));
        self::assertStringContainsString('ladder_titles', (string) $this->scalar("SELECT changes FROM admin_log WHERE action = 'group_update' ORDER BY id DESC LIMIT 1"));
    }

    public function testOnlyACompleteLadderIsSaved(): void
    {
        $admin = $this->adminClient();
        $ladder = $this->app()->container->get(TitleLadder::class);
        $admin->post('/admin/groups/title-ladder', ['ladder' => [['min' => '0', 'title' => 'Newcomer']]])->assertRedirect();

        foreach ([
            [['min' => '10', 'title' => 'One'], ['min' => '10', 'title' => 'Two']],
            [['min' => '10', 'title' => '']],
            [['min' => 'many', 'title' => 'Lots']],
            [['min' => '-1', 'title' => 'Below']],
            [['min' => '10000001', 'title' => 'Too far']],
            [['min' => '5', 'title' => str_repeat('x', 101)]],
            [['min' => ['5'], 'title' => 'Odd']],
            array_map(static fn (int $i): array => ['min' => (string) $i, 'title' => "Step {$i}"], range(0, 30)),
        ] as $rows) {
            $admin->post('/admin/groups/title-ladder', ['ladder' => $rows])->assertRedirect();
            self::assertSame([['min_messages' => 0, 'title' => 'Newcomer']], $ladder->steps(), json_encode($rows, JSON_THROW_ON_ERROR));
        }
        $this->follow($admin, '/admin/groups')->assertSee('at most 30 steps');

        // Saving nothing empties the ladder; members of other groups cannot change it.
        $admin->post('/admin/groups/title-ladder', ['ladder' => [['min' => '', 'title' => '']]])->assertRedirect();
        self::assertSame([], $ladder->steps());
        $this->memberClient('Mira')->post('/admin/groups/title-ladder', ['ladder' => [['min' => '0', 'title' => 'Mine']]]);
        self::assertSame([], $ladder->steps());
    }

    /** The title shown under a member's name in a thread page. */
    private static function titleOf(string $html, string $name, bool $staff = false): string
    {
        $pattern = '~>' . preg_quote($name, '~') . '</a>.*?<span class="user-title" dir="auto">([^<]*)</span>~s';
        self::assertSame(1, preg_match($pattern, $html, $m), "No title for {$name}" . ($staff ? ' (staff)' : ''));
        return html_entity_decode($m[1]);
    }

    private function follow(\Inferno\Tests\Support\TestClient $client, string $uri): \Inferno\Tests\Support\TestResponse
    {
        $response = $client->get($uri);
        return $response->status() === 200 ? $response : $client->get((string) $response->location())->assertOk();
    }
}
