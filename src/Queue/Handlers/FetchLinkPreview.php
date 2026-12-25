<?php

declare(strict_types=1);

namespace Inferno\Queue\Handlers;

use Inferno\Link\LinkPreviews;
use Inferno\Queue\JobHandler;
use Inferno\Queue\JobQueue;
use Inferno\Support\Value;
use Override;

/** Reads a page that a message links to, for the link's card. */
final readonly class FetchLinkPreview implements JobHandler
{
    public const string TYPE = 'link-preview';

    public function __construct(private LinkPreviews $previews)
    {
    }

    public static function queue(JobQueue $queue, int $previewId): void
    {
        $queue->push(self::TYPE, ['preview' => $previewId]);
    }

    #[Override]
    public function handle(array $payload): void
    {
        $this->previews->read(Value::int($payload['preview'] ?? 0));
    }
}
