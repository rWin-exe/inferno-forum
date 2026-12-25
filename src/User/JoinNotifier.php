<?php

declare(strict_types=1);

namespace Inferno\User;

use Inferno\EarlyPost\EarlyOutcome;
use Inferno\EarlyPost\EarlyPublisher;
use Inferno\Event\EventDispatcher;
use Inferno\Event\MemberJoined;
use Inferno\Invitation\Invitations;
use Inferno\Kernel\Application;
use Inferno\Webhook\WebhookService;

/**
 * A member's account became active (after registering, confirming the
 * e-mail address, or being approved): whoever invited them, webhooks and
 * extensions hear of it, and what they wrote while they waited is posted.
 */
final readonly class JoinNotifier
{
    public function __construct(
        private WebhookService $webhooks,
        private EventDispatcher $events,
        private UserRepository $users,
        private Application $app,
        private Invitations $invitations,
        private EarlyPublisher $early,
    ) {
    }

    /** @return EarlyOutcome what became of the texts that waited with the account */
    public function joined(User $member): EarlyOutcome
    {
        $this->invitations->joined($member);
        $this->webhooks->memberJoined($member);
        if ($this->events->hasListeners(MemberJoined::class)) {
            // The member as saved now: callers often hold the account as it was before it became active.
            $this->app->defer(function () use ($member): void {
                $this->events->dispatch(new MemberJoined($this->users->find($member->id) ?? $member));
            });
        }
        // Last: webhooks hear of the member before they hear of the member's first post.
        return $this->early->publishFor($member->id);
    }
}
