<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\CatchUp;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;

/**
 * The unread replies of watched threads on one page, read in place and
 * marked read a thread at a time or all at once.
 */
final class CatchUpController extends Controller
{
    public function __construct(
        private readonly CatchUp $catchUp,
        private readonly NodeRepository $nodes,
    ) {
    }

    #[Get('/whats-new/catch-up', name: 'whats-new.catch-up', middleware: [RequireMember::class])]
    public function index(Request $request, Visitor $visitor): Response
    {
        $tree = $this->nodes->tree();
        $page = min($request->page(), CatchUp::MAX_PAGES);
        $result = $this->catchUp->page($visitor, $tree->readableForumIds($visitor->permissions), $page);
        if ($result['threads'] === [] && $page > 1) {
            // Marking threads read shortens the list: an emptied page leads back to the first.
            return $this->redirectTo('whats-new.catch-up');
        }
        return $this->render('whats-new/catch-up', [
            'tab' => 'catch-up',
            'page' => $page,
            'threads' => $result['threads'],
            'hasMore' => $result['hasMore'],
            'nodeTitles' => array_map(static fn (Node $n): string => $n->title, $tree->all()),
        ]);
    }

    /** Marks the submitted threads read up to the replies shown ("read[]" = "<thread id>:<time>"). */
    #[Post('/whats-new/catch-up/read', name: 'whats-new.catch-up.read', middleware: [RequireMember::class])]
    public function read(Request $request, Visitor $visitor): Response
    {
        $entries = $request->input('read', []);
        $marks = [];
        foreach (is_array($entries) ? $entries : [$entries] as $entry) {
            if (is_string($entry) && preg_match('/^([1-9]\d{0,9}):(\d{1,12})$/', $entry, $m) === 1) {
                $marks[(int) $m[1]] = (int) $m[2];
            }
        }
        $marked = $this->catchUp->markRead($visitor->requireMember(), $marks, $this->nodes->tree()->readableForumIds($visitor->permissions));
        if ($marked > 0) {
            $this->flash($this->t('forum.catch_up_marked', ['count' => $marked]));
        }
        $page = $request->int('page');
        return $this->redirectTo('whats-new.catch-up', [], ['page' => $page > 1 ? $page : null]);
    }
}
