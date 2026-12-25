<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\BestPosts;
use Inferno\Forum\ForumIgnores;
use Inferno\Forum\LanguageSections;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Http\Controller;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\CacheForGuests;
use Inferno\Routing\Attribute\Get;

/** The posts readers valued most, of a recent time or of one of the board's years. */
final class BestPostsController extends Controller
{
    private const int PER_PAGE = 20;
    private const int MAX_PAGES = 20;

    public function __construct(
        private readonly BestPosts $best,
        private readonly NodeRepository $nodes,
        private readonly ForumIgnores $ignores,
        private readonly LanguageSections $languages,
    ) {
    }

    #[Get('/whats-new/best', name: 'whats-new.best')]
    #[CacheForGuests]
    public function index(Request $request, Visitor $visitor): Response
    {
        $tree = $this->nodes->tree()->visibleTo($visitor->permissions);
        // Forums the member ignores or whose language they do not read leave this list as they leave the others.
        $ignored = $visitor->isGuest ? [] : $this->ignores->all($visitor->id);
        $nodeIds = array_values(array_filter($this->languages->listed($tree)->readableForumIds($visitor->permissions), static fn (int $id): bool => !isset($ignored[$id])));
        $period = $this->best->period($request->string('period'));
        $page = min($request->page(), self::MAX_PAGES);
        $result = $this->best->page($period, $nodeIds, $visitor->id, self::PER_PAGE, ($page - 1) * self::PER_PAGE);

        return $this->render('whats-new/best', [
            'tab' => 'best',
            'period' => $period,
            'periods' => array_keys(BestPosts::PERIODS),
            'defaultPeriod' => BestPosts::DEFAULT_PERIOD,
            'years' => $this->best->years(),
            'items' => $result['items'],
            'page' => $page,
            'hasMore' => $result['more'] && $page < self::MAX_PAGES,
            'first' => ($page - 1) * self::PER_PAGE + 1,
            'leftOut' => $this->languages->leftOut($tree),
            'nodeTitles' => array_map(static fn (Node $n): string => $n->title, $tree->all()),
        ]);
    }
}
