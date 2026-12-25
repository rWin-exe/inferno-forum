<?php

declare(strict_types=1);

namespace Inferno\Queue;

use Inferno\Kernel\Container;
use Inferno\Queue\Handlers\DeliverWebhook;
use Inferno\Queue\Handlers\FetchLinkPreview;
use Inferno\Queue\Handlers\RefreshNameCopies;
use Inferno\Queue\Handlers\RefreshOpenings;
use Inferno\Queue\Handlers\RescoreReaction;
use Inferno\Queue\Handlers\RunBatch;
use Inferno\Queue\Handlers\SendMail;
use Inferno\Queue\Handlers\SendPush;
use Inferno\Queue\Handlers\StartPageDiscussion;
use Inferno\Queue\Handlers\SuggestionNews;
use Inferno\Support\Logger;

/**
 * Works off due jobs: after a response that queued some, from cron, or in
 * the long-running `queue:work` command.
 */
final readonly class JobRunner
{
    /** @var array<string, class-string<JobHandler>> */
    private const array HANDLERS = [
        SendMail::TYPE => SendMail::class,
        SendPush::TYPE => SendPush::class,
        DeliverWebhook::TYPE => DeliverWebhook::class,
        RefreshNameCopies::TYPE => RefreshNameCopies::class,
        RescoreReaction::TYPE => RescoreReaction::class,
        RunBatch::TYPE => RunBatch::class,
        SuggestionNews::TYPE => SuggestionNews::class,
        RefreshOpenings::TYPE => RefreshOpenings::class,
        FetchLinkPreview::TYPE => FetchLinkPreview::class,
        StartPageDiscussion::TYPE => StartPageDiscussion::class,
    ];

    public function __construct(
        private JobQueue $queue,
        private Container $container,
        private Logger $logger,
    ) {
    }

    /**
     * Runs due jobs until there are none, $maxJobs were run or $maxSeconds
     * have passed; returns how many ran.
     */
    public function run(int $maxJobs, float $maxSeconds): int
    {
        $deadline = hrtime(true) + (int) ($maxSeconds * 1e9);
        $count = 0;
        while ($count < $maxJobs && hrtime(true) < $deadline && ($job = $this->queue->reserve()) !== null) {
            $this->runJob($job);
            $count++;
        }
        return $count;
    }

    public function runJob(Job $job): void
    {
        $handler = self::HANDLERS[$job->type] ?? null;
        if ($handler === null) {
            $this->queue->release(new Job($job->id, $job->type, $job->payload, JobQueue::MAX_ATTEMPTS), "Unknown job type {$job->type}.");
            return;
        }
        $instance = $this->container->get($handler);
        try {
            $instance->handle($job->payload);
            $this->queue->complete($job);
        } catch (\Throwable $e) {
            $this->queue->release($job, $e::class . ': ' . $e->getMessage(), $instance instanceof RetriesOnSchedule ? $instance->retryDelays() : null);
            $this->logger->warning("Job {$job->id} ({$job->type}) failed on attempt {$job->attempts}: " . $e->getMessage());
        }
    }
}
