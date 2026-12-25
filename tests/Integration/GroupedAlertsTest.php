<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

/**
 * Replies to a watched thread, and reactions to a post, share one alert until
 * the member looks: it names the latest member and counts the others.
 */
final class GroupedAlertsTest extends ForumTestCase
{
    public function testRepliesToAWatchedThreadShareOneAlert(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $kenji = $this->memberClient('Kenji');
        $lena = $this->memberClient('Lena');
        $thread = $this->startThread($mira, 'Busy thread');

        $first = $this->reply($jonas, $thread, 'First reply');
        $this->reply($kenji, $thread, 'Second reply');
        $this->reply($lena, $thread, 'Third reply');
        $this->reply($jonas, $thread, 'Jonas again');

        $alerts = $this->alertsOf('Mira', 'reply');
        self::assertCount(1, $alerts);
        $data = json_decode((string) $alerts[0]['data'], true);
        // Jonas replied last; Kenji and Lena are the others, and Jonas counts once.
        self::assertSame('Jonas', $alerts[0]['actor_name']);
        self::assertSame(2, $data['others']);
        // The alert still leads to where reading resumes.
        self::assertSame($first, $data['post_id']);
        self::assertSame(1, (int) $this->scalar("SELECT alerts_unread FROM users WHERE username = 'Mira'"));
        $mira->get('/alerts/popup')->assertOk()->assertSee('Jonas and 2 others replied to the thread “Busy thread”.', false);

        // Once Mira has looked, the next reply starts a new alert.
        $this->reply($kenji, $thread, 'After Mira looked');
        $alerts = $this->alertsOf('Mira', 'reply');
        self::assertCount(2, $alerts);
        self::assertSame('Kenji', $alerts[0]['actor_name']);
        self::assertSame(0, json_decode((string) $alerts[0]['data'], true)['others']);
        $mira->get('/alerts/popup')->assertOk()->assertSee('Kenji replied to the thread “Busy thread”.', false);

        // German, with one other (the list above counts as looked at).
        $this->reply($kenji, $thread, 'One more');
        $this->reply($lena, $thread, 'And the last');
        static::$db->update('users', ['locale' => 'de'], ['username' => 'Mira']);
        $mira->get('/alerts/popup')->assertOk()->assertSee('Lena und 1 weitere Person haben im Thema „Busy thread“ geantwortet.', false);
    }

    public function testReactionsToAPostShareOneAlert(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $kenji = $this->memberClient('Kenji');
        $thread = $this->startThread($mira, 'Liked thread');
        $post = (int) $this->thread($thread)['first_post_id'];
        $like = (string) $this->scalar('SELECT emoji FROM reactions WHERE id = 1');
        $sad = (string) $this->scalar('SELECT emoji FROM reactions WHERE id = 6');

        $jonas->postJson("/posts/{$post}/react", ['reaction_id' => 1])->assertOk();
        $kenji->postJson("/posts/{$post}/react", ['reaction_id' => 6])->assertOk();
        $alerts = $this->alertsOf('Mira', 'reaction');
        self::assertCount(1, $alerts);
        self::assertSame('Kenji', $alerts[0]['actor_name']);
        $data = json_decode((string) $alerts[0]['data'], true);
        self::assertSame(1, $data['others']);
        self::assertSame("{$sad} {$like}", $data['emoji']);
        self::assertSame(1, (int) $this->scalar("SELECT alerts_unread FROM users WHERE username = 'Mira'"));

        // Changing a reaction keeps the one alert.
        $jonas->postJson("/posts/{$post}/react", ['reaction_id' => 6])->assertOk();
        $alerts = $this->alertsOf('Mira', 'reaction');
        self::assertCount(1, $alerts);
        self::assertSame('Jonas', $alerts[0]['actor_name']);
        self::assertSame($sad, json_decode((string) $alerts[0]['data'], true)['emoji']);

        // Taking reactions back takes them out of the alert, and the last one removes it.
        $jonas->postJson("/posts/{$post}/react", ['reaction_id' => 6])->assertOk();
        $alerts = $this->alertsOf('Mira', 'reaction');
        self::assertSame('Kenji', $alerts[0]['actor_name']);
        self::assertSame(0, json_decode((string) $alerts[0]['data'], true)['others']);
        $mira->get('/alerts/popup')->assertOk()->assertSee("Kenji reacted {$sad} to your post in “Liked thread”.", false);
        // Mira has seen it now; a reaction taken back after that removes an alert about one member only.
        $kenji->postJson("/posts/{$post}/react", ['reaction_id' => 6])->assertOk();
        self::assertSame([], $this->alertsOf('Mira', 'reaction'));
        self::assertSame(0, (int) $this->scalar("SELECT alerts_unread FROM users WHERE username = 'Mira'"));

        // Unseen, the last reaction taken back removes the alert and its unread count.
        $jonas->postJson("/posts/{$post}/react", ['reaction_id' => 1])->assertOk();
        self::assertSame(1, (int) $this->scalar("SELECT alerts_unread FROM users WHERE username = 'Mira'"));
        $jonas->postJson("/posts/{$post}/react", ['reaction_id' => 1])->assertOk();
        self::assertSame([], $this->alertsOf('Mira', 'reaction'));
        self::assertSame(0, (int) $this->scalar("SELECT alerts_unread FROM users WHERE username = 'Mira'"));
    }

    public function testReactionsOfIgnoredMembersAreNotCounted(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $kenji = $this->memberClient('Kenji');
        $thread = $this->startThread($mira, 'Quiet thread');
        $post = (int) $this->thread($thread)['first_post_id'];
        static::$db->insert('user_ignores', ['user_id' => $this->userId('Mira'), 'ignored_user_id' => $this->userId('Kenji'), 'created_at' => time()], idColumn: null);

        $jonas->postJson("/posts/{$post}/react", ['reaction_id' => 1])->assertOk();
        $kenji->postJson("/posts/{$post}/react", ['reaction_id' => 1])->assertOk();
        $alerts = $this->alertsOf('Mira', 'reaction');
        self::assertCount(1, $alerts);
        self::assertSame('Jonas', $alerts[0]['actor_name']);
        self::assertSame(0, json_decode((string) $alerts[0]['data'], true)['others'] ?? 0);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function alertsOf(string $username, string $type): array
    {
        return static::$db->select(
            'SELECT a.actor_name, a.data FROM alerts a INNER JOIN users u ON u.id = a.user_id
             WHERE u.username = ? AND a.alert_type = ? ORDER BY a.created_at DESC, a.id DESC',
            [$username, $type],
        );
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }
}
