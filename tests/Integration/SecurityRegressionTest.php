<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Http\UploadedFile;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Tests\Support\TestClient;
use Inferno\User\UserRepository;

/**
 * Regression tests for issues found in the security review.
 */
final class SecurityRegressionTest extends ForumTestCase
{
    /** @var list<string> */
    private array $temporary = [];

    #[\Override]
    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->temporary, is_file(...)));
        parent::tearDown();
    }

    public function testDelegatedMemberManagersCannotEscalateOrTakeOverAdministrators(): void
    {
        $manager = $this->delegate('Mira', ['admin.access', 'admin.members']);
        $miraId = $this->userId('Mira');
        $this->memberClient('Jonas');
        $jonasId = $this->userId('Jonas');
        $adminHash = (string) $this->scalar('SELECT password_hash FROM users WHERE id = 1');

        // Joining the Administrators group (directly or as a secondary group) is refused.
        $manager->post("/admin/members/{$jonasId}", $this->memberForm('Jonas', primary: 3))->assertRedirect();
        $manager->post("/admin/members/{$jonasId}", $this->memberForm('Jonas', secondary: [3]))->assertRedirect();
        self::assertSame(2, (int) $this->scalar('SELECT primary_group_id FROM users WHERE id = ?', [$jonasId]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM user_group_members WHERE user_id = ? AND group_id = 3', [$jonasId]));

        // The administrator's account (password, two-step verification) and the delegate's own account are off limits.
        $manager->post('/admin/members/1', $this->memberForm('Admin', primary: 3, password: 'Hijacked-password-123'))->assertStatus(403);
        $manager->post('/admin/members/1/reset-two-factor')->assertStatus(403);
        $manager->post("/admin/members/{$miraId}", $this->memberForm('Mira', primary: 3))->assertStatus(403);
        self::assertSame($adminHash, (string) $this->scalar('SELECT password_hash FROM users WHERE id = 1'));
        $manager->get('/admin/settings')->assertStatus(403);

        // Ordinary members can still be managed.
        $manager->post("/admin/members/{$jonasId}", $this->memberForm('Jonas', title: 'Helpful'))->assertRedirect("/admin/members/{$jonasId}");
        self::assertSame('Helpful', $this->scalar('SELECT custom_title FROM users WHERE id = ?', [$jonasId]));
    }

    public function testDelegatedGroupManagersCannotGrantAdminRights(): void
    {
        $manager = $this->delegate('Jonas', ['admin.access', 'admin.groups']);

        $manager->post('/admin/groups/2/permissions', ['perm' => ['general.view' => 1, 'admin.access' => 1, 'admin.settings' => 1]])->assertStatus(403);
        $manager->post('/admin/groups/3/permissions', ['perm' => ['general.view' => 1]])->assertStatus(403);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM permission_entries WHERE group_id = 2 AND permission LIKE 'admin.%'"));

        // Ordinary permissions of ordinary groups remain editable.
        $current = array_map(static fn (PermissionValue $v): int => $v->value, $this->app()->container->get(PermissionService::class)->entries(2));
        $manager->post('/admin/groups/2/permissions', ['perm' => ['general.search' => 3] + $current])->assertRedirect('/admin/groups/2/permissions');
        self::assertSame(3, (int) $this->scalar("SELECT value FROM permission_entries WHERE group_id = 2 AND node_id = 0 AND permission = 'general.search'"));
    }

    public function testLoginThrottleCoversEverySpellingOfAnAccount(): void
    {
        $this->createMember('Nadia', 'Quiet-harbor-lamp-42');
        $client = $this->newClient();
        foreach (range(1, 6) as $attempt) {
            $client->post('/login', ['login' => 'Nadia', 'password' => "wrong-{$attempt}"]);
        }
        // Case, full-width letters, invisible characters and the e-mail address all hit the same bucket.
        foreach (['NADIA', 'Ｎadia', "N\u{200B}adia", 'nadia@example.test'] as $variant) {
            $client->post('/login', ['login' => $variant, 'password' => 'Quiet-harbor-lamp-42'])->assertRedirect('/login');
            $client->get('/login')->assertSee('Too many');
        }
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM login_log WHERE success = 1 AND user_id = (SELECT id FROM users WHERE username = 'Nadia')"));
    }

    public function testPreviewEnforcesTheMessageLengthLimit(): void
    {
        $mira = $this->memberClient('Mira');
        $mira->postJson('/api/preview', ['message' => str_repeat('a', 60_001)])->assertStatus(422);
        self::assertSame('<p><strong>fine</strong></p>', $mira->postJson('/api/preview', ['message' => '**fine**'])->assertOk()->json()['html']);
    }

    public function testTablesCannotAmplifyOutput(): void
    {
        $mira = $this->memberClient('Mira');
        $payload = '|' . str_repeat('a|', 64) . "\n|" . str_repeat('-|', 64) . "\n" . str_repeat("|\n", 6000);
        $html = (string) $mira->postJson('/api/preview', ['message' => $payload])->assertOk()->json()['html'];
        self::assertLessThan(20 * strlen($payload), strlen($html));
    }

    public function testHugePageNumbersDoNotFail(): void
    {
        $mira = $this->memberClient('Mira');
        foreach (['/members', '/alerts', '/conversations', '/forums/5/general-discussion', '/whats-new', '/search?q=hello'] as $path) {
            $status = $mira->get($path . (str_contains($path, '?') ? '&' : '?') . 'page=9223372036854775807')->status();
            self::assertContains($status, [200, 301, 302, 303], $path);
        }
    }

    public function testValidationRedirectsNeverLeaveTheSite(): void
    {
        $response = $this->newClient()->post('/login', ['login' => '', 'password' => ''], ['Referer' => 'http://localhost//evil.example/x']);
        $response->assertRedirect();
        self::assertStringStartsNotWith('//', $response->location());
        self::assertStringNotContainsString('evil.example', $response->location());
    }

    public function testUploadedGifsLoseMetadataAndTrailingData(): void
    {
        $mira = $this->memberClient('Mira');
        $gif = "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff"
            . "\x21\xfe\x1fGPSLatitude=52.5200 Serial=AB12\x00"
            . "\x21\xf9\x04\x01\x00\x00\x00\x00\x2c\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00\x3b"
            . 'trailing-payload';
        $path = (string) tempnam(sys_get_temp_dir(), 'gif');
        file_put_contents($path, $gif);
        $this->temporary[] = $path;

        $data = $mira->postJson('/attachments/upload', ['attachment_key' => 'n1-5-gifgif'], ['file' => new UploadedFile($path, 'tiny.gif', strlen($gif), UPLOAD_ERR_OK)])->assertOk()->json();
        $stored = $mira->get('/attachments/' . $data['id'])->assertOk()->body();
        self::assertStringStartsWith('GIF89a', $stored);
        self::assertStringNotContainsString('GPSLatitude', $stored);
        self::assertStringNotContainsString('trailing-payload', $stored);
    }

    /**
     * A member who additionally belongs to a group holding only the given global permissions.
     *
     * @param list<string> $permissions
     */
    private function delegate(string $name, array $permissions): TestClient
    {
        $client = $this->memberClient($name);
        $groupId = static::$db->insert('user_groups', [
            'title' => "Delegates {$name}", 'display_priority' => 10, 'is_system' => false, 'is_staff' => false, 'created_at' => $this->clock->timestamp(),
        ]);
        $container = $this->app()->container;
        $container->get(PermissionService::class)->saveEntries($groupId, 0, array_fill_keys($permissions, PermissionValue::Allow));
        $container->get(UserRepository::class)->setGroups($this->userId($name), 2, [$groupId]);
        return $client;
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }

    /**
     * @param list<int> $secondary
     * @return array<string, mixed>
     */
    private function memberForm(string $name, int $primary = 2, array $secondary = [], string $title = '', string $password = ''): array
    {
        return [
            'username' => $name,
            'email' => strtolower($name) . '@example.test',
            'state' => 'valid',
            'primary_group_id' => $primary,
            'secondary_groups' => $secondary,
            'custom_title' => $title,
            'password' => $password,
        ];
    }
}
