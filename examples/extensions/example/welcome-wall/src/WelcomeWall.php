<?php

declare(strict_types=1);

namespace Example\WelcomeWall;

use Example\WelcomeWall\Console\WallCommand;
use Inferno\Event\MemberJoined;
use Inferno\Extension\Extension;
use Inferno\Extension\ExtensionContext;
use Inferno\Kernel\Clock;

/**
 * Runs on every request while the extension is on, so it only says where it
 * comes in; the work happens in Wall, which the board builds when an event
 * or a hook needs it.
 */
final class WelcomeWall extends Extension
{
    public function __construct(private readonly Clock $clock)
    {
    }

    public function boot(ExtensionContext $context): void
    {
        // A member's account became active: put them on the wall.
        $context->listen(MemberJoined::class, [Wall::class, 'welcome']);

        // A box on the start page, filled by Wall::sidebar() only when the page shows it.
        $context->hook('forum.index.sidebar', 'sidebar', [Wall::class, 'sidebar']);

        // A badge next to the posts of members who joined in the last two weeks.
        $context->hook('post.author', 'badge', fn (): array => ['newSince' => $this->clock->timestamp() - Wall::NEW_FOR]);

        // `bin/inferno cron` forgets entries after a while; `bin/inferno welcome-wall` shows the wall.
        $context->cron('Old welcome wall entries', [Wall::class, 'prune']);
        $context->command(WallCommand::class);
    }
}
