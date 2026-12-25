<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Time\Duration;

final class StaffWorkTest extends ForumTestCase
{
    public function testTheTeamSeesWaitingWorkInTheHeader(): void
    {
        $this->createMember('Moder', 'Member-pass-5-x', group: 4);
        $moder = $this->newClient();
        $moder->login('Moder', 'Member-pass-5-x')->assertRedirect('/');
        $moder->get('/')->assertOk()->assertSee('data-staff-work')->assertSee('aria-label="Moderation"');

        // A report: one thing waits, for those who handle reports.
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Something to report');
        $post = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$thread]);
        $this->memberClient('Jonas')->post("/posts/{$post}/report", ['reason' => 'Spam with a link'])->assertRedirect();
        $this->clock->advance(Duration::fromSeconds(61));
        $moder->get('/')->assertOk()->assertSee('aria-label="Moderation (1 thing waits)"');

        // Members see no badge at all.
        $mira->get('/')->assertOk()->assertDontSee('data-staff-work');
    }
}
