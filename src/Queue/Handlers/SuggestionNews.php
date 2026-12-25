<?php

declare(strict_types=1);

namespace Inferno\Queue\Handlers;

use Inferno\Forum\Notifier;
use Inferno\Forum\SuggestionStatus;
use Inferno\Queue\JobHandler;
use Inferno\Queue\JobQueue;
use Override;

/**
 * A suggestion got a new status: its author and everyone who supports or
 * watches it are told, some hundred at a time. The next part is queued while
 * some are left.
 */
final readonly class SuggestionNews implements JobHandler
{
    public const string TYPE = 'suggestion-news';

    public function __construct(private Notifier $notifier, private JobQueue $queue)
    {
    }

    /** @param int $afterId the last member told so far */
    public static function queue(JobQueue $queue, int $threadId, SuggestionStatus $status, int $actorId, int $afterId = 0): int
    {
        return $queue->push(self::TYPE, ['thread_id' => $threadId, 'status' => $status->value, 'actor_id' => $actorId, 'after' => $afterId]);
    }

    #[Override]
    public function handle(array $payload): void
    {
        $threadId = $payload['thread_id'] ?? 0;
        $status = SuggestionStatus::tryFrom(is_string($payload['status'] ?? null) ? $payload['status'] : '');
        $actorId = $payload['actor_id'] ?? 0;
        $after = $payload['after'] ?? 0;
        if ($status === null || !is_int($threadId) || !is_int($actorId) || !is_int($after)) {
            return;
        }
        $last = $this->notifier->suggestionAnswered($threadId, $status, $actorId, $after);
        if ($last !== null) {
            self::queue($this->queue, $threadId, $status, $actorId, $last);
        }
    }
}
