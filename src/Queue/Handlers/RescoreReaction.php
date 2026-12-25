<?php

declare(strict_types=1);

namespace Inferno\Queue\Handlers;

use Inferno\Queue\JobHandler;
use Inferno\Queue\JobQueue;
use Inferno\Reaction\ReactionCatalogue;
use Override;

/** After a reaction's weight changed: the posts that have it, and their authors, are rescored. */
final readonly class RescoreReaction implements JobHandler
{
    public const string TYPE = 'reaction-rescore';

    public function __construct(private ReactionCatalogue $catalogue)
    {
    }

    public static function queue(JobQueue $queue, int $reactionId): int
    {
        return $queue->push(self::TYPE, ['reaction_id' => $reactionId]);
    }

    #[Override]
    public function handle(array $payload): void
    {
        $reactionId = $payload['reaction_id'] ?? 0;
        $this->catalogue->rescore(is_int($reactionId) ? $reactionId : 0);
    }
}
