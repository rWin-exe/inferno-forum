<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;
use Time\Duration;

/**
 * A post that enough established members report waits for approval until a
 * moderator decides: rejecting the report shows it again, and approving it
 * puts it back without announcing it a second time.
 */
final class ReportHoldTest extends ForumTestCase
{
    public function testAPostIsHeldOnceEnoughEstablishedMembersReportedIt(): void
    {
        $this->holdAfter(2);
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Garden talk', 'What grows well in shade?');
        $this->pass();
        $rude = $this->reply($mira, $thread, 'Only fools ask that');
        [$jonas, $ken, $lena] = $this->established(['Jonas', 'Ken', 'Lena'], $thread);
        $newbie = $this->memberClient('Newbie');
        // Ken and Lena sign in from the same household.
        $this->useAddresses(['Jonas' => '198.51.100.1', 'Ken' => '198.51.100.2', 'Lena' => '198.51.100.2', 'Newbie' => '198.51.100.3']);

        $this->report($newbie, $rude)->assertRedirect("/posts/{$rude}");
        $this->report($ken, $rude)->assertRedirect("/posts/{$rude}");
        $this->report($lena, $rude)->assertRedirect("/posts/{$rude}");
        self::assertSame('visible', $this->post($rude)['state'], 'A newcomer and one household are not enough.');

        // Jonas tips the balance: the post waits for approval, and he lands in the thread.
        $this->report($jonas, $rude)->assertRedirect("/threads/{$thread}/");
        self::assertSame('moderated', $this->post($rude)['state']);
        $guest = $this->newClient();
        $guest->follow($guest->get("/threads/{$thread}"))->assertOk()->assertDontSee('Only fools ask that');
        $report = (int) $this->scalar("SELECT id FROM reports WHERE content_type = 'post' AND content_id = ?", [$rude]);
        self::assertGreaterThan(0, (int) $this->scalar('SELECT held_at FROM reports WHERE id = ?', [$report]));
        $log = $this->row("SELECT user_id, username, details FROM moderation_log WHERE action = 'post_hold' AND content_id = ?", [$rude]) ?? [];
        self::assertSame([0, '', '{"reporters":2}'], [(int) $log['user_id'], $log['username'], $log['details']]);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type <> 'reply' AND user_id = (SELECT id FROM users WHERE username = 'Mira')"));

        // The team sees why it waits.
        $admin = $this->adminClient();
        $admin->get('/mod')->assertSee('1 was held after reports');
        $admin->get('/mod/approvals?filter=reported')->assertSee("/mod/reports/{$report}")->assertSee('Held after reports')->assertSee('Only fools ask that');
        $admin->get("/mod/reports/{$report}")->assertSee('The board holds this post for approval');
        $admin->get('/mod/log')->assertSee('Held a post after reports')->assertSee('The board')->assertSee('Members who reported it: 2');

        // Rejected a while later, the reports were unfounded: the post is back, and nobody is told.
        $this->clock->advance(Duration::fromSeconds(600));
        $admin->post("/mod/reports/{$report}", ['state' => 'rejected', 'comment' => 'Harsh, but allowed'])->assertRedirect('/mod/reports');
        self::assertSame('visible', $this->post($rude)['state']);
        self::assertSame(0, (int) $this->scalar('SELECT held_at FROM reports WHERE id = ?', [$report]));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'post_release' AND content_id = ?", [$rude]));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type <> 'reply' AND user_id = (SELECT id FROM users WHERE username = 'Mira')"));

        // After that decision only new reports count: Jonas alone is not enough again.
        $this->report($jonas, $rude)->assertRedirect("/posts/{$rude}");
        self::assertSame('visible', $this->post($rude)['state']);
        $this->report($ken, $rude)->assertRedirect("/threads/{$thread}/");
        self::assertSame('moderated', $this->post($rude)['state']);

        // Resolved, it stays in the queue; approved, it is back without an "approved" alert.
        $admin->post("/mod/reports/{$report}", ['state' => 'resolved', 'comment' => 'Talked to Mira'])->assertRedirect('/mod/reports');
        self::assertSame('moderated', $this->post($rude)['state']);
        $admin->post("/posts/{$rude}/approve")->assertRedirect();
        self::assertSame('visible', $this->post($rude)['state']);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'approved'"));
    }

    public function testAnOpeningPostHoldsItsThreadAndTeamPostsAreNeverHeld(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Buy cheap watches', 'Visit my shop now');
        $admin = $this->adminClient();
        $this->pass();
        $official = $this->startThread($admin, 'Board rules', 'Be kind to each other');
        [$jonas, $ken] = $this->established(['Jonas', 'Ken'], $official);
        $this->useAddresses(['Jonas' => '198.51.100.1', 'Ken' => '198.51.100.2']);
        $first = (int) $this->thread($thread)['first_post_id'];

        // Off by default.
        $this->report($jonas, $first);
        $this->report($ken, $first);
        self::assertSame('visible', $this->thread($thread)['state']);

        $this->holdAfter(2);
        $staffPost = (int) $this->thread($official)['first_post_id'];
        $this->report($jonas, $staffPost);
        $this->report($ken, $staffPost);
        self::assertSame('visible', $this->thread($official)['state'], 'Posts by the team are never held.');

        // Reports of the opening post hold the whole thread; one more report now counts towards it.
        $lena = $this->established(['Lena'], $official)[0];
        $this->useAddresses(['Lena' => '198.51.100.4']);
        $this->report($lena, $first)->assertRedirect('/forums/' . self::GENERAL);
        self::assertSame('moderated', $this->thread($thread)['state']);
        self::assertSame('thread_hold', $this->scalar("SELECT action FROM moderation_log WHERE content_type = 'thread' AND content_id = ? ORDER BY id DESC", [$thread]));
        $admin->get('/mod/approvals')->assertSee('Held after reports')->assertSee('Buy cheap watches');

        $admin->post("/threads/{$thread}/moderate", ['action' => 'approve'])->assertRedirect();
        self::assertSame('visible', $this->thread($thread)['state']);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'approved'"));
    }

    private function holdAfter(int $reports): void
    {
        $this->app()->container->get(Settings::class)->save(['report_hold_threshold' => $reports, 'report_hold_min_messages' => 1, 'report_hold_min_days' => 0]);
    }

    /**
     * Members with a message of their own, so that their reports count.
     *
     * @param list<string> $names
     * @return list<TestClient>
     */
    private function established(array $names, int $thread): array
    {
        $clients = [];
        foreach ($names as $name) {
            $client = $this->memberClient($name);
            $this->pass();
            $this->reply($client, $thread, "A friendly reply from {$name}");
            $clients[] = $client;
        }
        return $clients;
    }

    /**
     * Where each member signed in and posted from.
     *
     * @param array<string, string> $addresses
     */
    private function useAddresses(array $addresses): void
    {
        foreach ($addresses as $name => $ip) {
            $id = (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
            static::$db->execute('UPDATE login_log SET ip = ? WHERE user_id = ?', [$ip, $id]);
            static::$db->execute('UPDATE posts SET ip = ? WHERE user_id = ?', [$ip, $id]);
        }
    }

    private function report(TestClient $client, int $postId): \Inferno\Tests\Support\TestResponse
    {
        return $client->post("/posts/{$postId}/report", ['reason' => 'This breaks the rules']);
    }

    /**
     * @return array<string, scalar|null>
     */
    private function post(int $id): array
    {
        return $this->row('SELECT * FROM posts WHERE id = ?', [$id]) ?? [];
    }
}
