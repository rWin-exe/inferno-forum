<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Cache\Cache;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\PostPresenter;
use Inferno\Forum\PostRepository;
use Inferno\Forum\Thread;
use Inferno\Http\Controller;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Paths;
use Inferno\Permission\Permission;
use Inferno\Queue\Handlers\StartPageDiscussion;
use Inferno\Queue\JobQueue;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Security\IpAddress;
use Inferno\Security\RateLimiter;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\System\MaintenanceMode;
use Inferno\Website\PageAddress;
use Inferno\Website\PageDiscussions;
use Inferno\Website\Website;
use Inferno\Website\WebsiteException;
use Inferno\Website\Websites;
use Time\Duration;

/**
 * What other websites show of this board: the comments on a page, in a frame.
 * Everything here is stateless (Request::isEmbedded): cookies are neither
 * read nor set, and every reader sees what a guest sees, so nothing personal
 * ever stands in a frame on another website. Writing happens on the board,
 * where the buttons lead.
 */
#[RouteGroup(prefix: '/embed', name: 'embed')]
final class EmbedController extends Controller
{
    /** The latest comments shown; the board has them all. */
    private const int SHOWN = 30;

    /** Threads one network, and one website, can have started in an hour: each means opening a page elsewhere. */
    private const int STARTS_PER_NETWORK = 20;
    private const int STARTS_PER_WEBSITE = 200;

    public function __construct(
        private readonly Websites $websites,
        private readonly PageDiscussions $discussions,
        private readonly PostRepository $posts,
        private readonly PostPresenter $presenter,
        private readonly ForumPolicy $policy,
        private readonly Settings $settings,
        private readonly MaintenanceMode $maintenance,
        private readonly JobQueue $queue,
        private readonly RateLimiter $limiter,
        private readonly Cache $cache,
        private readonly Paths $paths,
    ) {
    }

    /** The frame: the comments on the page "url". */
    #[Get('/comments', name: '.comments')]
    public function comments(Request $request, Visitor $visitor): Response
    {
        [$address, $site] = $this->page($request);
        if ($address === null || $site === null) {
            return $this->message($request, 'websites.embed_unknown', 404);
        }
        if ($this->maintenance->isOn()) {
            return $this->message($request, 'websites.embed_unavailable', 503);
        }
        $thread = $this->discussions->find($address);
        if ($thread === null && $site->startsEarly) {
            $this->startSoon($request, $site, $address);
        }
        if ($thread !== null && !$thread->isVisible()) {
            return $this->message($request, 'websites.embed_closed');
        }
        // A forum for members only: that there are comments may be known, what they say not.
        if (!$visitor->can(Permission::ViewBoard) || ($thread !== null ? !$this->policy->canViewThread($visitor, $thread) : !$visitor->can(Permission::ViewNode, $site->nodeId))) {
            return $this->message($request, 'websites.embed_members', link: $this->url('comments', [], ['url' => $address]));
        }

        $posts = $thread !== null ? $this->presenter->forReading($visitor, $this->posts->latestReplies($thread->id, self::SHOWN)) : [];
        return $this->frame($request, 'embed/comments', [
            'address' => $address,
            'thread' => $thread,
            'posts' => $posts,
            'earlier' => $thread !== null ? max(0, $thread->replyCount - count($posts)) : 0,
            'writeUrl' => $thread !== null ? $this->replyUrl($visitor, $thread) : null,
        ]);
    }

    /**
     * Leads to where the first comment on a page is written: its thread,
     * which starts now if the page has none. No form token is needed or
     * could be had, since the button stands on another website; all that a
     * forged request can do is give a page that wants comments its thread.
     */
    #[Post('/start', name: '.start', csrf: false)]
    public function start(Request $request, Visitor $visitor): Response
    {
        [$address, $site] = $this->page($request);
        if ($address === null || $site === null) {
            $this->notFound();
        }
        $thread = $this->discussions->find($address);
        if ($thread === null && !$this->maintenance->isOn()) {
            $wait = $this->mustWait($request, $site);
            if ($wait !== null) {
                throw new TooManyRequestsException($wait);
            }
            try {
                $thread = $this->discussions->start($site, $address);
            } catch (WebsiteException) {
                return $this->redirect($this->url('comments', [], ['url' => $address, 'failed' => 1]));
            }
        }
        return $this->redirect($thread !== null ? $this->replyUrl($visitor, $thread) : $this->url('comments', [], ['url' => $address]));
    }

    /** The script websites put where the comments should be. */
    #[Get('/comments.js', name: '.script')]
    public function script(Request $request): Response
    {
        $code = (string) file_get_contents($this->paths->base('resources/js/comments.js'));
        $tag = '"' . substr(hash('sha256', $code), 0, 20) . '"';
        // Web servers that compress the script mark its tag as weak (W/"…").
        $same = str_ends_with($request->header('if-none-match') ?? '', $tag);
        return new Response($same ? '' : $code, $same ? 304 : 200, [
            'Content-Type' => 'text/javascript; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
            'ETag' => $tag,
        ]);
    }

    /** @return array{?string, ?Website} the page asked for, and its website if it may show comments */
    private function page(Request $request): array
    {
        $address = PageAddress::of($request->string('url'));
        return [$address, $address !== null ? $this->websites->of($address) : null];
    }

    /** Where a comment is written. An address without the title for whoever may not read the thread. */
    private function replyUrl(Visitor $visitor, Thread $thread): string
    {
        $page = $thread->pageCount($this->settings->int(Setting::PostsPerPage));
        $slug = $this->policy->canViewThread($visitor, $thread) ? ['slug' => $thread->slug()] : [];
        return $this->url('thread', ['id' => $thread->id, ...$slug], ['page' => $page > 1 ? $page : null], 'reply');
    }

    /** Has the page's thread started once the frame is sent. A page that cannot have one is tried once an hour. */
    private function startSoon(Request $request, Website $site, string $address): void
    {
        $tried = 'page_discussion.' . hash('sha256', $address);
        if ($this->cache->get($tried) === null && $this->mustWait($request, $site) === null) {
            $this->cache->set($tried, true, Duration::fromHours(1));
            StartPageDiscussion::queue($this->queue, $site->id, $address);
        }
    }

    private function mustWait(Request $request, Website $site): ?Duration
    {
        return $this->limiter->hit(RateLimiter::bucket('page-thread', IpAddress::subnet($request->ip())), self::STARTS_PER_NETWORK, Duration::fromHours(1))
            ?? $this->limiter->hit(RateLimiter::bucket('page-thread', 'website-' . $site->id), self::STARTS_PER_WEBSITE, Duration::fromHours(1));
    }

    private function message(Request $request, string $phrase, int $status = 200, ?string $link = null): Response
    {
        return $this->frame($request, 'embed/message', ['message' => $this->t($phrase), 'link' => $link])->withStatus($status);
    }

    /** @param array<string, mixed> $data */
    private function frame(Request $request, string $view, array $data): Response
    {
        $theme = $request->string('theme');
        return $this->render($view, [...$data, 'theme' => in_array($theme, ['light', 'dark'], true) ? $theme : 'auto']);
    }
}
