<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\ForumIgnores;
use Inferno\Forum\LanguageSections;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\PopularThreads;
use Inferno\Forum\PostRepository;
use Inferno\Forum\ReadTracker;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Profile\FollowingFeed;
use Inferno\Routing\Attribute\CacheForGuests;
use Inferno\Routing\Attribute\Get;

final class WhatsNewController extends Controller
{
    private const int PER_PAGE = 25;

    public function __construct(
        private readonly NodeRepository $nodes,
        private readonly ThreadRepository $threads,
        private readonly PostRepository $posts,
        private readonly ReadTracker $reads,
        private readonly FollowingFeed $following,
        private readonly ForumIgnores $ignores,
        private readonly PopularThreads $popular,
        private readonly LanguageSections $languages,
    ) {
    }

    #[Get('/whats-new', name: 'whats-new')]
    #[CacheForGuests]
    public function index(Request $request, Visitor $visitor): Response
    {
        $tree = $this->nodes->tree()->visibleTo($visitor->permissions);
        $tab = match ($request->string('tab')) {
            'posts' => 'posts',
            'unanswered' => 'unanswered',
            'popular' => 'popular',
            // What the members one follows wrote, and what is unread; guests follow nobody and read nothing.
            'following' => $visitor->isGuest ? 'threads' : 'following',
            'unread' => $visitor->isGuest ? 'threads' : 'unread',
            default => 'threads',
        };
        // Forums the member ignores leave every list here. Those in languages they do not
        // read stay in one: that of the members they follow.
        $ignored = $visitor->isGuest ? [] : $this->ignores->all($visitor->id);
        $leftOut = $tab === 'following' ? [] : $this->languages->leftOut($tree);
        $nodeIds = array_values(array_filter(
            ($leftOut === [] ? $tree : $this->languages->listed($tree))->readableForumIds($visitor->permissions),
            static fn (int $id): bool => !isset($ignored[$id]),
        ));
        $page = min($request->page(), 20);
        $offset = ($page - 1) * self::PER_PAGE;
        $cutoff = $this->reads->cutoff($visitor->user);
        $period = PopularThreads::period($request->string('period'));
        $threads = $activity = [];
        if ($tab === 'popular') {
            // The board-wide ranking, filtered to what this visitor may read and does not ignore.
            $ranking = $this->popular->ranking($period);
            $ids = array_slice($this->threads->rankedAmong(array_keys($ranking), $nodeIds), $offset, self::PER_PAGE + 1);
            $activity = array_intersect_key($ranking, array_flip($ids));
            $threads = $this->threads->listed($ids, $visitor->id, $cutoff);
        } elseif ($tab === 'threads') {
            $threads = $this->threads->latest($nodeIds, self::PER_PAGE + 1, $visitor->id, $cutoff, $offset);
        } elseif ($tab === 'unanswered') {
            $threads = $this->threads->unanswered($nodeIds, self::PER_PAGE + 1, $visitor->id, $cutoff, $offset);
        } elseif ($tab === 'unread') {
            $threads = $this->threads->unreadFor($visitor->id, $nodeIds, $cutoff, self::PER_PAGE + 1, $offset);
        }

        return $this->render('whats-new/index', [
            'tab' => $tab,
            'page' => $page,
            'threads' => $threads,
            'activity' => $activity,
            'period' => $period,
            'periods' => array_keys(PopularThreads::PERIODS),
            'posts' => $tab === 'posts' ? $this->posts->latestInNodes($nodeIds, self::PER_PAGE + 1, $offset) : [],
            'feed' => $tab === 'following' ? $this->following->page($visitor, $nodeIds, $request->string('before') ?: null) : null,
            'feedDays' => FollowingFeed::DAYS,
            'before' => $tab === 'following' ? $request->string('before') : '',
            'perPage' => self::PER_PAGE,
            'leftOut' => $leftOut,
            'nodeTitles' => array_map(static fn (Node $n): string => $n->title, $tree->all()),
            'forums' => $tree->all(),
        ]);
    }
}
