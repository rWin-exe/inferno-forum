<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Auth\Visitor;
use Inferno\Forum\Post;
use Inferno\Forum\Thread;
use Inferno\Support\Str;

/**
 * Tells members that a moderator deleted something they wrote, or did not
 * approve it, with the reason the moderator gave. Moderators choose whether
 * to; what the board does by itself, the spam cleaner, macros and changes in
 * batches tell nobody. The alert speaks for the team and does not name the
 * moderator.
 *
 * Several posts of one member in a thread, or several of their threads in a
 * forum, removed together make one alert.
 */
final readonly class AuthorNotices
{
    public const int REASON_MAX = 255;

    public function __construct(private AlertService $alerts)
    {
    }

    /**
     * @param AlertType $type ContentDeleted or ContentRejected
     * @param list<array{0: Thread, 1: Post}> $removed each with its thread; a whole thread by its first post
     */
    public function removed(Visitor $by, AlertType $type, array $removed, string $reason): void
    {
        $groups = [];
        foreach ($removed as [$thread, $post]) {
            if ($post->userId === $by->id) {
                continue;
            }
            $isThread = $post->isFirstPost($thread);
            // A thread leads its author to the forum, a reply to the thread it was in.
            $groups[$post->userId . ($isThread ? ':f' . $thread->nodeId : ':t' . $thread->id)][] = [$thread, $post, $isThread];
        }
        $reason = mb_substr(Str::clean($reason, multiline: false), 0, self::REASON_MAX);
        foreach ($groups as $group) {
            [$thread, $post, $isThread] = $group[0];
            $this->alerts->send($post->userId, null, $type, $isThread ? 'thread' : 'post', $isThread ? $thread->id : $post->id, [
                'title' => $thread->title,
                'count' => count($group),
                'reason' => $reason,
                ...($isThread ? ['forum_id' => $thread->nodeId] : ['thread_id' => $thread->id]),
            ]);
        }
    }

    /** What was removed is back: an alert about it that its author has not seen yet is taken back. */
    public function restored(Thread $thread, ?Post $post = null): void
    {
        foreach ([AlertType::ContentDeleted, AlertType::ContentRejected] as $type) {
            $alert = $this->alerts->unviewed($post->userId ?? $thread->userId, $type, $post === null ? 'thread' : 'post', $post->id ?? $thread->id);
            if ($alert !== null && (int) ($alert->data['count'] ?? 1) === 1) {
                $this->alerts->remove($alert);
            }
        }
    }
}
