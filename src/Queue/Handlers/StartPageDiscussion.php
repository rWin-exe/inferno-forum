<?php

declare(strict_types=1);

namespace Inferno\Queue\Handlers;

use Inferno\Queue\JobHandler;
use Inferno\Queue\JobQueue;
use Inferno\Website\PageDiscussions;
use Inferno\Website\WebsiteException;
use Inferno\Website\Websites;
use Override;

/** Starts the thread of a page that was opened, on a website whose pages get theirs right away. */
final readonly class StartPageDiscussion implements JobHandler
{
    public const string TYPE = 'page-discussion';

    public function __construct(
        private Websites $websites,
        private PageDiscussions $discussions,
    ) {
    }

    public static function queue(JobQueue $queue, int $websiteId, string $address): int
    {
        return $queue->push(self::TYPE, ['website_id' => $websiteId, 'address' => $address]);
    }

    #[Override]
    public function handle(array $payload): void
    {
        $address = $payload['address'] ?? '';
        $site = is_string($address) ? $this->websites->of($address) : null;
        if (!is_string($address) || $site === null || !$site->startsEarly || $site->id !== ($payload['website_id'] ?? 0)) {
            return;
        }
        try {
            $this->discussions->start($site, $address);
        } catch (WebsiteException) {
            // Kept with the website, where administrators see it.
        }
    }
}
