<?php

declare(strict_types=1);

namespace Inferno\Webhook;

use Inferno\Forum\ContentState;
use Inferno\Forum\Post;
use Inferno\Forum\PostRepository;
use Inferno\Forum\PublicContent;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Kernel\Application;

/**
 * Tells webhooks about changed and removed threads and posts.
 *
 * Whatever changes content names it here as it was before. After the
 * response, once everything is saved, it is compared with what is there by
 * then: several changes of one request become one event, what was rolled back
 * or undone becomes none, and what guests could not read before nor can now
 * is not mentioned at all.
 *
 */
final class ContentChanges
{
    /** @var array<int, array{before: Thread, also: array<string, true>}> */
    private array $threads = [];
    /** @var array<int, Thread> posts guests could read, by id, with the thread they were in */
    private array $posts = [];
    /** @var array<int, true> posts that changed or came back, by id */
    private array $changedPosts = [];
    /** @var array<int, true> */
    private array $createdThreads = [];
    private bool $registered = false;
    private ?bool $wanted = null;

    public function __construct(
        private readonly Application $app,
        private readonly Webhooks $webhooks,
        private readonly WebhookService $service,
        private readonly ThreadRepository $threadRepository,
        private readonly PostRepository $postRepository,
        private readonly PublicContent $public,
    ) {
    }

    /**
     * A thread is about to change, or has just been changed.
     *
     * @param Thread $before the thread as it was
     * @param string ...$also what changes besides its own columns: "tags", "fields" or "posts"
     */
    public function thread(Thread $before, string ...$also): void
    {
        if ($this->isWanted()) {
            $this->threads[$before->id] ??= ['before' => $before, 'also' => []];
            $this->threads[$before->id]['also'] += array_fill_keys($also, true);
        }
    }

    /** A thread that came to be by splitting another one. */
    public function threadCreated(Thread $thread): void
    {
        if ($this->isWanted()) {
            $this->createdThreads[$thread->id] = true;
        }
    }

    /** A post was edited, is deleted or comes back; its thread stays. */
    public function post(Post $before, Thread $thread): void
    {
        if ($this->isWanted()) {
            if ($before->state === ContentState::Visible) {
                $this->posts[$before->id] ??= $thread;
            }
            $this->changedPosts[$before->id] = true;
        }
    }

    /**
     * Posts of a thread that are removed for good, by those who could be read.
     *
     * @param list<int> $visibleIds
     */
    public function postsRemoved(Thread $thread, array $visibleIds): void
    {
        if ($this->isWanted()) {
            foreach ($visibleIds as $id) {
                $this->posts[$id] ??= $thread;
                $this->changedPosts[$id] = true;
            }
        }
    }

    /** Whether any webhook asks for this at all; else nothing is collected. */
    private function isWanted(): bool
    {
        $this->wanted ??= $this->webhooks->areWanted(WebhookEvent::ThreadCreated, WebhookEvent::ThreadUpdated, WebhookEvent::ThreadDeleted, WebhookEvent::PostUpdated, WebhookEvent::PostDeleted);
        if ($this->wanted && !$this->registered) {
            $this->registered = true;
            $this->app->defer($this->send(...));
        }
        return $this->wanted;
    }

    private function send(): void
    {
        [$threads, $posts, $changedPosts, $created] = [$this->threads, $this->posts, $this->changedPosts, $this->createdThreads];
        [$this->threads, $this->posts, $this->changedPosts, $this->createdThreads, $this->registered] = [[], [], [], [], false];

        $gone = [];
        foreach ($threads as $id => ['before' => $before, 'also' => $also]) {
            $now = $this->threadRepository->find($id);
            $wasPublic = $this->isPublic($before);
            if ($now === null || !$this->isPublic($now)) {
                if ($wasPublic) {
                    $gone[$id] = true;
                    $this->service->threadDeleted($before);
                }
                continue;
            }
            $changes = [...self::differences($before, $now), ...array_keys($also)];
            if (!$wasPublic || $changes !== []) {
                $this->service->threadUpdated($now, $wasPublic ? $changes : ['state']);
            }
        }
        foreach (array_keys($created) as $id) {
            $thread = $this->threadRepository->find($id);
            $first = $thread !== null ? $this->postRepository->findWithAuthor($thread->firstPostId) : null;
            if ($thread !== null && $first !== null) {
                $this->service->threadCreated($thread, $first);
            }
        }
        foreach (array_keys($changedPosts) as $id) {
            $now = $this->postRepository->findWithAuthor($id);
            $thread = $now !== null ? $this->threadRepository->find($now->threadId) : null;
            if ($now !== null && $thread !== null && $now->state === ContentState::Visible && $this->isPublic($thread)) {
                $this->service->postUpdated($thread, $now);
            } elseif (isset($posts[$id]) && $this->isPublic($posts[$id]) && !isset($gone[$posts[$id]->id])) {
                // Posts of a thread that is gone go with it.
                $this->service->postDeleted($id, $posts[$id]->id);
            }
        }
    }

    private function isPublic(Thread $thread): bool
    {
        return $thread->state === ContentState::Visible && $this->public->isPublicForum($thread->nodeId);
    }

    /**
     * What differs, by the names the REST API gives it.
     *
     * @return list<string>
     */
    private static function differences(Thread $before, Thread $now): array
    {
        return array_keys(array_filter([
            'title' => $before->title !== $now->title,
            'forum_id' => $before->nodeId !== $now->nodeId,
            'type' => $before->type !== $now->type,
            'prefix_id' => $before->prefixId !== $now->prefixId,
            'is_locked' => $before->isLocked !== $now->isLocked,
            'is_sticky' => $before->isSticky !== $now->isSticky,
            'is_sunk' => $before->isSunk !== $now->isSunk,
            'is_solved' => $before->isSolved() !== $now->isSolved(),
            'suggestion' => $before->suggestionStatus !== $now->suggestionStatus,
        ]));
    }
}
