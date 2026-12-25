<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\Node;
use Inferno\Http\Controller;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Search\SearchAccess;
use Inferno\Search\SearchOrder;
use Inferno\Search\SearchQuery;
use Inferno\Search\SearchScope;
use Inferno\Search\SearchService;
use Inferno\User\UserRepository;
use Inferno\View\Engine;

final class SearchController extends Controller
{
    private const int PER_PAGE = 20;

    public function __construct(
        private readonly SearchService $search,
        private readonly SearchAccess $access,
        private readonly UserRepository $users,
        private readonly Engine $view,
    ) {
    }

    #[Get('/search', name: 'search')]
    public function index(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::Search);
        $keywords = mb_substr(trim($request->string('q')), 0, 200);
        $tree = $this->access->tree($visitor);
        $forums = $this->access->forums($visitor, $tree);
        $nodeFilter = $request->int('forum');
        // Searching one thread: only one the visitor may read; anything else searches as if no thread were given.
        ['nodeIds' => $searchable, 'thread' => $thread] = $this->access->scope($visitor, $nodeFilter, $request->int('thread'), $tree);

        $authorName = mb_substr(trim($request->string('author')), 0, 50);
        $author = $authorName !== '' ? $this->users->findByUsername($authorName) : null;
        $order = SearchOrder::tryFrom($request->string('order')) ?? SearchOrder::Relevance;
        $scope = SearchScope::tryFrom($request->string('type')) ?? SearchScope::Posts;
        $page = $request->page();
        $this->view->share('searchQuery', $keywords);

        $results = null;
        if ($keywords !== '' && ($authorName === '' || $author !== null)) {
            $this->access->throttle($visitor, $request->ip());
            $results = $this->search->search(new SearchQuery(
                keywords: $keywords,
                nodeIds: $searchable,
                authorId: $author->id ?? 0,
                scope: $scope,
                order: $order,
                page: $page,
                perPage: self::PER_PAGE,
                threadId: $thread->id ?? 0,
            ));
        }

        return $this->render('search/index', [
            'keywords' => $keywords,
            'forums' => $forums,
            'selectedForum' => $nodeFilter,
            'thread' => $thread,
            'authorName' => $authorName,
            'authorMissing' => $authorName !== '' && $author === null,
            'order' => $order,
            'type' => $scope === SearchScope::Posts ? '' : $scope->value,
            'results' => $results,
            'page' => $page,
            'pages' => $results === null ? 1 : max(1, (int) ceil(min($results->total, SearchService::MAX_RESULTS) / self::PER_PAGE)),
            'nodeTitles' => array_map(static fn (Node $n): string => $n->title, $tree->all()),
        ]);
    }
}
