<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\BookmarkService;
use Inferno\Forum\ContentState;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\PostRepository;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;

/**
 * Personal bookmarks: toggled on posts, listed and annotated in the account.
 */
final class BookmarkController extends Controller
{
    private const int PER_PAGE = 20;

    public function __construct(
        private readonly BookmarkService $bookmarks,
        private readonly PostRepository $posts,
        private readonly ThreadRepository $threads,
        private readonly ForumPolicy $policy,
    ) {
    }

    #[Post('/posts/{id:int}/bookmark', name: 'post.bookmark', middleware: [RequireMember::class])]
    public function toggle(Request $request, Visitor $visitor, int $id): Response
    {
        $post = $this->posts->find($id);
        $thread = $post !== null ? $this->threads->find($post->threadId) : null;
        if ($post === null || $thread === null || !$this->policy->canViewPost($visitor, $post, $thread)) {
            $this->notFound();
        }
        $bookmarked = $this->bookmarks->toggle($visitor->id, $post->id);
        $message = $this->t($bookmarked ? 'bookmarks.added' : 'bookmarks.removed');
        if ($request->wantsJson()) {
            return $this->json(['bookmarked' => $bookmarked, 'message' => $message]);
        }
        $this->flash($message);
        return $this->redirectTo('post', ['id' => $post->id]);
    }

    #[Get('/account/bookmarks', name: 'account.bookmarks', middleware: [RequireMember::class])]
    public function index(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $page = $request->page();
        $entries = array_map(fn (array $row): array => [
            ...$row,
            'available' => $this->isAvailable($visitor, $row),
            'is_thread' => (int) $row['post_id'] === (int) $row['first_post_id'],
        ], $this->bookmarks->forUser($user->id, self::PER_PAGE, ($page - 1) * self::PER_PAGE));

        return $this->render('account/bookmarks', [
            'user' => $user,
            'section' => 'bookmarks',
            'entries' => $entries,
            'page' => $page,
            'pages' => max(1, (int) ceil($this->bookmarks->count($user->id) / self::PER_PAGE)),
        ]);
    }

    #[Post('/account/bookmarks/{id:int}/note', name: 'account.bookmarks.note', middleware: [RequireMember::class])]
    public function note(Request $request, Visitor $visitor, int $id): Response
    {
        $this->bookmarks->setNote($visitor->id, $id, $request->string('note'));
        $this->flash($this->t('common.saved'));
        return $this->redirectTo('account.bookmarks');
    }

    #[Post('/account/bookmarks/{id:int}/remove', name: 'account.bookmarks.remove', middleware: [RequireMember::class])]
    public function remove(Visitor $visitor, int $id): Response
    {
        $this->bookmarks->remove($visitor->id, $id);
        $this->flash($this->t('bookmarks.removed'));
        return $this->redirectTo('account.bookmarks');
    }

    /**
     * A bookmark stays in the list when its post becomes hidden from the
     * member (deleted, moved to a forum they cannot read), but without content.
     *
     * @param array<string, scalar|null> $row
     */
    private function isAvailable(Visitor $visitor, array $row): bool
    {
        $nodeId = (int) $row['node_id'];
        $states = array_map(static fn (ContentState $s): string => $s->value, $this->policy->visibleStates($visitor, $nodeId));
        $ownModerated = $row['post_state'] === ContentState::Moderated->value && (int) $row['user_id'] === $visitor->id;
        return $visitor->can(Permission::ViewNode, $nodeId)
            && $visitor->can(Permission::ViewThreads, $nodeId)
            && $this->policy->readsThread($visitor, $nodeId, (int) $row['thread_user_id'])
            && in_array($row['thread_state'], $states, true)
            && (in_array($row['post_state'], $states, true) || $ownModerated);
    }
}
