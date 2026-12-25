<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;
use Inferno\User\NameCopies;
use Inferno\User\UserService;
use Time\Duration;

final class UsernameChangeTest extends ForumTestCase
{
    private const string MIRA_PASSWORD = 'Member-pass-4-x';

    public function testAMemberRenamesThemselfAndEveryCopyOfTheNameFollows(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $own = $this->startThread($mira, 'Mira writes');
        $post = (int) $this->thread($own)['first_post_id'];
        $mira->postJson("/posts/{$post}/edit", ['message' => 'First post body, edited'])->assertOk();
        $other = $this->startThread($jonas, 'Jonas asks');
        $this->reply($mira, $other, 'Mira answers');
        $mira->post('/conversations/add', ['recipients' => 'Jonas', 'title' => 'Hello', 'message' => 'A private word'])->assertRedirect('/conversations/');
        $miraId = $this->userId('Mira');

        $this->rename($mira, 'Beatrix')->assertRedirect('/account#change-username');
        $mira->get('/account')->assertSee('You are now called Beatrix.');
        self::assertSame('Beatrix', $this->scalar('SELECT username FROM users WHERE id = ?', [$miraId]));

        foreach (NameCopies::COLUMNS as [$table, $column, $idColumn]) {
            self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$table} WHERE {$idColumn} = ? AND {$column} <> ?", [$miraId, 'Beatrix']), "{$table}.{$column}");
        }
        foreach (['posts' => 'username', 'threads' => 'last_post_username', 'nodes' => 'last_post_username', 'post_revisions' => 'username', 'alerts' => 'actor_name', 'conversations' => 'starter_username', 'conversation_messages' => 'username'] as $table => $column) {
            self::assertGreaterThan(0, (int) $this->scalar("SELECT COUNT(*) FROM {$table} WHERE {$column} = 'Beatrix'"), "No {$table}.{$column} to check.");
        }
        self::assertSame(
            ['old_name' => 'Mira', 'new_name' => 'Beatrix', 'changed_by_user_id' => $miraId],
            array_map(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v, $this->row('SELECT old_name, new_name, changed_by_user_id FROM username_changes WHERE user_id = ?', [$miraId]) ?? []),
        );

        $this->newClient()->login('Beatrix', self::MIRA_PASSWORD)->assertRedirect('/');
        $this->newClient()->login('Mira', self::MIRA_PASSWORD)->assertRedirect('/login');
    }

    public function testTheOldNameStaysReservedForAWhileAndMentionsOfItStillReachTheMember(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $this->rename($mira, 'Beatrix')->assertRedirect('/account#change-username');
        $users = $this->app()->container->get(UserService::class);

        self::assertSame('Another member used this name (or one that looks like it) until recently. It stays reserved for them for a while.', $users->validateUsername('MIRA'));
        $this->followRename($jonas, 'Mira')->assertSee('It stays reserved for them for a while.');
        self::assertSame('Jonas', $this->scalar('SELECT username FROM users WHERE id = ?', [$this->userId('Jonas')]));

        // Mentions of the old name still reach her, shown with her new name.
        $thread = $this->startThread($jonas, 'Calling Mira', 'Hello @Mira, are you there?');
        $html = (string) $this->scalar('SELECT message_html FROM posts WHERE id = ?', [(int) $this->thread($thread)['first_post_id']]);
        self::assertStringContainsString('data-user-id="' . $this->userId('Beatrix') . '">@Beatrix</a>', $html);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE user_id = ? AND alert_type = 'mention'", [$this->userId('Beatrix')]));

        // Once the hold is over the name is free, and mentions of it no longer find her.
        $this->clock->advance(Duration::fromHours(24 * 31));
        self::assertNull($users->validateUsername('Mira'));
        $jonas = $this->newClient(); // the old session has expired meanwhile
        $jonas->login('Jonas', 'Member-pass-5-x')->assertRedirect('/');
        $later = $this->startThread($jonas, 'Calling again', 'Hello @Mira?');
        self::assertStringNotContainsString('data-user-id', (string) $this->scalar('SELECT message_html FROM posts WHERE id = ?', [(int) $this->thread($later)['first_post_id']]));
    }

    public function testTheFormerHolderCanTakeTheNameBackAndTheTeamIsNotHeldBack(): void
    {
        $this->app()->container->get(Settings::class)->save(['username_change_days' => 0]);
        $mira = $this->memberClient('Mira');
        $this->memberClient('Jonas');
        $this->rename($mira, 'Beatrix')->assertRedirect('/account#change-username');
        $this->rename($mira, 'Mira')->assertRedirect('/account#change-username');
        self::assertSame('Mira', $this->scalar('SELECT username FROM users WHERE id = ?', [$this->userId('Mira')]));

        // The team decides for itself: an administrator may give a held name to someone else.
        $this->rename($mira, 'Beatrix')->assertRedirect('/account#change-username');
        $jonasId = $this->userId('Jonas');
        $admin = $this->adminClient();
        $admin->post("/admin/members/{$jonasId}", $this->memberForm($jonasId, ['username' => 'Mira']))->assertRedirect("/admin/members/{$jonasId}");
        self::assertSame('Mira', $this->scalar('SELECT username FROM users WHERE id = ?', [$jonasId]));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM username_changes WHERE user_id = ? AND changed_by_user_id = 1', [$jonasId]));
    }

    public function testMembersWaitBetweenTheirOwnChanges(): void
    {
        $jonas = $this->memberClient('Jonas');
        $jonasId = $this->userId('Jonas');

        // A name the team gave does not start the wait…
        $this->adminClient()->post("/admin/members/{$jonasId}", $this->memberForm($jonasId, ['username' => 'Jonathan']))->assertRedirect("/admin/members/{$jonasId}");
        $this->followRename($jonas, 'Joe')->assertSee('You are now called Joe.');

        // …a name the member chose does.
        $page = $this->followRename($jonas, 'Joey');
        $page->assertSee('You can choose a new name again on Feb 14, 2027.')->assertDontSee('name="username"');
        self::assertSame('Joe', $this->scalar('SELECT username FROM users WHERE id = ?', [$jonasId]));

        $this->clock->advance(Duration::fromHours(24 * 30));
        $jonas = $this->newClient(); // the old session has expired meanwhile
        $jonas->login('Joe', 'Member-pass-5-x')->assertRedirect('/');
        $this->followRename($jonas, 'Joey')->assertSee('You are now called Joey.');
    }

    public function testRenamingNeedsARecentConfirmationThePermissionAndAnAllowedName(): void
    {
        $this->app()->container->get(Settings::class)->save(['reserved_usernames' => "webmaster\nsupport"]);
        $mira = $this->memberClient('Mira');
        // Signed in a while ago: confirm first, then send the new name again.
        $this->clock->advance(\Time\Duration::fromMinutes(16));
        $this->rename($mira, 'Beatrix')->assertRedirect('/confirm?return=%2Faccount&resend=1');
        $this->confirmAgain($mira, self::MIRA_PASSWORD);
        $this->followRename($mira, 'Support')->assertSee('This username is reserved.');
        $this->followRename($mira, 'Admin')->assertSee('already taken');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM username_changes'));

        static::$db->execute("DELETE FROM permission_entries WHERE permission = 'general.change_username'");
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $mira->get('/account')->assertOk()->assertDontSee('name="username"');
        $this->rename($mira, 'Beatrix')->assertStatus(403);
    }

    public function testFormerNamesAreForTheMemberAndTheTeamOnly(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $this->rename($mira, 'Beatrix');
        $miraId = $this->userId('Beatrix');
        $profile = "/members/{$miraId}/beatrix";

        $mira->get($profile)->assertSee('Formerly known as Mira');
        $mira->get('/account')->assertSee('Your earlier names:');
        $jonas->get($profile)->assertOk()->assertDontSee('Formerly known as');
        $this->newClient()->get($profile)->assertOk()->assertDontSee('Formerly known as');

        $admin = $this->adminClient();
        $admin->get($profile)->assertSee('Formerly known as Mira');
        $admin->get("/admin/members/{$miraId}")->assertSee('Earlier names')->assertSee('<bdi>Mira</bdi>')->assertSee('<bdi>Beatrix</bdi>')->assertSee('Chosen by the member');
        $admin->get('/admin/members?q=mira')->assertSee('Beatrix');
    }

    public function testEveryStoredNameIsKeptUpToDateAndErased(): void
    {
        $stored = array_values(array_filter(
            $this->databaseColumns(),
            static fn (array $c): bool => preg_match('/(^|_)username$|^actor_name$/', $c[1]) === 1 && $c[0] !== 'users',
        ));
        $covered = array_map(static fn (array $c): array => [$c[0], $c[1]], NameCopies::COLUMNS);
        sort($stored);
        sort($covered);
        self::assertSame($covered, $stored, 'A column keeps a copy of members’ names: add it to NameCopies::COLUMNS (and to AccountEraser).');

        $eraser = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Privacy/AccountEraser.php');
        foreach (NameCopies::COLUMNS as [$table, $column, $idColumn]) {
            self::assertStringContainsString("UPDATE {$table} SET {$idColumn} = 0, {$column} = ?", $eraser, "AccountEraser leaves {$table}.{$column}.");
        }
    }

    private function rename(TestClient $client, string $name): \Inferno\Tests\Support\TestResponse
    {
        $this->pass();
        return $client->post('/account/username', ['username' => $name], ['Referer' => 'http://localhost/account']);
    }

    private function followRename(TestClient $client, string $name): \Inferno\Tests\Support\TestResponse
    {
        return $client->follow($this->rename($client, $name));
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }

    /**
     * The member form as the admin page sends it, with some fields changed.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function memberForm(int $id, array $changes): array
    {
        $row = $this->row('SELECT username, email, state, custom_title, primary_group_id FROM users WHERE id = ?', [$id]) ?? [];
        return [...$row, 'secondary_groups' => [], 'password' => '', ...$changes];
    }
}
