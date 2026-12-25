<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\PublicContent;
use Inferno\Forum\ReadTracker;
use Inferno\Forum\Tag;
use Inferno\Forum\TagService;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\CacheForGuests;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;

use function Inferno\View\absolute_route;

/**
 * Browsing threads by tag, following tags, and changing a thread's tags.
 * Everything shown is limited to threads the visitor may read.
 */
final class TagController extends Controller
{
    private const int PER_PAGE = 25;

    public function __construct(
        private readonly TagService $tags,
        private readonly ThreadRepository $threads,
        private readonly NodeRepository $nodes,
        private readonly ReadTracker $reads,
        private readonly ForumPolicy $policy,
        private readonly Settings $settings,
        private readonly PublicContent $public,
    ) {
    }

    #[Get('/tags', name: 'tags')]
    #[CacheForGuests]
    public function index(Request $request, Visitor $visitor): Response
    {
        $search = mb_substr($request->string('q'), 0, TagService::MAX_LENGTH);
        $tags = $this->tags->popular($this->readableForums($visitor), 150, $search);
        return $this->render('tags/index', [
            'search' => $search,
            'tags' => $tags,
            'levels' => self::levels($tags),
            'followed' => $visitor->isGuest ? [] : $this->tags->followedBy($visitor->id),
        ]);
    }

    #[Get('/tags/{id:int}[/{slug:slug}]', name: 'tag')]
    #[CacheForGuests]
    public function show(Request $request, Visitor $visitor, int $id, ?string $slug = null): Response
    {
        $tag = $this->tags->find($id) ?? $this->notFound();
        $page = $request->page();
        $result = $this->tags->threads($tag, $this->readableForums($visitor), $page, self::PER_PAGE);
        $isFollowing = $this->tags->isFollowing($visitor->id, $tag->id);
        // A tag only on threads the visitor may not read does not exist for them.
        if ($result['total'] === 0 && !$isFollowing && $page === 1) {
            $this->notFound();
        }
        $canonical = $tag->slug();
        if ($slug !== $canonical && $canonical !== '') {
            return $this->redirect($this->url('tag', ['id' => $tag->id, 'slug' => $canonical], ['page' => $page > 1 ? $page : null]), 301);
        }
        $pages = max(1, (int) ceil($result['total'] / self::PER_PAGE));
        if ($page > $pages) {
            return $this->redirect($this->url('tag', ['id' => $tag->id, 'slug' => $canonical], ['page' => $pages > 1 ? $pages : null]), 302);
        }

        return $this->render('tags/view', [
            'tag' => $tag,
            'threads' => $this->threads->hydrate($result['rows'], $visitor->id, $this->reads->cutoff($visitor->user)),
            'total' => $result['total'],
            'page' => $page,
            'pages' => $pages,
            'perPage' => $this->settings->int(Setting::PostsPerPage),
            'forums' => $this->nodes->tree()->all(),
            'isFollowing' => $isFollowing,
            'canonicalUrl' => absolute_route('tag', ['id' => $tag->id, 'slug' => $canonical], ['page' => $page > 1 ? $page : null]),
            'feedUrl' => $this->tags->hasThreadsIn($tag, $this->public->forumIds()) ? absolute_route('tag.feed', ['id' => $tag->id]) : null,
        ]);
    }

    #[Post('/tags/{id:int}/follow', name: 'tag.follow', middleware: [RequireMember::class])]
    public function follow(Request $request, Visitor $visitor, int $id): Response
    {
        $tag = $this->tags->find($id) ?? $this->notFound();
        $follow = $request->bool('follow');
        // Following needs a tag the member can see; stopping always works.
        if ($follow && $this->tags->threads($tag, $this->readableForums($visitor), 1, 1)['total'] === 0) {
            $this->notFound();
        }
        $this->tags->follow($visitor->id, $tag->id, $follow);
        $this->flash($this->t($follow ? 'tags.followed' : 'tags.unfollowed', ['tag' => $tag->name]));
        return $this->safeRedirect($request->string('return'), $this->url('tag', ['id' => $tag->id, 'slug' => $tag->slug()]));
    }

    #[Post('/threads/{id:int}/tags', name: 'thread.tags', middleware: [RequireMember::class])]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $thread = $this->threads->find($id);
        if ($thread === null || !$this->policy->canViewThread($visitor, $thread)) {
            $this->notFound();
        }
        if (!$this->policy->canEditTags($visitor, $thread)) {
            throw new ForbiddenException();
        }
        $this->tags->setThreadTags($visitor, $thread, $this->tags->parse($request->string('tags')));
        $this->flash($this->t('tags.saved'));
        return $this->redirectTo('thread', ['id' => $thread->id, 'slug' => $thread->slug()]);
    }

    /** Tag name autocomplete for the tags field. */
    #[Get('/api/tags/suggest', name: 'tags.suggest')]
    public function suggest(Request $request, Visitor $visitor): Response
    {
        $query = mb_trim(mb_substr($request->string('q'), 0, TagService::MAX_LENGTH));
        if ($visitor->isGuest || $query === '') {
            return $this->json(['results' => []]);
        }
        $tags = $this->tags->popular($this->readableForums($visitor), 8, $query);
        usort($tags, static fn (Tag $a, Tag $b): int => $b->useCount <=> $a->useCount ?: strnatcasecmp($a->name, $b->name));
        return $this->json(['results' => array_map(static fn (Tag $tag): array => ['name' => $tag->name, 'count' => $tag->useCount], $tags)]);
    }

    /**
     * @return list<int>
     */
    private function readableForums(Visitor $visitor): array
    {
        return $this->nodes->tree()->readableForumIds($visitor->permissions);
    }

    /**
     * Relative sizes for the tag list: 1 (least used) to 4 (most used), on a
     * logarithmic scale so one very popular tag does not shrink the rest.
     *
     * @param list<Tag> $tags
     * @return array<int, int> tag id => level
     */
    private static function levels(array $tags): array
    {
        if ($tags === []) {
            return [];
        }
        $counts = array_map(static fn (Tag $t): int => $t->useCount, $tags);
        $min = log(max(1, min($counts)));
        $range = log(max(1, max($counts))) - $min;
        $levels = [];
        foreach ($tags as $tag) {
            $levels[$tag->id] = $range <= 0.0 ? 1 : 1 + (int) floor(3.999 * (log(max(1, $tag->useCount)) - $min) / $range);
        }
        return $levels;
    }
}
