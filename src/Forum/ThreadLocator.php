<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Auth\Visitor;

/** Finds the thread somebody means: by its number, or by an address copied from the browser. */
final readonly class ThreadLocator
{
    public function __construct(
        private ThreadRepository $threads,
        private PostRepository $posts,
        private ForumPolicy $policy,
    ) {
    }

    /**
     * The thread, if there is one and the visitor can see it. The address
     * may be the thread's or that of one of its posts; a thread that was
     * merged leads to the one its posts went to.
     *
     * @param string $host the board's own: addresses elsewhere lead to no thread
     */
    public function find(Visitor $visitor, string $input, string $host): ?Thread
    {
        $input = trim($input);
        $threadId = 0;
        if (preg_match('/^\d{1,18}$/', $input) === 1) {
            $threadId = (int) $input;
        } else {
            $parts = parse_url($input);
            if ($parts === false || (isset($parts['host']) && strcasecmp($parts['host'], $host) !== 0)) {
                return null;
            }
            $path = $parts['path'] ?? '';
            if (preg_match('~/threads/(\d{1,18})(?:[/?#]|$)~', $path, $m) === 1) {
                $threadId = (int) $m[1];
            } elseif (preg_match('~/posts/(\d{1,18})(?:[/?#]|$)~', $path, $m) === 1) {
                $threadId = $this->posts->find((int) $m[1])->threadId ?? 0;
            }
        }
        if ($threadId <= 0) {
            return null;
        }
        $thread = $this->threads->find($threadId);
        if ($thread === null && ($moved = $this->threads->redirectTarget($threadId)) !== null) {
            $thread = $this->threads->find($moved);
        }
        return $thread !== null && $this->policy->canViewThread($visitor, $thread) ? $thread : null;
    }
}
