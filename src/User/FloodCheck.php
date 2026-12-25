<?php

declare(strict_types=1);

namespace Inferno\User;

use Inferno\Auth\Visitor;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\View\Runtime;
use Time\Duration;

/** The short wait between two messages of a member, in forums and in conversations. */
final readonly class FloodCheck
{
    /** A last message further ahead than this many seconds was written while a server's clock was wrong. */
    private const int CLOCK_TOLERANCE = 60;

    public function __construct(private Settings $settings, private Clock $clock)
    {
    }

    public function pass(Visitor $visitor, User $user): void
    {
        $ahead = $user->lastPostAt - $this->clock->timestamp();
        if ($ahead > self::CLOCK_TOLERANCE || $visitor->can(Permission::BypassFloodCheck)) {
            return;
        }
        $wait = $ahead + $this->settings->int(Setting::FloodSeconds);
        if ($wait > 0) {
            throw new TooManyRequestsException(Duration::fromSeconds($wait), Runtime::translator()->get('posting.flood', ['seconds' => $wait]));
        }
    }
}
