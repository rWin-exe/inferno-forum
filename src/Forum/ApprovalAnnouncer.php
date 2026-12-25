<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Event\ContentApproved;
use Inferno\Event\EventDispatcher;
use Inferno\Kernel\Application;
use Inferno\User\GroupMentions;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\Webhook\WebhookService;

/**
 * Announces a thread or reply once a moderator approved it, as if it had
 * been visible from the start: watchers, followers, tag followers and the
 * members it mentions or quotes hear of it, webhooks receive it, and
 * extensions get ContentApproved. Content leaves the approval queue only
 * once (nothing puts visible content back), so it is announced only once.
 * Everything runs after the response has been sent.
 */
final readonly class ApprovalAnnouncer
{
    public function __construct(
        private Notifier $notifier,
        private WebhookService $webhooks,
        private MessageRenderer $renderer,
        private GroupMentions $groupMentions,
        private UserRepository $users,
        private EventDispatcher $events,
        private Application $app,
    ) {
    }

    public function approved(Thread $thread, Post $post, User $moderator): void
    {
        if ($thread->state !== ContentState::Visible || $post->state !== ContentState::Visible) {
            return;
        }
        $author = $post->userId > 0 ? $this->users->find($post->userId) : null;
        $this->app->defer(function () use ($thread, $post, $author): void {
            if ($author !== null) {
                $formatted = $this->renderer->render($post->message, [], groupMentions: true);
                $this->notifier->postCreated(
                    $thread,
                    $post,
                    $author->summary(),
                    $formatted->mentionedUserIds,
                    $formatted->quotedPostIds,
                    $this->groupMentions->alertable($author, $formatted->mentionedGroupIds),
                );
            }
            $post->id === $thread->firstPostId ? $this->webhooks->threadCreated($thread, $post) : $this->webhooks->postCreated($thread, $post);
        });
        if ($this->events->hasListeners(ContentApproved::class)) {
            $this->app->defer(function () use ($thread, $post, $author, $moderator): void {
                $this->events->dispatch(new ContentApproved($thread, $post, $author, $moderator));
            });
        }
    }
}
