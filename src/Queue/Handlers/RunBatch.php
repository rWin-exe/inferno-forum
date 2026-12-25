<?php

declare(strict_types=1);

namespace Inferno\Queue\Handlers;

use Inferno\Admin\Batch\BatchJobs;
use Inferno\Queue\JobHandler;
use Inferno\Queue\JobQueue;
use Override;

/** One chunk of a batch change; the next chunk is queued while some is left. */
final readonly class RunBatch implements JobHandler
{
    public const string TYPE = 'batch';

    public function __construct(private BatchJobs $batches, private JobQueue $queue)
    {
    }

    public static function queue(JobQueue $queue, int $batchId): int
    {
        return $queue->push(self::TYPE, ['batch_id' => $batchId]);
    }

    #[Override]
    public function handle(array $payload): void
    {
        $id = $payload['batch_id'] ?? 0;
        if (is_int($id) && $this->batches->process($id)) {
            self::queue($this->queue, $id);
        }
    }
}
