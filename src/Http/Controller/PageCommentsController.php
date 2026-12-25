<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\ForumPolicy;
use Inferno\Http\Controller;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Get;
use Inferno\Website\PageAddress;
use Inferno\Website\PageDiscussions;
use Inferno\Website\WebsitePages;
use Inferno\Website\Websites;

/**
 * The way to the comments on a page of another website without its frame:
 * a plain link leads here and on to the thread. While the page has none, the
 * visitor can start it.
 */
final class PageCommentsController extends Controller
{
    public function __construct(
        private readonly Websites $websites,
        private readonly PageDiscussions $discussions,
        private readonly ForumPolicy $policy,
    ) {
    }

    #[Get('/comments', name: 'comments')]
    public function index(Request $request, Visitor $visitor): Response
    {
        $address = PageAddress::of($request->string('url'));
        if ($address === null || $this->websites->of($address) === null) {
            $this->notFound();
        }
        $thread = $this->discussions->find($address);
        if ($thread !== null) {
            // The thread's page says so to whoever may not read it; the address does not give its title away.
            $slug = $this->policy->canViewThread($visitor, $thread) ? ['slug' => $thread->slug()] : [];
            return $this->redirect($this->url('thread', ['id' => $thread->id, ...$slug]), 302);
        }
        return $this->render('website/comments', [
            'address' => $address,
            'host' => WebsitePages::host($address),
            'failed' => $request->bool('failed'),
        ]);
    }
}
