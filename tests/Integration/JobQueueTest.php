<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Queue\Handlers\SendMail;
use Inferno\Queue\JobQueue;
use Inferno\Queue\JobRunner;
use Time\Duration;

/**
 * The background job queue: claiming, retrying with pauses, giving up,
 * recovering jobs of a crashed worker, and e-mail sent through it.
 */
final class JobQueueTest extends ForumTestCase
{
    public function testNotificationEmailsAreQueuedAndSentAfterTheResponse(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        static::$db->update('users', ['email_on_watch' => true, 'locale' => 'de'], ['username' => 'Mira']);
        $thread = $this->startThread($mira, 'Queue me');
        static::$db->update('thread_watches', ['notify_email' => true], ['thread_id' => $thread]);

        $this->reply($jonas, $thread, 'A reply that should be mailed');
        $message = $this->mail->last();
        self::assertNotNull($message);
        self::assertSame('mira@example.test', $message->to);
        self::assertSame('Neue Antwort in „Queue me“', $message->subject, 'Written in the recipient’s language.');
        self::assertStringContainsString('Jonas', $message->text);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM jobs'), 'Sent jobs leave the queue.');
    }

    public function testJobsAreRetriedWithPausesAndThenKeptAsFailed(): void
    {
        $queue = $this->app()->container->get(JobQueue::class);
        $id = $queue->push(SendMail::TYPE, ['to' => 'someone@example.test', 'template' => 'Not a template!']);
        $runner = $this->app()->container->get(JobRunner::class);

        $pauses = [];
        for ($attempt = 1; $attempt <= JobQueue::MAX_ATTEMPTS; $attempt++) {
            self::assertSame(1, $runner->run(10, 5.0), "Attempt {$attempt}");
            $row = $this->row('SELECT * FROM jobs WHERE id = ?', [$id]) ?? [];
            if ($attempt < JobQueue::MAX_ATTEMPTS) {
                $pauses[] = (int) $row['available_at'] - $this->clock->timestamp();
                self::assertSame(0, $runner->run(10, 5.0), 'Not due again before its pause is over.');
                $this->clock->advance(Duration::fromSeconds((int) $row['available_at'] - $this->clock->timestamp()));
            }
        }
        self::assertSame([60, 120, 240, 480], $pauses);
        $failed = $this->row('SELECT * FROM jobs WHERE id = ?', [$id]) ?? [];
        self::assertGreaterThan(0, (int) $failed['failed_at']);
        self::assertStringContainsString('Invalid e-mail job', (string) $failed['last_error']);
        self::assertSame(['pending' => 0, 'failed' => 1], $queue->stats());

        // An administrator can put it back in line.
        $admin = $this->adminClient();
        $admin->get('/admin/tools')->assertOk()->assertSee('1 failed');
        $admin->post('/admin/tools', ['tool' => 'jobs'])->assertRedirect('/admin/tools');
        self::assertSame(['pending' => 1, 'failed' => 0], $queue->stats());
    }

    public function testEachJobIsClaimedOnceAndRecoveredFromACrashedWorker(): void
    {
        $queue = $this->app()->container->get(JobQueue::class);
        $first = $queue->push(SendMail::TYPE, ['to' => 'a@example.test']);
        $second = $queue->push(SendMail::TYPE, ['to' => 'b@example.test']);
        $later = $queue->push(SendMail::TYPE, ['to' => 'c@example.test'], delaySeconds: 300);

        self::assertSame($first, $queue->reserve()?->id);
        self::assertSame($second, $queue->reserve()?->id, 'A second worker gets the next job, not the same one.');
        self::assertNull($queue->reserve(), 'Delayed jobs wait for their time.');

        // The worker holding the first job died; after ten minutes the job is free again.
        $this->clock->advance(Duration::fromSeconds(601));
        $ids = [$queue->reserve()?->id, $queue->reserve()?->id, $queue->reserve()?->id];
        sort($ids);
        self::assertSame([$first, $second, $later], $ids);
    }

    public function testUnknownJobTypesFailAtOnce(): void
    {
        $queue = $this->app()->container->get(JobQueue::class);
        $queue->push('no-such-job', []);
        $this->app()->container->get(JobRunner::class)->run(10, 5.0);
        self::assertSame(['pending' => 0, 'failed' => 1], $queue->stats());
    }
}
