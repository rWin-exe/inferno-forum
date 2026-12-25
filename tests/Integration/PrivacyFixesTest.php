<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Privacy\AccountEraser;
use Inferno\User\UserRepository;
use ZipArchive;

/**
 * Privacy in the details: the data export holds every IP address, session and
 * registration note; reports keep a copy of what was reported, count each
 * member once and log their outcome; earlier versions of the terms stay
 * readable, with what changed and who accepted.
 */
final class PrivacyFixesTest extends ForumTestCase
{
    #[\Override]
    protected static function config(): array
    {
        return ['app' => ['trusted_proxies' => ['127.0.0.1']]];
    }

    public function testTheExportHoldsEveryAddressAndSession(): void
    {
        $mira = $this->newClient();
        $this->createMember('Mira', 'Member-pass-4-x');
        $mira->post('/login', ['login' => 'Mira', 'password' => 'Member-pass-4-x'], ['X-Forwarded-For' => '198.51.100.4'])->assertRedirect('/');
        $thread = $this->startThread($mira, 'Hello from one address');
        static::$db->update('posts', ['ip' => '203.0.113.9'], ['thread_id' => $thread]);
        // The table is keyed by member, without an id of its own.
        static::$db->execute('INSERT INTO registration_requests (user_id, note, ip, created_at) VALUES (?, ?, ?, ?)', [$this->userId('Mira'), 'I love gardening', '198.51.100.4', $this->clock->timestamp()]);

        $files = $this->unzip($mira->post('/account/privacy/export', ['export_password' => 'Member-pass-4-x'])->assertOk()->body());
        $addresses = array_column(json_decode($files['ip_addresses.json'], true), null, 'ip');
        self::assertArrayHasKey('198.51.100.4', $addresses);
        self::assertArrayHasKey('203.0.113.9', $addresses);
        self::assertContains('sign_ins', $addresses['198.51.100.4']['recorded_with']);
        self::assertContains('registration', $addresses['198.51.100.4']['recorded_with']);
        self::assertSame(['posts'], $addresses['203.0.113.9']['recorded_with']);
        self::assertCount(count(array_unique(array_keys($addresses))), $addresses, 'Each address once.');
        self::assertNotEmpty(json_decode($files['sessions.json'], true));
        self::assertSame('I love gardening', json_decode($files['registration_request.json'], true)['note']);
        self::assertStringContainsString('ip_addresses.json', $files['README.txt']);
    }

    public function testReportsKeepWhatWasReportedCountEachMemberOnceAndAreLogged(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Quiet thread');
        $post = $this->reply($jonas, $thread, 'Something rude');

        $mira->post("/posts/{$post}/report", ['reason' => 'Rude'])->assertRedirect();
        $mira->post("/posts/{$post}/report", ['reason' => 'Still rude'], ['Referer' => "http://localhost/posts/{$post}/report"])->assertRedirect();
        $report = (int) $this->scalar("SELECT id FROM reports WHERE content_type = 'post' AND content_id = ?", [$post]);
        self::assertSame(1, (int) $this->scalar('SELECT report_count FROM reports WHERE id = ?', [$report]), 'Mira counts once.');
        self::assertSame(['message' => 'Something rude'], json_decode((string) $this->scalar('SELECT snapshot FROM report_comments WHERE report_id = ? AND is_report = ?', [$report, true]), true));

        // Jonas edits his post; the report still shows what was reported.
        static::$db->update('posts', ['message' => 'Something nice'], ['id' => $post]);
        $admin = $this->adminClient();
        $admin->get("/mod/reports/{$report}")->assertOk()->assertSee('Something rude')->assertSee('At the time of the report');

        $admin->post("/mod/reports/{$report}", ['state' => 'resolved', 'comment' => 'Talked to him'])->assertRedirect();
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'report_resolved' AND content_user_id = ?", [$this->userId('Jonas')]));

        // Once the case is closed, Mira may report it again.
        $mira->post("/posts/{$post}/report", ['reason' => 'It is back'])->assertRedirect();
        self::assertSame(2, (int) $this->scalar('SELECT report_count FROM reports WHERE id = ?', [$report]));

        // Deleting Jonas's account removes the copies of what he wrote.
        $user = $this->app()->container->get(UserRepository::class)->find($this->userId('Jonas'));
        self::assertNotNull($user);
        $this->app()->container->get(AccountEraser::class)->erase($user);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM report_comments WHERE report_id = ? AND snapshot IS NOT NULL', [$report]));
    }

    public function testEarlierVersionsOfTheTermsStayReadable(): void
    {
        $mira = $this->memberClient('Mira');
        $admin = $this->adminClient();
        $admin->post('/admin/legal/terms', ['terms_body' => 'First rules.', 'require_acceptance' => '1'])->assertRedirect('/admin/legal');
        $this->acceptTerms($mira);
        $admin->post('/admin/legal/terms', ['terms_body' => 'Second rules.', 'terms_note' => 'No more advertising.', 'require_acceptance' => '1'])->assertRedirect('/admin/legal');

        $mira->get('/legal/accept')->assertOk()->assertSee('What changed:')->assertSee('No more advertising.');
        $this->acceptTerms($mira);

        $page = $this->newClient()->get('/help/terms')->assertOk();
        $page->assertSee('Second rules.')->assertSee('No more advertising.')->assertSee('All versions')->assertSee('/help/terms?version=1');
        $this->newClient()->get('/help/terms?version=1')->assertOk()->assertSee('First rules.')->assertSee('This is an earlier version.');
        $mira->get('/help/terms')->assertSee('you accepted it on');
        $admin->get('/admin/legal')->assertSee('accepted by 2 members');
        $this->newClient()->get('/help/terms?version=9')->assertStatus(404);
    }

    private function acceptTerms(\Inferno\Tests\Support\TestClient $client): void
    {
        preg_match('/name="legal_version\[terms\]" value="(\d+)"/', $client->get('/legal/accept')->body(), $m);
        $client->post('/legal/accept', ['accept' => '1', 'legal_version' => ['terms' => $m[1] ?? '']])->assertRedirect();
    }

    /**
     * @return array<string, string>
     */
    private function unzip(string $archive): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'inferno-test-');
        file_put_contents($path, $archive);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path) === true);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);
        return $files;
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
