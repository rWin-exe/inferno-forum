<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\FeaturedThreads;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\LanguageSections;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\PublicContent;
use Inferno\Forum\ReadTracker;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\CacheForGuests;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Validation\Field;

use function Inferno\View\absolute_route;
use function Inferno\View\thread_crumbs;

/**
 * The featured threads: a page of them for readers, and featuring a thread
 * (or changing its excerpt, or ending it) for who may feature threads in
 * its forum.
 */
final class FeaturedController extends Controller
{
    private const int PER_PAGE = 20;

    public function __construct(
        private readonly FeaturedThreads $featured,
        private readonly ThreadRepository $threads,
        private readonly NodeRepository $nodes,
        private readonly ForumPolicy $policy,
        private readonly ReadTracker $reads,
        private readonly PublicContent $public,
        private readonly LanguageSections $languages,
    ) {
    }

    #[Get('/featured', name: 'featured')]
    #[CacheForGuests]
    public function index(Request $request, Visitor $visitor): Response
    {
        $pages = max(1, (int) ceil($this->featured->countFor($visitor) / self::PER_PAGE));
        $page = min($request->page(), $pages);
        return $this->render('featured/index', [
            'items' => $this->featured->forVisitor($visitor, $this->reads->cutoff($visitor->user), self::PER_PAGE, ($page - 1) * self::PER_PAGE),
            'tree' => $this->nodes->tree(),
            'page' => $page,
            'pages' => $pages,
            'leftOut' => $this->languages->leftOut($this->nodes->tree()->visibleTo($visitor->permissions)),
            'feedUrl' => $this->public->isPublic() ? absolute_route('feed.featured') : null,
        ]);
    }

    #[Get('/threads/{id:int}/feature', name: 'thread.feature', middleware: [RequireMember::class])]
    public function form(Visitor $visitor, int $id): Response
    {
        [$thread, $node] = $this->load($visitor, $id);
        return $this->render('thread/feature', [
            'thread' => $thread,
            'crumbs' => thread_crumbs($this->nodes->tree(), $node, $thread),
            'current' => $this->featured->of($thread->id),
            'maxLength' => FeaturedThreads::EXCERPT_LENGTH,
        ]);
    }

    #[Post('/threads/{id:int}/feature', middleware: [RequireMember::class])]
    public function save(Request $request, Visitor $visitor, int $id): Response
    {
        [$thread] = $this->load($visitor, $id);
        $input = $this->validate($request, ['excerpt' => Field::text()->max(FeaturedThreads::EXCERPT_LENGTH)]);
        $already = $this->featured->of($thread->id) !== null;
        $this->featured->feature($visitor, $thread, $input->string('excerpt'));
        $this->flash($this->t($already ? 'featured.updated' : 'featured.saved'));
        return $this->redirectTo('thread', ['id' => $thread->id, 'slug' => $thread->slug()]);
    }

    #[Post('/threads/{id:int}/feature/remove', name: 'thread.feature.remove', middleware: [RequireMember::class])]
    public function remove(Visitor $visitor, int $id): Response
    {
        [$thread] = $this->load($visitor, $id);
        $this->featured->unfeature($visitor, $thread);
        $this->flash($this->t('featured.removed'));
        return $this->redirectTo('thread', ['id' => $thread->id, 'slug' => $thread->slug()]);
    }

    /**
     * @return array{0: Thread, 1: Node}
     */
    private function load(Visitor $visitor, int $id): array
    {
        $thread = $this->threads->find($id);
        $node = $thread !== null ? $this->nodes->find($thread->nodeId) : null;
        if ($thread === null || $node === null || !$this->policy->canViewThread($visitor, $thread)) {
            $this->notFound();
        }
        if (!$visitor->can(Permission::ModFeatureThreads, $node->id) || !$thread->isVisible()) {
            throw new ForbiddenException();
        }
        return [$thread, $node];
    }
}
