<?php

declare(strict_types=1);

namespace Inferno\Queue\Handlers;

use Inferno\Queue\JobHandler;
use Inferno\Queue\JobQueue;
use Inferno\User\NameCopies;
use Override;

/** After a rename: the copies of the member's name kept with content follow. */
final readonly class RefreshNameCopies implements JobHandler
{
    public const string TYPE = 'name-copies';

    public function __construct(private NameCopies $copies)
    {
    }

    public static function queue(JobQueue $queue, int $userId): int
    {
        return $queue->push(self::TYPE, ['user_id' => $userId]);
    }

    #[Override]
    public function handle(array $payload): void
    {
        $userId = $payload['user_id'] ?? 0;
        $this->copies->refresh(is_int($userId) ? $userId : 0);
    }
}
