<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\EarlyPost\EarlyWriting;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\LoginRequiredException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Get;
use Inferno\Search\SimilarThreads;
use Inferno\Security\IpAddress;
use Inferno\Security\RateLimiter;
use Time\Duration;

/**
 * Threads like the one being written, asked for while the title is typed,
 * so that a member finds an earlier discussion before starting it again.
 */
final class SimilarThreadsController extends Controller
{
    /** Typing pauses, not keystrokes, ask: this leaves room for a fast writer and stops a script. Guests share it within a network. */
    private const int PER_MINUTE = 40;

    public function __construct(
        private readonly SimilarThreads $similar,
        private readonly NodeRepository $nodes,
        private readonly RateLimiter $limiter,
        private readonly EarlyWriting $early,
    ) {
    }

    #[Get('/threads/similar', name: 'thread.similar')]
    public function index(Request $request, Visitor $visitor): Response
    {
        // Someone new to the board gains the most from an answer that is already there.
        if ($visitor->isGuest && !$this->early->isOffered($visitor)) {
            throw new LoginRequiredException();
        }
        $bucket = $visitor->isGuest
            ? RateLimiter::bucket('similar-guest', IpAddress::subnet($request->ip()))
            : RateLimiter::bucket('similar', (string) $visitor->id);
        $wait = $this->limiter->hit($bucket, self::PER_MINUTE, Duration::fromMinutes(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait);
        }
        $tree = $this->nodes->tree();
        $threads = $this->similar->find(
            mb_substr(trim($request->string('title')), 0, 150),
            $tree->readableForumIds($visitor->permissions),
            $request->int('node'),
        );
        return $this->render('thread/_similar', [
            'similarThreads' => $threads,
            'nodeTitles' => array_map(static fn (Node $n): string => $n->title, $tree->all()),
            'whileWriting' => true,
        ]);
    }
}
