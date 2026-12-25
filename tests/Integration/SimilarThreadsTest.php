<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Forum\Thread;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Search\SimilarThreads;
use Inferno\Settings\Settings;
use Inferno\User\SystemGroup;

/**
 * Runs with committed data: InnoDB (MySQL/MariaDB) applies FULLTEXT index
 * changes at commit time. Each test writes its own members and words, so
 * what one leaves behind matches nothing another looks for.
 */
final class SimilarThreadsTest extends ForumTestCase
{
    protected static bool $transactional = false;
    private const int INTRODUCTIONS = 3;

    public function testTitlesBecomeTermsWithoutStopWords(): void
    {
        self::assertSame(['install', 'php', 'windows'], SimilarThreads::terms('How do I install PHP on Windows?'));
        self::assertSame(['installation', 'php'], SimilarThreads::terms('Hilfe bei der Installation von PHP 8.6'));
        // Repeated words count once; one word alone suggests nothing.
        self::assertSame(['backup', 'restore'], SimilarThreads::terms('Backup, backup and restore'));
        self::assertSame([], SimilarThreads::terms('Need help with PHP'));
        self::assertSame([], SimilarThreads::terms('PHP 8.6'));
        self::assertSame(2, SimilarThreads::shared(['install', 'php'], 'Installing PHP extensions'));
        // Short words only match themselves.
        self::assertSame(1, SimilarThreads::shared(['php', 'windows'], 'phpBB on Windows'));
    }

    public function testThreadsSharingHalfTheWordsAreFound(): void
    {
        $mira = $this->memberClient('Mira');
        $match = $this->startThread($mira, 'Installing PHP on Windows 11');
        $this->startThread($mira, 'PHP extensions on Linux');
        $this->startThread($mira, 'Windows keeps restarting');
        $this->startThread($mira, 'Gardening tips for spring');

        self::assertSame([$match], $this->similarIds('How to install PHP on Windows'));
        self::assertSame([], $this->similarIds('Gardening'));
    }

    public function testMostSharedWordsThenSameForumThenBusiestComeFirst(): void
    {
        $member = $this->memberClient('Lena');
        $elsewhere = $this->startThread($member, 'Backup restore fails', node: self::INTRODUCTIONS);
        $quiet = $this->startThread($member, 'Backup restore question');
        $busy = $this->startThread($member, 'Restore a backup quickly');
        $this->reply($member, $busy, 'Same here');
        $best = $this->startThread($member, 'Backup restore database fails', node: self::INTRODUCTIONS);

        self::assertSame([$best, $elsewhere, $busy, $quiet], $this->similarIds('Database backup restore fails again', self::GENERAL));
        self::assertSame([$busy, $quiet, $best, $elsewhere], $this->similarIds('Backup restore', self::GENERAL));
    }

    public function testOnlyVisibleThreadsTheReaderMayOpenAreSuggested(): void
    {
        $member = $this->memberClient('Jonas');
        $admin = $this->adminClient();
        $deleted = $this->startThread($member, 'Router firmware update');
        $hidden = $this->startThread($admin, 'Router firmware rollout plan', node: self::INTRODUCTIONS);
        $open = $this->startThread($member, 'Updating router firmware safely');
        $admin->post("/threads/{$deleted}/moderate", ['action' => 'delete', 'reason' => 'Duplicate'])->assertRedirect();

        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(SystemGroup::Registered->value, self::INTRODUCTIONS, ['forum.view_threads' => PermissionValue::Never]);
        try {
            $html = $member->get('/threads/similar?node=' . self::GENERAL . '&title=' . rawurlencode('Router firmware broken'), ['X-Inferno-Fragment' => '1'])->assertOk()->body();
        } finally {
            // The data stays for the next tests, the permission does not.
            $permissions->saveEntries(SystemGroup::Registered->value, self::INTRODUCTIONS, []);
        }
        self::assertStringContainsString('Updating router firmware safely', $html);
        self::assertStringNotContainsString('Router firmware update', $html);
        self::assertStringNotContainsString('rollout plan', $html);
        self::assertStringContainsString('data-similar-found="1 similar thread found"', $html);
        // Where the forum may be read, its thread is a match; a deleted thread never is.
        $all = $this->similarIds('Router firmware broken');
        sort($all);
        self::assertSame([$hidden, $open], $all);
    }

    public function testTheLookupIsForThoseWhoCanWriteAndShortTitlesFindNothing(): void
    {
        $member = $this->memberClient('Ada');
        $this->startThread($member, 'Printer driver missing');
        self::assertSame('', trim($member->get('/threads/similar?title=Printer')->assertOk()->body()));
        $member->get('/threads/similar?title=' . rawurlencode('Printer driver gone'))->assertOk()->assertSee('Printer driver missing');
        // A script typing faster than a person is slowed down.
        for ($i = 0; $i < 38; $i++) {
            $member->get('/threads/similar?title=Printer+driver+' . $i)->assertOk();
        }
        $member->get('/threads/similar?title=Printer+driver+gone')->assertStatus(429);

        // Guests ask as well while they can write first and sign up afterwards, a whole network as often as one member.
        for ($i = 0; $i < 40; $i++) {
            $this->newClient()->get('/threads/similar?title=Printer+driver+' . $i)->assertOk()->assertSee('Printer driver missing');
        }
        $this->newClient()->get('/threads/similar?title=Printer+driver+gone')->assertStatus(429);
        $settings = $this->app()->container->get(Settings::class);
        $settings->save(['write_first' => false]);
        try {
            $this->newClient()->get('/threads/similar?title=Printer+driver+missing')->assertRedirect('/login');
            $this->newClient()->get('/threads/similar?title=Printer+driver+missing', ['Accept' => 'application/json'])->assertStatus(401);
        } finally {
            // The settings of this class outlive the test.
            $settings->save(['write_first' => true]);
        }
    }

    public function testTheLastPageListsSimilarThreadsButNotItself(): void
    {
        $member = $this->memberClient('Cleo');
        $other = $this->startThread($member, 'Keyboard shortcuts for the editor');
        $thread = $this->startThread($member, 'Editor keyboard shortcuts list');
        $this->startThread($member, 'Holiday photos');

        $page = $this->newClient()->get($this->threadUrl($thread))->assertOk()->body();
        self::assertStringContainsString('id="similar-title"', $page);
        self::assertStringContainsString("/threads/{$other}/keyboard-shortcuts-for-the-editor", $page);
        self::assertStringNotContainsString('Holiday photos', $page);
        self::assertSame(1, substr_count($page, 'class="similar__item"'));
        // A thread nothing resembles shows no list.
        $this->newClient()->get($this->threadUrl($this->startThread($member, 'Sourdough starter feeding')))->assertOk()->assertDontSee('id="similar-title"');
    }

    private function threadUrl(int $id): string
    {
        return $this->newClient()->get("/threads/{$id}")->assertRedirect()->location();
    }

    /** @return list<int> */
    private function similarIds(string $title, int $preferNodeId = 0): array
    {
        $readable = array_map(static fn (array $row): int => (int) $row['id'], static::$db->select("SELECT id FROM nodes WHERE node_type = 'forum'"));
        return array_map(
            static fn (Thread $t): int => $t->id,
            $this->app()->container->get(SimilarThreads::class)->find($title, $readable, $preferNodeId),
        );
    }
}
