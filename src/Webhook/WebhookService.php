<?php

declare(strict_types=1);

namespace Inferno\Webhook;

use Inferno\Api\ApiPresenter;
use Inferno\Forum\Articles;
use Inferno\Forum\ContentState;
use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Forum\Post;
use Inferno\Forum\PublicContent;
use Inferno\Forum\Thread;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\LocaleNegotiator;
use Inferno\I18n\Translator;
use Inferno\Kernel\Clock;
use Inferno\Permission\PermissionService;
use Inferno\Queue\Handlers\DeliverWebhook;
use Inferno\Queue\JobQueue;
use Inferno\User\User;

/**
 * Turns board events into queued deliveries, one job per webhook. Only
 * what guests may see is sent: threads and posts that are visible, in
 * forums guests can read. The names of what a forum asks and the way numbers
 * are written do not depend on the language of whoever wrote the message.
 */
final readonly class WebhookService
{
    public function __construct(
        private Webhooks $webhooks,
        private JobQueue $queue,
        private PublicContent $public,
        private Articles $articles,
        private PermissionService $permissions,
        private Clock $clock,
        private ThreadFieldValues $fields,
        private ContentTranslations $translations,
        private Translator $translator,
        private LocaleNegotiator $locales,
    ) {
    }

    public function threadCreated(Thread $thread, Post $post): void
    {
        if ($this->isPublic($thread, $post)) {
            $this->dispatch(WebhookEvent::ThreadCreated, ['thread' => $this->thread($thread), 'post' => ApiPresenter::post($post)]);
        }
    }

    public function postCreated(Thread $thread, Post $post): void
    {
        if ($this->isPublic($thread, $post)) {
            $this->dispatch(WebhookEvent::PostCreated, ['thread' => $this->thread($thread), 'post' => ApiPresenter::post($post)]);
        }
    }

    /**
     * @param list<string> $changes what changed, by the names of the REST API
     */
    public function threadUpdated(Thread $thread, array $changes): void
    {
        $this->dispatch(WebhookEvent::ThreadUpdated, ['thread' => $this->thread($thread), 'changes' => $changes]);
    }

    /** Only what identifies it: what it said is what nobody should read any more. */
    public function threadDeleted(Thread $thread): void
    {
        $this->dispatch(WebhookEvent::ThreadDeleted, ['thread' => ['id' => $thread->id, 'forum_id' => $thread->nodeId]]);
    }

    public function postUpdated(Thread $thread, Post $post): void
    {
        $this->dispatch(WebhookEvent::PostUpdated, ['thread' => $this->thread($thread), 'post' => ApiPresenter::post($post)]);
    }

    public function postDeleted(int $postId, int $threadId): void
    {
        $this->dispatch(WebhookEvent::PostDeleted, ['post' => ['id' => $postId, 'thread_id' => $threadId]]);
    }

    /** The account is gone; whoever kept its name can take it out as well. */
    public function memberDeleted(int $memberId): void
    {
        $this->dispatch(WebhookEvent::MemberDeleted, ['member' => ['id' => $memberId]]);
    }

    public function memberJoined(User $member): void
    {
        $this->dispatch(WebhookEvent::MemberJoined, ['member' => [
            'id' => $member->id,
            'username' => $member->username,
            'joined_at' => gmdate('Y-m-d\TH:i:s\Z', $member->createdAt),
            'url' => \Inferno\View\absolute_route('member', ['id' => $member->id, 'slug' => \Inferno\Support\Str::slug($member->username)]),
        ]]);
    }

    /** A test delivery to one webhook. */
    public function ping(Webhook $webhook): void
    {
        $this->queue($webhook, WebhookEvent::Ping, ['message' => 'This is a test delivery from Inferno Forum.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function thread(Thread $thread): array
    {
        $article = $thread->isArticle() ? ($this->articles->of([$thread], $this->permissions->forGuests())[$thread->id] ?? null) : null;
        $previous = $this->translator->locale();
        $this->translator->setLocale($this->locales->defaultLocale());
        try {
            return $this->translations->originals(fn (): array => ApiPresenter::thread($thread, article: $article, fields: $this->fields->of($thread)));
        } finally {
            $this->translator->setLocale($previous);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function dispatch(WebhookEvent $event, array $data): void
    {
        foreach ($this->webhooks->activeFor($event) as $webhook) {
            $this->queue($webhook, $event, $data);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function queue(Webhook $webhook, WebhookEvent $event, array $data): void
    {
        $this->queue->push(DeliverWebhook::TYPE, [
            'webhook' => $webhook->id,
            'event' => $event->value,
            'delivery' => self::uuid(),
            'created_at' => $this->clock->timestamp(),
            'data' => $data,
        ]);
    }

    private function isPublic(Thread $thread, Post $post): bool
    {
        return $thread->state === ContentState::Visible && $post->state === ContentState::Visible && $this->public->isPublicForum($thread->nodeId);
    }

    /** A random (version 4) UUID that identifies one delivery, also across retries. */
    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
