<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\EarlyPost\EarlyWriting;
use Inferno\Forum\Articles;
use Inferno\Forum\ContentState;
use Inferno\Forum\ExpertService;
use Inferno\Forum\Fields\ThreadFieldFilter;
use Inferno\Forum\Fields\ThreadFieldRepository;
use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Forum\ForumIgnores;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\LanguageSections;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeStats;
use Inferno\Forum\NodeTree;
use Inferno\Forum\NodeType;
use Inferno\Forum\PrefixRepository;
use Inferno\Forum\PublicContent;
use Inferno\Forum\ReadTracker;
use Inferno\Forum\ScheduledThreads;
use Inferno\Forum\SuggestionFilter;
use Inferno\Forum\SuggestionService;
use Inferno\Forum\ThreadRepository;
use Inferno\Forum\ThreadSort;
use Inferno\Forum\WatchService;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\Language;
use Inferno\Layout\Blocks;
use Inferno\Member\ActivityRecorder;
use Inferno\Member\OnlineService;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\CacheForGuests;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Value;
use Inferno\View\Hooks;
use Inferno\View\Runtime;
use SortDirection;

use function Inferno\View\absolute_route;

/**
 * @phpstan-type ForumRow array{node: Node, stats: NodeStats, ignored: bool, unread: bool, subforums: list<Node>}
 */
final class ForumController extends Controller
{
    public function __construct(
        private readonly NodeRepository $nodes,
        private readonly ThreadRepository $threads,
        private readonly ReadTracker $reads,
        private readonly ForumPolicy $policy,
        private readonly Settings $settings,
        private readonly OnlineService $online,
        private readonly \Inferno\User\UserRepository $users,
        private readonly PrefixRepository $prefixes,
        private readonly ThreadFieldRepository $fields,
        private readonly ThreadFieldValues $fieldValues,
        private readonly WatchService $watches,
        private readonly PublicContent $public,
        private readonly ExpertService $experts,
        private readonly ForumIgnores $ignores,
        private readonly ScheduledThreads $scheduled,
        private readonly ActivityRecorder $activity,
        private readonly \Inferno\Forum\ForumRules $forumRules,
        private readonly \Inferno\Forum\Announcements $announcements,
        private readonly \Inferno\Moderation\Macros $macros,
        private readonly EarlyWriting $early,
        private readonly SuggestionService $suggestions,
        private readonly Articles $articles,
        private readonly LanguageSections $languages,
        private readonly Blocks $blocks,
        private readonly Hooks $hooks,
    ) {
    }

    /** The forum list, here unless it is the start page (HomeController shows it there). */
    #[Get('/forums', name: 'forums')]
    #[CacheForGuests]
    public function forumList(Visitor $visitor): Response
    {
        if ($this->settings->string(Setting::StartPage) === 'forums') {
            return $this->redirect($this->url('home'), 302);
        }
        return $this->index($visitor);
    }

    /** The forums in one language, next to those for everyone: /de, /pt-BR. */
    #[Get('/{language:language}', name: 'forums.language')]
    #[CacheForGuests]
    public function languageList(Visitor $visitor, string $language): Response
    {
        $locale = $this->languages->ofPath('/' . $language);
        if ($locale === null || !in_array($locale, $this->languages->among($this->nodes->tree()->visibleTo($visitor->permissions)), true)) {
            $this->notFound();
        }
        if ($language !== Language::tag($locale)) {
            return $this->redirect($this->url('forums.language', ['language' => Language::tag($locale)]), 301);
        }
        return $this->index($visitor, $locale);
    }

    /**
     * @param string $only the language of the list, '' for the visitor's usual one
     */
    public function index(Visitor $visitor, string $only = ''): Response
    {
        $tree = $this->nodes->tree()->visibleTo($visitor->permissions);
        $listed = $this->languages->listed($tree);
        $sections = $this->sections($listed, 0, $visitor);

        return $this->render('forum/index', [
            'feedUrl' => match (true) {
                !$this->public->isPublic() => null,
                $only !== '' => absolute_route('feed.language', ['language' => Language::tag($only)]),
                default => absolute_route('feed.threads'),
            },
            'only' => $only,
            'languageNames' => array_intersect_key($this->languages->choices(), array_flip($this->languages->among($tree))),
            'languagesShown' => $this->languages->shown($tree),
            'tree' => $tree,
            'sections' => $sections,
            'posters' => $this->posters($sections),
            // Featured threads, who is online, a text of the administrators' and so on.
            'blocks' => $this->blocks->for($visitor, $listed),
            'hasSidebarHook' => $this->hooks->handlers('forum.index.sidebar') !== [],
        ]);
    }

    #[Get('/forums/{id:int}[/{slug:slug}]', name: 'forum')]
    #[CacheForGuests]
    public function show(Request $request, Visitor $visitor, int $id, ?string $slug = null): Response
    {
        $node = $this->nodes->find($id);
        if ($node === null || !$this->policy->canViewNode($visitor, $node)) {
            $this->notFound();
        }
        if ($node->type === NodeType::Link) {
            return $this->redirect($node->linkUrl !== '' ? Runtime::address()->link($node->linkUrl) : $this->url('home'), 302);
        }
        $canonical = $node->slug;
        if ($slug !== $canonical && $canonical !== '') {
            return $this->redirect($this->url('forum', ['id' => $node->id, 'slug' => $canonical], array_filter([
                'page' => $request->page() > 1 ? $request->page() : null,
                'sort' => Value::string($request->query['sort'] ?? null),
                'dir' => Value::string($request->query['dir'] ?? null),
                'prefix' => Value::string($request->query['prefix'] ?? null),
                'unsolved' => Value::string($request->query['unsolved'] ?? null),
                'status' => Value::string($request->query['status'] ?? null),
                ...ThreadFieldFilter::from($this->fields->forNode($node->id), $request->query)->query(),
            ])), 301);
        }

        // Threads scheduled for the forum appear once their time has come, also before the background tasks run.
        if ($node->type === NodeType::Forum && $this->scheduled->catchUp($node->id)) {
            $node = $this->nodes->find($node->id) ?? $node;
        }

        // Back in a forum or category they watch: its e-mails may come again.
        $this->watches->markNodeVisited($visitor->id, $node->id);

        $tree = $this->nodes->tree()->visibleTo($visitor->permissions);
        $children = $this->sections($tree, $node->id, $visitor);
        $data = [
            'node' => $node,
            'crumbs' => $this->crumbs($tree->ancestors($node->id)),
            'children' => $children,
            'posters' => $this->posters($children),
            'canPost' => $this->policy->canPostThread($visitor, $node),
            // Guests can write a thread first and sign up afterwards.
            'offersEarlyThread' => $this->early->offersThread($visitor, $node),
            'forumWatch' => $this->watches->nodeWatch($visitor->id, $node->id),
            'returnUrl' => $request->target(),
        ];

        if ($node->type === NodeType::Category) {
            return $this->render('forum/category', $data);
        }

        $sorts = ThreadSort::offeredIn($node->mode);
        $offered = static fn (string $name): ?ThreadSort => array_find($sorts, static fn (ThreadSort $s): bool => $s->value === $name);
        $defaultSort = $offered($node->defaultSort) ?? $node->mode->naturalSort();
        $sort = $offered(Value::string($request->query['sort'] ?? null)) ?? $defaultSort;
        $direction = match ($request->query['dir'] ?? null) {
            'asc' => SortDirection::Ascending,
            'desc' => SortDirection::Descending,
            default => $sort->defaultDirection(),
        };
        $perPage = $this->settings->int(Setting::ThreadsPerPage);
        $page = $request->page();
        $canViewThreads = $visitor->can(Permission::ViewThreads, $node->id);
        // Where others' threads cannot be read, members see the ones they started, guests none.
        $ownOnly = $canViewThreads && !$visitor->can(Permission::ViewOthersThreads, $node->id);
        $prefixes = $this->prefixes->forNode($node->id);
        $prefixId = Value::int($request->query['prefix'] ?? null);
        $prefixId = $this->prefixes->isAvailable($prefixId, $node->id) ? $prefixId : 0;
        $unsolved = $node->mode->hasQuestions() && ($request->query['unsolved'] ?? '') === '1';
        // Of a suggestion forum, a visit starts with those that can still be voted for.
        $suggestions = $node->mode->hasSuggestions() ? (SuggestionFilter::tryFrom(Value::string($request->query['status'] ?? null)) ?? SuggestionFilter::Active) : null;
        if ($suggestions === SuggestionFilter::Mine && $visitor->isGuest) {
            $suggestions = SuggestionFilter::Active;
        }
        $filter = ThreadFieldFilter::from($this->fields->forNode($node->id), $request->query);
        $sortQuery = [...array_filter([
            'sort' => $sort === $defaultSort ? null : $sort->value,
            'dir' => $direction === $sort->defaultDirection() ? null : ($direction === SortDirection::Ascending ? 'asc' : 'desc'),
            'prefix' => $prefixId ?: null,
            'unsolved' => $unsolved ? '1' : null,
            'status' => $suggestions === SuggestionFilter::Active ? null : $suggestions?->value,
        ]), ...$filter->query()];
        // The filter's form sends every field, also the empty ones: on to the short address.
        if ($filter->isUntidy($request->query)) {
            return $this->redirect($this->url('forum', ['id' => $node->id, 'slug' => $canonical], $sortQuery), 302);
        }

        $states = $this->policy->visibleStates($visitor, $node->id);
        $listing = $canViewThreads && !($ownOnly && $visitor->isGuest)
            ? $this->threads->forNode($node, $states, $sort, $direction, $page, $perPage, $visitor->id, $this->reads->nodeCutoff($visitor->user, $node->id), $prefixId, $unsolved, $ownOnly ? $visitor->id : 0, $suggestions, $filter)
            : ['stickies' => [], 'threads' => [], 'total' => 0, 'pinned' => 0];
        $pages = max(1, (int) ceil($listing['total'] / $perPage));
        if ($page > $pages) {
            return $this->redirect($this->url('forum', ['id' => $node->id, 'slug' => $canonical], [...$sortQuery, 'page' => $pages > 1 ? $pages : null]), 302);
        }
        // Above the pinned threads of the first page, but not in filtered lists: threads of other
        // forums announced here, and a member's own that wait for approval (moderators have those in the list).
        $extras = $canViewThreads && $page === 1 && $prefixId === 0 && !$unsolved && !$filter->isActive() && ($suggestions === null || $suggestions === SuggestionFilter::Active);
        $waiting = $extras && !$visitor->isGuest && !in_array(ContentState::Moderated, $states, true)
            ? $this->threads->waitingBy($visitor->id, $node->id, $this->reads->nodeCutoff($visitor->user, $node->id))
            : [];
        $announced = $extras
            ? $this->announcements->shownIn($visitor, $node, $this->reads->nodeCutoff($visitor->user, $node->id))
            : [];
        $announcedFrom = [];
        foreach ($announced as $announcedThread) {
            $from = $this->nodes->tree()->get($announcedThread->nodeId);
            if ($from !== null) {
                $announcedFrom[$from->id] = $from;
            }
        }

        return $this->render('forum/view', [
            ...$data,
            'stickies' => $listing['stickies'],
            'threads' => $listing['threads'],
            'total' => $listing['total'] + $listing['pinned'],
            'page' => $page,
            'pages' => $pages,
            'perPage' => $this->settings->int(Setting::PostsPerPage),
            'sort' => $sort,
            'sorts' => $sorts,
            'direction' => $direction,
            'sortQuery' => $sortQuery,
            'prefixes' => $prefixes,
            'prefixFilter' => $prefixId,
            'unsolvedFilter' => $unsolved,
            'fieldFilter' => $filter,
            'facts' => $this->fieldValues->ofThreads([...$listing['stickies'], ...$listing['threads'], ...$waiting, ...$announced], inLists: true),
            'suggestionFilter' => $suggestions,
            'suggestionCounts' => $suggestions !== null && $canViewThreads && !$ownOnly ? $this->suggestionCounts($node, $states) : [],
            'votesLeft' => $suggestions !== null ? $this->suggestions->votesLeft($visitor, $node) : null,
            // Every thread of an article forum is listed as a card, whatever its kind.
            'articles' => $node->mode->hasArticles() ? $this->articles->of([...$listing['stickies'], ...$listing['threads']], $visitor->permissions) : [],
            'policy' => $this->policy,
            'hasSubforums' => $this->hasSubforums($tree, $node->id),
            'ignoredBy' => $visitor->isGuest ? null : $this->ignoredBy($visitor, $node),
            'bulkActions' => $canViewThreads ? $this->policy->bulkThreadActions($visitor, $node->id) : [],
            'bulkMacros' => $canViewThreads ? $this->macros->offeredTo($visitor, $node->id) : [],
            'feedUrl' => $this->public->isPublicForum($node->id) ? absolute_route('forum.feed', ['id' => $node->id]) : null,
            'canViewThreads' => $canViewThreads,
            'ownThreadsOnly' => $ownOnly,
            'mustAcceptRules' => $this->forumRules->mustAccept($visitor, $node),
            'waiting' => $waiting,
            'announced' => $announced,
            'announcedFrom' => $announcedFrom,
            'canModerate' => $this->policy->canModerate($visitor, $node->id),
            'experts' => $canViewThreads && $page === 1 ? $this->experts->forForum($node->id) : [],
            'readers' => $visitor->can(Permission::ViewOnline) ? $this->online->reading('forum', $node->id, $this->activity->keyFor($visitor, $request), $visitor->can(Permission::AdminMembers)) : null,
            'scheduledCount' => $this->scheduledCount($visitor, $node),
            'scheduledOwn' => !$visitor->can(Permission::ModEditAny, $node->id),
        ]);
    }

    /**
     * How many threads each filter of a suggestion forum lists.
     *
     * @param list<ContentState> $states
     * @return array<string, int> by filter
     */
    private function suggestionCounts(Node $node, array $states): array
    {
        $byStatus = $this->suggestions->counts($node->id, $states);
        $counts = [];
        foreach (SuggestionFilter::cases() as $filter) {
            if ($filter !== SuggestionFilter::Mine) {
                $statuses = $filter->statuses();
                $counts[$filter->value] = array_sum($statuses === null ? $byStatus : array_intersect_key($byStatus, array_flip($statuses)));
            }
        }
        return $counts;
    }

    /** The threads scheduled for a forum that the visitor manages; none for those who schedule nothing there. */
    private function scheduledCount(Visitor $visitor, Node $node): int
    {
        if ($visitor->isGuest || (!$this->policy->canScheduleThread($visitor, $node) && !$visitor->can(Permission::ModEditAny, $node->id))) {
            return 0;
        }
        return $this->scheduled->countForVisitor($visitor, $node->id);
    }

    /**
     * Watches a forum for new threads or for every new message, with its
     * subforums and by e-mail when asked, or a whole category; an empty
     * "notify_on" stops watching.
     */
    #[Post('/forums/{id:int}/watch', name: 'forum.watch', middleware: [RequireMember::class])]
    public function watch(Request $request, Visitor $visitor, int $id): Response
    {
        $node = $this->nodes->find($id);
        if ($node === null || !in_array($node->type, [NodeType::Forum, NodeType::Category], true) || !$this->policy->canViewNode($visitor, $node)) {
            $this->notFound();
        }
        $category = $node->type === NodeType::Category;
        $notifyOn = $request->string('notify_on');
        $back = $this->url('forum', ['id' => $node->id, 'slug' => $node->slug]);
        $ignoredBy = $this->ignoredBy($visitor, $node);
        if (in_array($notifyOn, ['thread', 'message'], true) && $ignoredBy !== null && $ignoredBy->id !== $node->id) {
            // A forum ignored with its parent is watched only once the parent is no longer ignored.
            $this->flash($this->t('forum.ignore_parent_first', ['forum' => $ignoredBy->title]), 'error');
            return $this->redirect($back);
        }
        if (in_array($notifyOn, ['thread', 'message'], true)) {
            // Watching a forum ends ignoring it: a forum is one or the other.
            $this->ignores->unignore($visitor->id, $node->id);
            // A category holds no threads of its own: watching it means watching all its forums.
            $withChildren = $category || ($request->bool('children') && $this->hasSubforums($this->nodes->tree()->visibleTo($visitor->permissions), $node->id));
            $this->watches->watchNode($visitor->id, $node->id, $notifyOn, $request->bool('email'), $withChildren);
            $this->flash($this->t($category ? 'forum.category_watch_saved' : ($withChildren ? 'forum.forum_watch_saved_children' : 'forum.forum_watch_saved')));
        } else {
            $this->watches->unwatchNode($visitor->id, $node->id);
            $this->flash($this->t($category ? 'forum.category_watch_removed' : 'forum.forum_watch_removed'));
        }
        return $this->safeRedirect($request->string('return'), $back);
    }

    /**
     * Ignores a forum (and with it its sub-forums), or stops ignoring it.
     * Ignoring is ended where it was started: a sub-forum of an ignored
     * forum cannot be taken out on its own.
     */
    #[Post('/forums/{id:int}/ignore', name: 'forum.ignore', middleware: [RequireMember::class])]
    public function ignore(Request $request, Visitor $visitor, int $id): Response
    {
        $node = $this->nodes->find($id);
        if ($node === null || $node->type !== NodeType::Forum || !$this->policy->canViewNode($visitor, $node)) {
            $this->notFound();
        }
        $back = $this->url('forum', ['id' => $node->id, 'slug' => $node->slug]);
        if ($request->bool('ignore')) {
            $this->ignores->ignore($visitor->id, $node->id);
            $this->flash($this->t('forum.forum_ignore_saved'));
        } else {
            $ignoredBy = $this->ignoredBy($visitor, $node);
            if ($ignoredBy !== null && $ignoredBy->id !== $node->id) {
                $this->flash($this->t('forum.ignore_parent_first', ['forum' => $ignoredBy->title]), 'error');
                return $this->redirect($back);
            }
            $this->ignores->unignore($visitor->id, $node->id);
            $this->flash($this->t('forum.forum_ignore_removed'));
        }
        return $this->safeRedirect($request->string('return'), $back);
    }

    /** Whether the visitor sees forums below this one (links and empty categories do not count). */
    private function hasSubforums(NodeTree $tree, int $id): bool
    {
        foreach ($tree->descendantIds($id) as $childId) {
            if ($tree->get($childId)?->type === NodeType::Forum) {
                return true;
            }
        }
        return false;
    }

    /** The forum whose ignoring covers this one: itself, a parent, or none. */
    private function ignoredBy(Visitor $visitor, Node $node): ?Node
    {
        $covering = $this->ignores->coveringNode($visitor->id, $node->id);
        return $covering === null ? null : ($covering === $node->id ? $node : $this->nodes->find($covering));
    }

    #[Post('/forums/{id:int}/mark-read', name: 'forum.mark-read', middleware: [RequireMember::class])]
    public function markRead(Visitor $visitor, int $id): Response
    {
        $node = $this->nodes->find($id);
        if ($node === null || !$this->policy->canViewNode($visitor, $node)) {
            $this->notFound();
        }
        $this->reads->markNodeRead($visitor->id, $node->id, $this->nodes->tree()->descendantIds($node->id));
        $this->flash($this->t('forum.marked_read'));
        return $this->redirectTo('forum', ['id' => $node->id, 'slug' => $node->slug]);
    }

    #[Post('/forums/mark-read', name: 'forums.mark-all-read', middleware: [RequireMember::class])]
    public function markAllRead(Request $request, Visitor $visitor): Response
    {
        $this->reads->markAllRead($visitor->id);
        $this->flash($this->t('forum.marked_read'));
        // The unread list sends its own address, to come back to an empty list.
        return $this->safeRedirect($request->string('return'), $this->url('home'));
    }

    /**
     * Children of a node grouped for display: categories become sections,
     * forums directly under the parent go into a leading untitled section.
     *
     * @return list<array{category: ?Node, forums: list<ForumRow>}>
     */
    private function sections(\Inferno\Forum\NodeTree $tree, int $parentId, Visitor $visitor): array
    {
        $sections = [];
        $loose = [];
        foreach ($tree->children($parentId) as $child) {
            if ($child->type === NodeType::Category) {
                $sections[] = ['category' => $child, 'forums' => array_map(fn (Node $n): array => $this->row($tree, $n, $visitor), $tree->children($child->id))];
            } else {
                $loose[] = $this->row($tree, $child, $visitor);
            }
        }
        if ($loose !== []) {
            array_unshift($sections, ['category' => null, 'forums' => $loose]);
        }
        return array_values(array_filter($sections, static fn (array $s): bool => $s['forums'] !== []));
    }

    /**
     * @return ForumRow
     */
    private function row(\Inferno\Forum\NodeTree $tree, Node $node, Visitor $visitor): array
    {
        $stats = $tree->stats($node->id, $visitor->permissions);
        $ignored = $visitor->isGuest ? [] : $this->ignores->all($visitor->id);
        return [
            'node' => $node,
            'stats' => $stats,
            'ignored' => isset($ignored[$node->id]),
            'unread' => !isset($ignored[$node->id]) && $this->reads->isNodeUnread($visitor->user, $stats, $node->id, $tree, $ignored),
            'subforums' => $tree->children($node->id),
        ];
    }

    /**
     * Last-poster summaries (with avatars) for every listed forum, in one query.
     *
     * @param list<array{category: ?Node, forums: list<ForumRow>}> $sections
     * @return array<int, \Inferno\User\UserSummary>
     */
    private function posters(array $sections): array
    {
        $ids = [];
        foreach ($sections as $section) {
            foreach ($section['forums'] as $row) {
                $ids[] = $row['stats']->latest->lastPostUserId ?? 0;
            }
        }
        return $this->users->summaries($ids);
    }

    /**
     * @param list<Node> $ancestors
     * @return list<array{title: string, url: string}>
     */
    private function crumbs(array $ancestors): array
    {
        return array_map(fn (Node $n): array => ['title' => $n->title, 'url' => $this->url('forum', ['id' => $n->id, 'slug' => $n->slug])], $ancestors);
    }
}
