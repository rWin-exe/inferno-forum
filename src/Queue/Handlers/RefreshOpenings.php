<?php

declare(strict_types=1);

namespace Inferno\Queue\Handlers;

use Inferno\Forum\ThreadRepository;
use Inferno\Queue\JobHandler;
use Inferno\Queue\JobQueue;
use Inferno\Search\SearchIndexer;
use Inferno\Support\Value;
use Override;

/**
 * A forum no longer asks something its threads answered with a text, or asks
 * it again: the search learns what their opening posts say now.
 */
final readonly class RefreshOpenings implements JobHandler
{
    public const string TYPE = 'search-openings';

    private const int PER_JOB = 200;

    public function __construct(private ThreadRepository $threads, private SearchIndexer $search)
    {
    }

    /**
     * @param list<int> $threadIds
     */
    public static function queue(JobQueue $queue, array $threadIds): void
    {
        foreach (array_chunk($threadIds, self::PER_JOB) as $chunk) {
            $queue->push(self::TYPE, ['threads' => $chunk]);
        }
    }

    #[Override]
    public function handle(array $payload): void
    {
        foreach ($this->threads->findMany(Value::ints($payload['threads'] ?? [])) as $thread) {
            $this->search->updateOpening($thread);
        }
    }
}
